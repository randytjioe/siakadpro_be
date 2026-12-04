<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use RuntimeException;

/** Mode simulator pembayaran tidak boleh hidup di produksi (rules/12 "Webhook"). Dipanggil saat boot. */
final class FinanceConfigGuard
{
    public static function assertSafe(bool $isProduction, mixed $provider): void
    {
        if ($isProduction && $provider === 'simulator') {
            throw new RuntimeException('FINANCE_PROVIDER=simulator tidak boleh aktif di produksi. Isi penyedia pembayaran yang sebenarnya atau kosongkan.');
        }
    }
}
