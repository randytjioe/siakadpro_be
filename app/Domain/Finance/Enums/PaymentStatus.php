<?php

declare(strict_types=1);

namespace App\Domain\Finance\Enums;

/**
 * `diterima` dan `dicocokkan` sudah dialokasikan ke tagihan; `perlu_rekonsiliasi` dicatat tetapi TIDAK dialokasikan
 * (tidak ditebak, rules/07 §4); `ditolak` = keuangan memutuskan tidak dicocokkan.
 */
enum PaymentStatus: string
{
    case Diterima = 'diterima';
    case PerluRekonsiliasi = 'perlu_rekonsiliasi';
    case Dicocokkan = 'dicocokkan';
    case Ditolak = 'ditolak';

    public function label(): string
    {
        return match ($this) {
            self::Diterima => 'Diterima',
            self::PerluRekonsiliasi => 'Perlu rekonsiliasi',
            self::Dicocokkan => 'Dicocokkan',
            self::Ditolak => 'Ditolak',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Diterima => 'ok',
            self::PerluRekonsiliasi => 'amber',
            self::Dicocokkan => 'ok',
            self::Ditolak => 'danger',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Diterima => 'check',
            self::PerluRekonsiliasi => 'alert',
            self::Dicocokkan => 'link',
            self::Ditolak => 'x',
        };
    }

    /** Sudah masuk ke `paid_amount` tagihan (dihitung di laporan penerimaan). */
    public function isApplied(): bool
    {
        return $this === self::Diterima || $this === self::Dicocokkan;
    }
}
