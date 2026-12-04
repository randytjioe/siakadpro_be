<?php

declare(strict_types=1);

namespace App\Domain\People\Services\Import;

use App\Domain\Academic\Services\AcademicRules;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\ActivityLogger;
use App\Domain\People\Enums\ImportBatchStatus;
use App\Domain\People\Models\ImportBatch;
use App\Domain\People\Models\ImportRow;
use App\Support\Clock;
use App\Support\DomainException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Menerapkan batch yang sudah dikunci (status berjalan). Idempoten: kunci alami (NIM/NIDN) + status batch.
 * Baris tidak valid DILEWATI; kegagalan satu baris tidak menggagalkan batch (savepoint per baris).
 */
final class ImportApplier
{
    public function __construct(
        private readonly ImportService $imports,
        private readonly AcademicRules $rules,
        private readonly ActivityLogger $audit,
    ) {}

    public function run(ImportBatch $batch, User $actor): ImportBatch
    {
        $processor = $this->imports->processor($batch->type);
        $summary = ['dibuat' => 0, 'diubah' => 0, 'dilewati' => 0, 'tidak_valid' => 0, 'gagal' => 0];
        $chunk = max(1, $this->rules->int('import_chunk'));
        $processed = 0;

        // chunkById mengurut per id = urutan sisip = urutan baris berkas.
        $batch->rows()->chunkById($chunk, function ($rows) use ($processor, $actor, $batch, &$summary, &$processed) {
            DB::transaction(function () use ($rows, $processor, $actor, &$summary) {
                /** @var ImportRow $row */
                foreach ($rows as $row) {
                    if (! $row->status->willWrite()) {
                        $row->update(['result' => 'dilewati']);
                        $row->status->value === 'invalid' ? $summary['tidak_valid']++ : $summary['dilewati']++;

                        continue;
                    }
                    try {
                        // Savepoint per baris: galat satu baris tidak membatalkan baris lain dalam potongan.
                        $result = DB::transaction(fn () => $processor->apply($row->data, $actor));
                        $row->update(['result' => $result]);
                        $summary[$result]++;
                    } catch (Throwable $e) {
                        $row->update(['result' => 'gagal', 'errors' => [$this->reason($e)]]);
                        $summary['gagal']++;
                    }
                }
            });
            $processed += $rows->count();
            $batch->update(['processed_rows' => $processed]);
        });

        $batch->update([
            'status' => ImportBatchStatus::Selesai,
            'processed_rows' => $batch->total_rows,
            'summary' => $summary,
            'applied_at' => Clock::now(),
        ]);
        $this->audit->record('imports.applied', $actor, $batch, ['type' => $batch->type->value] + $summary);

        return $batch->refresh();
    }

    public function fail(ImportBatch $batch, User $actor, Throwable $e): void
    {
        $batch->update(['status' => ImportBatchStatus::Gagal, 'summary' => ['error' => 'Terjadi kesalahan saat menerapkan batch.']]);
        $this->audit->record('imports.failed', $actor, $batch, ['type' => $batch->type->value]);
        report($e);
    }

    /** Pesan galat ramah; tidak membocorkan SQL. */
    private function reason(Throwable $e): string
    {
        return $e instanceof DomainException
            ? ($e->errors !== [] ? (string) collect($e->errors)->flatten()->first() : $e->getMessage())
            : 'Baris gagal disimpan (kemungkinan bentrok dengan data lain).';
    }
}
