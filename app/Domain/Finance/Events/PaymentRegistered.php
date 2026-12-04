<?php

declare(strict_types=1);

namespace App\Domain\Finance\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Pembayaran dialokasikan ke tagihan (otomatis atau lewat rekonsiliasi). Efek samping lintas domain:
 * notifikasi mahasiswa sekarang; pembukaan syarat KRS membaca status tagihan langsung (Sesi 3).
 */
final class PaymentRegistered
{
    use Dispatchable;

    public function __construct(public readonly int $paymentId) {}
}
