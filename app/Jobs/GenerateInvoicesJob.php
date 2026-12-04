<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Domain\Finance\Services\InvoiceGenerator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Generate tagihan massal. Satu percobaan: status pekerjaan mencegah proses ganda; hasilnya idempoten (UNIQUE). */
class GenerateInvoicesJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public readonly int $runId) {}

    public function handle(InvoiceGenerator $generator): void
    {
        $generator->process($this->runId);
    }

    public function failed(Throwable $e): void
    {
        app(InvoiceGenerator::class)->fail($this->runId, $e);
    }
}
