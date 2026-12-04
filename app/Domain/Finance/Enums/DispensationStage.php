<?php

declare(strict_types=1);

namespace App\Domain\Finance\Enums;

use App\Domain\Identity\Enums\Role;

/** Tahap persetujuan dispensasi, berurutan (rules/07 §5): kaprodi, keuangan, pimpinan. */
enum DispensationStage: string
{
    case Kaprodi = 'kaprodi';
    case Keuangan = 'keuangan';
    case Pimpinan = 'pimpinan';

    public function label(): string
    {
        return match ($this) {
            self::Kaprodi => 'Tahap 1 · Kaprodi',
            self::Keuangan => 'Tahap 2 · Keuangan',
            self::Pimpinan => 'Tahap 3 · Pimpinan',
        };
    }

    public function color(): string
    {
        return 'info';
    }

    public function icon(): string
    {
        return 'user-check';
    }

    public function role(): Role
    {
        return match ($this) {
            self::Kaprodi => Role::Kaprodi,
            self::Keuangan => Role::Keuangan,
            self::Pimpinan => Role::Pimpinan,
        };
    }

    public function next(): ?self
    {
        return match ($this) {
            self::Kaprodi => self::Keuangan,
            self::Keuangan => self::Pimpinan,
            self::Pimpinan => null,
        };
    }

    public static function forRole(Role $role): ?self
    {
        return match ($role) {
            Role::Kaprodi => self::Kaprodi,
            Role::Keuangan => self::Keuangan,
            Role::Pimpinan => self::Pimpinan,
            default => null,
        };
    }
}
