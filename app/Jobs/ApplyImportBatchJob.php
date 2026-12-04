<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Identity\Models\User;
use App\Domain\People\Models\ImportBatch;
use App\Domain\People\Services\Import\ImportApplier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Menerapkan batch impor yang sudah dikunci. Satu percobaan: status batch mencegah penerapan ganda. */
class ApplyImportBatchJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $batchId, public readonly int $actorId) {}

    public function handle(ImportApplier $applier): void
    {
        $applier->run(ImportBatch::query()->findOrFail($this->batchId), User::query()->findOrFail($this->actorId));
    }

    public function failed(Throwable $e): void
    {
        $batch = ImportBatch::query()->find($this->batchId);
        $actor = User::query()->find($this->actorId);
        if ($batch !== null && $actor !== null) {
            app(ImportApplier::class)->fail($batch, $actor, $e);
        }
    }
}
