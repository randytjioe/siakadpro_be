<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services\Providers;

use Carbon\CarbonImmutable;

/** Isi webhook pembayaran yang sudah dinormalisasi (rules/07 §4 langkah 2). */
final class ParsedPayment
{
    /** @param  array<string, mixed>  $raw  muatan asli penyedia (disimpan tersaring) */
    public function __construct(
        public readonly string $providerRef,
        public readonly string $vaNumber,
        public readonly int $amount,
        public readonly CarbonImmutable $paidAt,
        public readonly array $raw = [],
    ) {}
}
