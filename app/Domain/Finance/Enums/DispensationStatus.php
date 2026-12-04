<?php

declare(strict_types=1);

namespace App\Domain\Finance\Enums;

enum DispensationStatus: string
{
    case Diproses = 'diproses';
    case Disetujui = 'disetujui';
    case Ditolak = 'ditolak';

    public function label(): string
    {
        return match ($this) {
            self::Diproses => 'Diproses',
            self::Disetujui => 'Disetujui',
            self::Ditolak => 'Ditolak',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Diproses => 'amber',
            self::Disetujui => 'ok',
            self::Ditolak => 'danger',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Diproses => 'clock',
            self::Disetujui => 'check',
            self::Ditolak => 'x',
        };
    }
}
