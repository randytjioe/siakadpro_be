<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Finance\Enums\InvoiceStatus;
use App\Domain\Finance\Models\Invoice;
use App\Support\Conflict;

/**
 * SATU-SATUNYA jalan mengubah status tagihan (rules/07 §2).
 * belum_bayar -> menunggu_pembayaran (VA terbit) | dibatalkan | cicilan, lunas (hanya lewat rekonsiliasi manual tanpa VA)
 * menunggu_pembayaran -> belum_bayar (VA kedaluwarsa) | cicilan | lunas | dibatalkan
 * cicilan -> lunas
 * lunas dan dibatalkan adalah akhir.
 */
final class InvoiceStateMachine
{
    private const ALLOWED = [
        'belum_bayar' => ['menunggu_pembayaran', 'cicilan', 'lunas', 'dibatalkan'],
        'menunggu_pembayaran' => ['belum_bayar', 'cicilan', 'lunas', 'dibatalkan'],
        'cicilan' => ['lunas'],
        'lunas' => [],
        'dibatalkan' => [],
    ];

    public static function can(InvoiceStatus $from, InvoiceStatus $to): bool
    {
        return $from === $to || in_array($to->value, self::ALLOWED[$from->value], true);
    }

    /** Ubah status di model (belum disimpan). Transisi tidak sah = 409. */
    public function apply(Invoice $invoice, InvoiceStatus $to): void
    {
        if (! self::can($invoice->status, $to)) {
            throw new Conflict("Status tagihan tidak dapat berubah dari \"{$invoice->status->label()}\" ke \"{$to->label()}\".");
        }
        $invoice->status = $to;
    }
}
