<?php

declare(strict_types=1);

namespace App\Domain\Finance\Enums;

/** Alasan sebuah pembayaran masuk antrean rekonsiliasi manual. */
enum ReconcileReason: string
{
    case VaTidakDikenal = 'va_tidak_dikenal';
    case VaKedaluwarsa = 'va_kedaluwarsa';
    case TagihanDibatalkan = 'tagihan_dibatalkan';
    case TagihanSudahLunas = 'tagihan_sudah_lunas';
    case JumlahLebih = 'jumlah_lebih';
    case JumlahKurang = 'jumlah_kurang';

    public function label(): string
    {
        return match ($this) {
            self::VaTidakDikenal => 'Nomor VA tidak dikenal',
            self::VaKedaluwarsa => 'VA sudah kedaluwarsa',
            self::TagihanDibatalkan => 'Tagihan sudah dibatalkan',
            self::TagihanSudahLunas => 'Tagihan sudah lunas',
            self::JumlahLebih => 'Jumlah melebihi sisa tagihan',
            self::JumlahKurang => 'Jumlah kurang dari sisa tagihan (tanpa cicilan)',
        };
    }

    public function color(): string
    {
        return 'amber';
    }

    public function icon(): string
    {
        return 'alert';
    }
}
