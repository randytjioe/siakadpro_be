<?php

declare(strict_types=1);

namespace App\Domain\Finance\Enums;

/** Status tagihan (rules/07 §2). Perubahan hanya lewat InvoiceStateMachine. "Lewat jatuh tempo" turunan, bukan status. */
enum InvoiceStatus: string
{
    case BelumBayar = 'belum_bayar';
    case MenungguPembayaran = 'menunggu_pembayaran';
    case Cicilan = 'cicilan';
    case Lunas = 'lunas';
    case Dibatalkan = 'dibatalkan';

    public function label(): string
    {
        return match ($this) {
            self::BelumBayar => 'Belum bayar',
            self::MenungguPembayaran => 'Menunggu pembayaran',
            self::Cicilan => 'Cicilan',
            self::Lunas => 'Lunas',
            self::Dibatalkan => 'Dibatalkan',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::BelumBayar => 'danger',
            self::MenungguPembayaran => 'info',
            self::Cicilan => 'amber',
            self::Lunas => 'ok',
            self::Dibatalkan => 'muted',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::BelumBayar => 'alert',
            self::MenungguPembayaran => 'clock',
            self::Cicilan => 'layers',
            self::Lunas => 'check',
            self::Dibatalkan => 'ban',
        };
    }

    /** Masih dapat dibayar (belum lunas dan belum dibatalkan). */
    public function isOpen(): bool
    {
        return in_array($this, [self::BelumBayar, self::MenungguPembayaran, self::Cicilan], true);
    }
}
