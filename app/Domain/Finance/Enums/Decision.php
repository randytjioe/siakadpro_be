<?php

declare(strict_types=1);

namespace App\Domain\Finance\Enums;

/** Keputusan satu tahap persetujuan. */
enum Decision: string
{
    case Setuju = 'setuju';
    case Tolak = 'tolak';

    public function label(): string
    {
        return match ($this) {
            self::Setuju => 'Setuju',
            self::Tolak => 'Tolak',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Setuju => 'ok',
            self::Tolak => 'danger',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Setuju => 'check',
            self::Tolak => 'x',
        };
    }
}
