<?php

declare(strict_types=1);

namespace App\Domain\Finance\Enums;

enum VaStatus: string
{
    case Aktif = 'aktif';
    case Kedaluwarsa = 'kedaluwarsa';
    case Dibayar = 'dibayar';
    case Dibatalkan = 'dibatalkan';

    public function label(): string
    {
        return match ($this) {
            self::Aktif => 'Aktif',
            self::Kedaluwarsa => 'Kedaluwarsa',
            self::Dibayar => 'Dibayar',
            self::Dibatalkan => 'Dibatalkan',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Aktif => 'info',
            self::Kedaluwarsa => 'muted',
            self::Dibayar => 'ok',
            self::Dibatalkan => 'muted',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Aktif => 'credit-card',
            self::Kedaluwarsa => 'clock',
            self::Dibayar => 'check',
            self::Dibatalkan => 'ban',
        };
    }
}
