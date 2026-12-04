<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Academic\Enums\PeriodStatus;
use App\Domain\Academic\Models\AcademicPeriod;
use App\Domain\Finance\Enums\InvoiceStatus;
use App\Domain\Finance\Enums\VaStatus;
use App\Domain\Finance\Models\FeeType;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Finance\Models\VirtualAccount;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\ActivityLogger;
use App\Domain\Identity\Services\NotificationService;
use App\Domain\People\Enums\StudentStatus;
use App\Domain\People\Models\Student;
use App\Support\Clock;
use App\Support\Conflict;
use App\Support\RuleViolation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Tagihan tambahan dan pembatalan (rules/07 §2). Tagihan tidak pernah dihapus. */
final class InvoiceService
{
    public function __construct(
        private readonly InvoiceStateMachine $machine,
        private readonly ActivityLogger $audit,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * Tagihan tambahan untuk satu mahasiswa atau kelompok (semua atau tidak sama sekali).
     *
     * @param  array{student_ids: list<int>, fee_type_id: int, amount: int, due_date: string, reason: string, description?: string|null, academic_period_id?: int|null}  $data
     * @return Collection<int, Invoice>
     */
    public function createExtra(array $data, User $actor): Collection
    {
        $period = isset($data['academic_period_id'])
            ? AcademicPeriod::query()->findOrFail($data['academic_period_id'])
            : AcademicPeriod::query()->where('status', PeriodStatus::Active->value)->first();
        if ($period === null) {
            throw new RuleViolation('Data tidak valid.', ['academic_period_id' => ['Tidak ada periode berjalan; pilih periode.']]);
        }
        if ($period->status === PeriodStatus::Closed) {
            throw new Conflict('Periode sudah ditutup; tagihan baru tidak dapat dibuat.');
        }
        $type = FeeType::query()->findOrFail($data['fee_type_id']);
        if (! $type->is_active) {
            throw new RuleViolation('Data tidak valid.', ['fee_type_id' => ['Jenis biaya tidak aktif.']]);
        }

        $ids = array_values(array_unique(array_map('intval', $data['student_ids'])));
        $students = Student::query()->whereIn('id', $ids)->get()->keyBy('id');
        if ($students->count() !== count($ids)) {
            throw new RuleViolation('Data tidak valid.', ['student_ids' => ['Ada mahasiswa yang tidak dikenal.']]);
        }
        $inactive = $students->filter(fn (Student $s) => $s->status !== StudentStatus::Aktif)->pluck('nim')->values()->all();
        if ($inactive !== []) {
            throw new RuleViolation('Data tidak valid.', ['student_ids' => ['Mahasiswa tidak aktif: '.implode(', ', $inactive).'.']]);
        }

        $description = trim((string) ($data['description'] ?? '')) !== '' ? trim((string) $data['description']) : $type->name.' '.$period->name;

        return DB::transaction(function () use ($data, $ids, $students, $period, $type, $description, $actor) {
            $dupes = Invoice::query()->where('academic_period_id', $period->id)->where('fee_type_id', $type->id)
                ->whereIn('student_id', $ids)->pluck('student_id')->all();
            if ($dupes !== []) {
                $nims = $students->only($dupes)->pluck('nim')->values()->all();
                throw new Conflict('Sudah ada tagihan jenis ini pada periode ini untuk: '.implode(', ', $nims).'.');
            }

            $created = collect();
            foreach ($ids as $id) {
                $created->push(Invoice::create([
                    'student_id' => $id, 'academic_period_id' => $period->id, 'fee_type_id' => $type->id,
                    'description' => $description, 'amount' => $data['amount'], 'due_date' => $data['due_date'],
                    'status' => InvoiceStatus::BelumBayar, 'created_by' => $actor->id,
                ]));
            }
            $this->audit->record('invoices.extra_created', $actor, $created->first(), [
                'after' => ['count' => $created->count(), 'fee_type' => $type->code, 'period' => $period->code, 'amount' => (int) $data['amount'], 'reason' => $data['reason']],
            ]);

            $userIds = Student::query()->whereIn('id', $ids)->whereNotNull('user_id')->pluck('user_id')->map(fn ($v) => (int) $v)->all();
            $this->notifications->notifyMany($userIds, 'invoice.created', 'Tagihan baru', "{$description} telah diterbitkan.", ['fee_type' => $type->code]);

            return $created;
        });
    }

    /** Batalkan tagihan: butuh alasan; tidak boleh ada pembayaran; VA aktif ikut dibatalkan. Tidak menghapus. */
    public function cancel(Invoice $invoice, string $reason, User $actor): Invoice
    {
        return DB::transaction(function () use ($invoice, $reason, $actor) {
            $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if (! $invoice->status->isOpen()) {
                throw new Conflict("Tagihan berstatus \"{$invoice->status->label()}\" tidak dapat dibatalkan.");
            }
            if ($invoice->paid_amount > 0) {
                throw new Conflict('Tagihan sudah memiliki pembayaran dan tidak dapat dibatalkan. Gunakan koreksi manual.');
            }

            $before = ['status' => $invoice->status->value];
            $this->machine->apply($invoice, InvoiceStatus::Dibatalkan);
            $invoice->cancel_reason = $reason;
            $invoice->cancelled_by = $actor->id;
            $invoice->cancelled_at = Clock::now();
            $invoice->save();

            VirtualAccount::query()->where('invoice_id', $invoice->id)->where('status', VaStatus::Aktif->value)
                ->update(['status' => VaStatus::Dibatalkan->value, 'active_invoice_id' => null]);

            $this->audit->record('invoices.cancelled', $actor, $invoice, [
                'before' => $before, 'after' => ['status' => InvoiceStatus::Dibatalkan->value], 'reason' => $reason,
            ]);

            $userId = Student::query()->whereKey($invoice->student_id)->value('user_id');
            if ($userId !== null) {
                $this->notifications->notify((int) $userId, 'invoice.cancelled', 'Tagihan dibatalkan', "{$invoice->description} dibatalkan oleh keuangan.", ['invoice_id' => $invoice->id]);
            }

            return $invoice;
        });
    }
}
