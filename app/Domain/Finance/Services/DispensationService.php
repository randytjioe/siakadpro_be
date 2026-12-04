<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Finance\Enums\Decision;
use App\Domain\Finance\Enums\DispensationStage;
use App\Domain\Finance\Enums\DispensationStatus;
use App\Domain\Finance\Models\Dispensation;
use App\Domain\Finance\Models\DispensationDecision;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\ActivityLogger;
use App\Domain\Identity\Services\NotificationService;
use App\Domain\People\Models\Student;
use App\Support\Clock;
use App\Support\Conflict;
use App\Support\Forbidden;
use App\Support\RuleViolation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Dispensasi UKT bertingkat (rules/07 §5): kaprodi -> keuangan -> pimpinan, berurutan. Satu penolakan menghentikan alur.
 * Penyetuju tidak boleh pemohon. Hasil akhir `disetujui` dibaca sebagai izin KRS di Sesi 3 dan dapat menggeser jatuh tempo.
 */
final class DispensationService
{
    public function __construct(
        private readonly ActivityLogger $audit,
        private readonly NotificationService $notifications,
    ) {}

    public function submit(User $user, Invoice $invoice, string $reason, ?string $requestedDueDate): Dispensation
    {
        $student = Student::query()->where('user_id', $user->id)->first();
        if ($student === null || $invoice->student_id !== $student->id) {
            throw new Forbidden('Anda tidak berhak mengajukan dispensasi untuk tagihan ini.');
        }

        $dispensation = DB::transaction(function () use ($student, $invoice, $reason, $requestedDueDate, $user) {
            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if (! $locked->status->isOpen()) {
                throw new Conflict("Tagihan berstatus \"{$locked->status->label()}\" tidak memerlukan dispensasi.");
            }
            if (Dispensation::query()->where('invoice_id', $locked->id)->where('status', DispensationStatus::Diproses->value)->exists()) {
                throw new Conflict('Sudah ada pengajuan dispensasi yang sedang diproses untuk tagihan ini.');
            }

            $d = Dispensation::create([
                'student_id' => $student->id, 'invoice_id' => $locked->id, 'reason' => $reason,
                'requested_due_date' => $requestedDueDate, 'stage' => DispensationStage::Kaprodi, 'status' => DispensationStatus::Diproses,
            ]);
            $this->audit->record('dispensations.submitted', $user, $d, ['after' => [
                'invoice_id' => $locked->id, 'stage' => DispensationStage::Kaprodi->value, 'requested_due_date' => $requestedDueDate,
            ]]);

            return $d;
        });

        $this->notifyStage($dispensation, $student);

        return $dispensation;
    }

    public function decide(Dispensation $dispensation, User $actor, Decision $decision, ?string $note): Dispensation
    {
        $role = $actor->activeRole();
        $actorStage = $role === null ? null : DispensationStage::forRole($role);
        if ($actorStage === null) {
            throw new Forbidden('Peran Anda tidak ikut menyetujui dispensasi.');
        }

        $note = $note === null ? null : trim($note);
        if ($decision === Decision::Tolak && mb_strlen((string) $note) < 5) {
            throw new RuleViolation('Data tidak valid.', ['note' => ['Catatan penolakan minimal 5 karakter.']]);
        }

        $result = DB::transaction(function () use ($dispensation, $actor, $decision, $note, $actorStage) {
            $d = Dispensation::query()->with('student')->whereKey($dispensation->id)->lockForUpdate()->firstOrFail();

            if ($d->status !== DispensationStatus::Diproses) {
                throw new Conflict('Pengajuan dispensasi ini sudah diputuskan.');
            }
            // Konflik kepentingan: penyetuju tidak boleh pemohon (akun multi peran).
            if ($d->student->user_id === $actor->id) {
                throw new Forbidden('Anda tidak dapat memutuskan dispensasi milik Anda sendiri.');
            }
            if ($actorStage === DispensationStage::Kaprodi && ! in_array($d->student->study_program_id, $actor->scopedProgramIds(), true)) {
                throw new Forbidden('Mahasiswa ini bukan dari program studi dalam lingkup Anda.');
            }
            if ($d->stage !== $actorStage) {
                throw new Conflict("Pengajuan ini sedang di {$d->stage->label()}; bukan giliran {$actorStage->label()}.");
            }

            $invoice = Invoice::query()->whereKey($d->invoice_id)->lockForUpdate()->firstOrFail();
            if (! $invoice->status->isOpen()) {
                throw new Conflict("Tagihan berstatus \"{$invoice->status->label()}\"; pengajuan tidak dapat dilanjutkan.");
            }

            try {
                DispensationDecision::create([
                    'dispensation_id' => $d->id, 'stage' => $actorStage, 'decision' => $decision,
                    'note' => $note, 'decided_by' => $actor->id, 'decided_at' => Clock::now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                throw new Conflict('Tahap ini sudah diputuskan.');
            }

            $before = ['stage' => $d->stage->value, 'status' => $d->status->value];
            if ($decision === Decision::Tolak) {
                $d->forceFill(['status' => DispensationStatus::Ditolak, 'decided_at' => Clock::now()])->save();
            } elseif (($next = $actorStage->next()) !== null) {
                $d->forceFill(['stage' => $next])->save();
            } else {
                $d->forceFill(['status' => DispensationStatus::Disetujui, 'decided_at' => Clock::now()])->save();
                if ($d->requested_due_date !== null && $d->requested_due_date->gt($invoice->due_date)) {
                    $invoice->due_date = $d->requested_due_date;
                    $invoice->save();
                }
            }

            $this->audit->record('dispensations.decided', $actor, $d, [
                'before' => $before,
                'after' => ['stage' => $d->stage->value, 'status' => $d->status->value, 'decision' => $decision->value, 'decided_stage' => $actorStage->value],
                'note' => $note,
            ]);

            return $d;
        });

        $this->notifyDecision($result, $decision, $actorStage);

        return $result;
    }

    private function notifyStage(Dispensation $d, Student $student): void
    {
        $role = $d->stage->role();
        $ids = $this->notifications->userIdsForRole($role, $d->stage === DispensationStage::Kaprodi ? $student->study_program_id : null);
        $this->notifications->notifyMany($ids, 'dispensation.pending', 'Dispensasi menunggu keputusan', "Ada pengajuan dispensasi UKT di {$d->stage->label()}.", ['dispensation_id' => $d->id]);
    }

    private function notifyDecision(Dispensation $d, Decision $decision, DispensationStage $decidedAt): void
    {
        $d->loadMissing('student');
        if ($d->student->user_id !== null) {
            $body = match (true) {
                $decision === Decision::Tolak => "Pengajuan dispensasi UKT ditolak di {$decidedAt->label()}.",
                $d->status === DispensationStatus::Disetujui => 'Pengajuan dispensasi UKT disetujui.',
                default => "Pengajuan dispensasi UKT disetujui di {$decidedAt->label()} dan diteruskan ke {$d->stage->label()}.",
            };
            $this->notifications->notify($d->student->user_id, 'dispensation.decided', 'Keputusan dispensasi', $body, ['dispensation_id' => $d->id]);
        }
        if ($d->status === DispensationStatus::Diproses) {
            $this->notifyStage($d, $d->student);
        }
    }
}
