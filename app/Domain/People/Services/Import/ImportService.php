<?php

declare(strict_types=1);

namespace App\Domain\People\Services\Import;

use App\Domain\Academic\Services\AcademicRules;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\ActivityLogger;
use App\Domain\People\Enums\ImportBatchStatus;
use App\Domain\People\Enums\ImportRowStatus;
use App\Domain\People\Enums\ImportType;
use App\Domain\People\Models\ImportBatch;
use App\Domain\People\Models\ImportRow;
use App\Jobs\ApplyImportBatchJob;
use App\Support\Conflict;
use App\Support\RuleViolation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Langkah 1 (pratinjau): mem-parse dan memvalidasi TANPA menulis ke tabel domain.
 * Langkah 2 (terapkan): mengunci batch (siap -> berjalan, atomik) lalu menyerahkan ke job.
 */
final class ImportService
{
    public function __construct(
        private readonly CsvReader $reader,
        private readonly AcademicRules $rules,
        private readonly ActivityLogger $audit,
        private readonly StudentImportProcessor $students,
        private readonly LecturerImportProcessor $lecturers,
    ) {}

    public function processor(ImportType $type): ImportRowProcessor
    {
        return match ($type) {
            ImportType::Students => $this->students,
            ImportType::Lecturers => $this->lecturers,
        };
    }

    public function preview(User $actor, ImportType $type, string $content, string $originalName): ImportBatch
    {
        $processor = $this->processor($type);
        $parsed = $this->reader->parse($content, $this->rules->int('import_max_rows'));
        $map = $this->mapHeader($processor, $parsed['header']);

        $evaluated = [];
        $seen = [];
        foreach ($parsed['rows'] as $row) {
            $canonical = [];
            foreach ($map as $canon => $header) {
                $canonical[$canon] = $header === null ? '' : ($row['values'][$header] ?? '');
            }
            $evaluated[] = ['row_no' => $row['row_no']] + $processor->evaluate($canonical, $row['row_no'], $seen);
        }

        return DB::transaction(function () use ($actor, $type, $originalName, $evaluated) {
            $batch = ImportBatch::create([
                'ulid' => (string) Str::ulid(),
                'user_id' => $actor->id,
                'type' => $type,
                'original_name' => mb_substr($originalName, 0, 200),
                'status' => ImportBatchStatus::Siap,
                'total_rows' => count($evaluated),
            ]);
            foreach ($evaluated as $e) {
                ImportRow::create([
                    'import_batch_id' => $batch->id,
                    'row_no' => $e['row_no'],
                    'key' => $e['key'],
                    'data' => $e['data'],
                    'status' => $e['status'],
                    'errors' => $e['errors'] === [] ? null : $e['errors'],
                ]);
            }
            $this->audit->record('imports.previewed', $actor, $batch, ['type' => $type->value, 'rows' => count($evaluated)]);

            return $batch;
        });
    }

    /**
     * Mengunci batch lalu menjalankan job. Status siap -> berjalan dilakukan dengan satu UPDATE bersyarat,
     * sehingga dua permintaan terapkan bersamaan tidak keduanya lolos (rules/16).
     */
    public function apply(ImportBatch $batch, User $actor): ImportBatch
    {
        $claimed = ImportBatch::query()
            ->whereKey($batch->id)->where('status', ImportBatchStatus::Siap->value)
            ->update(['status' => ImportBatchStatus::Berjalan->value]);
        if ($claimed === 0) {
            throw new Conflict('Batch ini sudah diterapkan atau sedang berjalan.');
        }

        try {
            ApplyImportBatchJob::dispatch($batch->id, $actor->id);
        } catch (Throwable $e) {
            ImportBatch::query()->whereKey($batch->id)->update(['status' => ImportBatchStatus::Siap->value]);
            throw $e;
        }

        return $batch->refresh();
    }

    /** @return array<string, int> jumlah baris per status */
    public function counts(ImportBatch $batch): array
    {
        $counts = array_fill_keys(array_map(fn (ImportRowStatus $s) => $s->value, ImportRowStatus::cases()), 0);
        foreach ($batch->rows()->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status') as $status => $n) {
            $counts[$status] = (int) $n;
        }

        return $counts;
    }

    /**
     * @param  list<string>  $header
     * @return array<string, ?string> nama kanonik => nama header di berkas (null = tidak ada)
     */
    private function mapHeader(ImportRowProcessor $processor, array $header): array
    {
        $map = [];
        foreach ($processor->columns() as $canonical => $aliases) {
            $map[$canonical] = null;
            foreach ([$canonical, ...$aliases] as $candidate) {
                if (in_array($candidate, $header, true)) {
                    $map[$canonical] = $candidate;
                    break;
                }
            }
        }

        $missing = array_values(array_filter($processor->requiredColumns(), fn ($c) => $map[$c] === null));
        if ($missing !== []) {
            $names = implode(', ', array_map(fn ($c) => $processor->columns()[$c][0] ?? $c, $missing));
            throw new RuleViolation("Kolom wajib tidak ditemukan: {$names}.", ['file' => ["Kolom wajib tidak ditemukan: {$names}."]]);
        }

        return $map;
    }
}
