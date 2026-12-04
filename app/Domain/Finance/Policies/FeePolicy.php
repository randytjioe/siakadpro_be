<?php

declare(strict_types=1);

namespace App\Domain\Finance\Policies;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;

/** Jenis biaya dan tarif: baca untuk staf; ubah hanya keuangan dan Super Admin (rules/05). */
final class FeePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActiveRole(Role::Baak, Role::Keuangan, Role::Kaprodi, Role::Pimpinan, Role::SuperAdmin);
    }

    public function view(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function manage(User $user): bool
    {
        return $user->isActiveRole(Role::Keuangan, Role::SuperAdmin);
    }
}
