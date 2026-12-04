<?php

declare(strict_types=1);

namespace App\Domain\Finance\Policies;

use App\Domain\Finance\Enums\DispensationStage;
use App\Domain\Finance\Models\Dispensation;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;

/** Dispensasi: mahasiswa mengajukan; kaprodi, keuangan, pimpinan memutuskan sesuai tahap (dipaksa di Service). */
final class DispensationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActiveRole(Role::Mahasiswa, Role::Kaprodi, Role::Keuangan, Role::Pimpinan, Role::SuperAdmin);
    }

    public function view(User $user, Dispensation $dispensation): bool
    {
        return $this->viewAny($user) && Dispensation::query()->visibleTo($user)->whereKey($dispensation->getKey())->exists();
    }

    public function create(User $user): bool
    {
        return $user->isActiveRole(Role::Mahasiswa);
    }

    public function decide(User $user, Dispensation $dispensation): bool
    {
        $role = $user->activeRole();

        return $role !== null && DispensationStage::forRole($role) !== null;
    }
}
