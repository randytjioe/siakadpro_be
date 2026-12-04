<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Academic\Enums\PeriodStatus;
use App\Domain\Academic\Models\AcademicPeriod;
use App\Domain\Finance\Enums\GenerationRunStatus;
use App\Domain\Finance\Enums\InvoiceStatus;
use App\Domain\Finance\Models\FeeType;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Finance\Models\InvoiceGenerationRun;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\ActivityLogger;
use App\Domain\Identity\Services\NotificationService;
use App\Domain\People\Enums\StudentStatus;
use App\Domain\People\Models\Student;
use App\Support\Clock;
use App\Support\Conflict;
use App\Support\RuleViolation;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Generate tagihan massal (rules/07 §2). IDEMPOTEN: kandidat = mahasiswa aktif yang belum punya tagihan (periode, jenis);
 * penyisipan memakai INSERT OR IGNORE di atas UNIQUE(student_id, period_id, fee_type_id), jadi dua pekerjaan
 * yang berjalan bersamaan pun tidak menggandakan. Mahasiswa tanpa tarif DILAPORKAN, tidak dilewati diam-diam.
 */
final class InvoiceGenerator
{
    private const CHUNK = 200;

    private const REPORT_LIMIT = 200;

    public function __construct(
        private readonly FeeRateResolver $resolver,
        private readonly ActivityLogger $audit,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * Dasar banner "N mahasiswa aktif belum punya tagihan" dan tombol "Generate N tagihan".
     *
     * @param  array{academic_period_id: int, fee_type_id: int, study_program_id?: int|null, cohort?: int|null}  $params
     * @return array{active_in_scope: int, already_invoiced: int, to_generate: int, without_rate: int, will_create: int}
     */
    public function preview(array $params): array
    {
        $active = $this->scope($params)->count();
        $candidates = $this->candidates($params);
        $toGenerate = (clone $candidates)->count();

        $rates = $this->resolver->ratesFor((int) $params['fee_type_id']);
        $noRate = 0;
        (clone $candidates)->chunkById(self::CHUNK, function ($students) use ($rates, &$noRate) {
            foreach ($students as $student) {
                $noRate += $this->resolver->resolve($rates, $student) === null ? 1 : 0;
            }
        }, 'students.id', 'id');

        return [
            'active_in_scope' => $active,
            'already_invoiced' => $active - $toGenerate,
            'to_generate' => $toGenerate,
            'without_rate' => $noRate,
            'will_create' => $toGenerate - $noRate,
        ];
    }

    /** @param  array{academic_period_id: int, fee_type_id: int, study_program_id?: int|null, cohort?: int|null, due_date: string}  $params */
    public function createRun(array $params, User $actor): InvoiceGenerationRun
    {
        $period = AcademicPeriod::query()->findOrFail($params['academic_period_id']);
        if ($period->status === PeriodStatus::Closed) {
            throw new Conflict('Periode sudah ditutup; tagihan baru tidak dapat digenerate.');
        }
        if (! FeeType::query()->whereKey($params['fee_type_id'])->where('is_active', true)->exists()) {
            throw new RuleViolation('Data tidak valid.', ['fee_type_id' => ['Jenis biaya tidak aktif.']]);
        }

        $run = InvoiceGenerationRun::create([
            'academic_period_id' => $period->id,
            'fee_type_id' => $params['fee_type_id'],
            'study_program_id' => $params['study_program_id'] ?? null,
            'cohort' => $params['cohort'] ?? null,
            'due_date' => $params['due_date'],
            'status' => GenerationRunStatus::Antre,
            'requested_by' => $actor->id,
        ]);
        $this->audit->record('invoices.generation_requested', $actor, $run, ['after' => [
            'period' => $period->code, 'fee_type_id' => $run->fee_type_id, 'study_program_id' => $run->study_program_id, 'cohort' => $run->cohort,
        ]]);

        return $run;
    }

    /** Dijalankan queue worker. Aman dipanggil ulang: hanya pekerjaan `antre` yang diproses. */
    public function process(int $runId): void
    {
        $claimed = InvoiceGenerationRun::query()->whereKey($runId)->where('status', GenerationRunStatus::Antre->value)
            ->update(['status' => GenerationRunStatus::Berjalan->value, 'started_at' => Clock::now()]);
        if ($claimed === 0) {
            return;
        }

        $run = InvoiceGenerationRun::query()->findOrFail($runId);
        $period = AcademicPeriod::query()->findOrFail($run->academic_period_id);
        if ($period->status === PeriodStatus::Closed) {
            throw new Conflict('Periode sudah ditutup; tagihan baru tidak dapat digenerate.');
        }
        $type = FeeType::query()->findOrFail($run->fee_type_id);
        $description = $type->name.' '.$period->name;
        $params = [
            'academic_period_id' => $run->academic_period_id, 'fee_type_id' => $run->fee_type_id,
            'study_program_id' => $run->study_program_id, 'cohort' => $run->cohort,
        ];

        $activeInScope = $this->scope($params)->count();
        $eligible = $this->candidates($params)->count();
        $rates = $this->resolver->ratesFor($type->id);

        $created = 0;
        $noRateTotal = 0;
        $noRate = [];
        $now = Clock::now();

        $this->candidates($params)->chunkById(self::CHUNK, function ($students) use ($run, $rates, $description, &$created, &$noRateTotal, &$noRate, $now) {
            $rows = [];
            $userByStudent = [];
            foreach ($students as $student) {
                $rate = $this->resolver->resolve($rates, $student);
                if ($rate === null) {
                    $noRateTotal++;
                    if (count($noRate) < self::REPORT_LIMIT) {
                        $noRate[] = ['nim' => $student->nim, 'name' => $student->name];
                    }

                    continue;
                }
                $rows[] = [
                    'student_id' => $student->id, 'academic_period_id' => $run->academic_period_id, 'fee_type_id' => $run->fee_type_id,
                    'description' => $description, 'amount' => $rate->amount, 'paid_amount' => 0, 'due_date' => $run->due_date->toDateString(),
                    'status' => InvoiceStatus::BelumBayar->value, 'created_by' => $run->requested_by, 'generation_run_id' => $run->id,
                    'created_at' => $now, 'updated_at' => $now,
                ];
                if ($student->user_id !== null) {
                    $userByStudent[$student->id] = (int) $student->user_id;
                }
            }

            if ($rows !== []) {
                $created += Invoice::query()->insertOrIgnore($rows);
                // Hanya yang benar-benar dibuat pekerjaan INI yang diberi tahu (bila pekerjaan lain menang, dilewati).
                $made = Invoice::query()->where('generation_run_id', $run->id)->whereIn('student_id', array_column($rows, 'student_id'))->pluck('student_id')->all();
                $this->notifications->notifyMany(
                    array_values(array_intersect_key($userByStudent, array_flip($made))),
                    'invoice.created', 'Tagihan baru', "{$description} telah diterbitkan.", ['fee_type_id' => $run->fee_type_id],
                );
            }

            InvoiceGenerationRun::query()->whereKey($run->id)->update(['created_count' => $created, 'no_rate_count' => $noRateTotal]);
        }, 'students.id', 'id');

        $run->forceFill([
            'status' => GenerationRunStatus::Selesai,
            'eligible_count' => $eligible,
            'created_count' => $created,
            'no_rate_count' => $noRateTotal,
            'skipped_existing_count' => $activeInScope - $eligible,
            'report' => ['no_rate' => $noRate, 'no_rate_total' => $noRateTotal],
            'finished_at' => Clock::now(),
        ])->save();

        $actor = User::query()->find($run->requested_by);
        $this->audit->record('invoices.generated', $actor, $run, ['after' => [
            'run_id' => $run->id, 'eligible' => $eligible, 'created' => $created, 'no_rate' => $noRateTotal, 'skipped_existing' => $run->skipped_existing_count,
        ]]);
    }

    public function fail(int $runId, Throwable $e): void
    {
        InvoiceGenerationRun::query()->whereKey($runId)->whereIn('status', [GenerationRunStatus::Antre->value, GenerationRunStatus::Berjalan->value])
            ->update(['status' => GenerationRunStatus::Gagal->value, 'error' => mb_substr($e->getMessage(), 0, 500), 'finished_at' => Clock::now()]);
    }

    /** Mahasiswa aktif dalam lingkup (prodi/angkatan opsional). */
    private function scope(array $params): Builder
    {
        return Student::query()
            ->where('students.status', StudentStatus::Aktif->value)
            ->when(! empty($params['study_program_id']), fn ($q) => $q->where('students.study_program_id', $params['study_program_id']))
            ->when(! empty($params['cohort']), fn ($q) => $q->where('students.cohort', $params['cohort']));
    }

    /** Dalam lingkup dan BELUM punya tagihan (periode, jenis). */
    private function candidates(array $params): Builder
    {
        return $this->scope($params)->whereNotIn('students.id', Invoice::query()->select('student_id')
            ->where('academic_period_id', $params['academic_period_id'])->where('fee_type_id', $params['fee_type_id']));
    }
}
