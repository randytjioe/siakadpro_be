<?php

declare(strict_types=1);

namespace App\Domain\Academic\Policies;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;

/** Fakultas, prodi, ruang: baca untuk staf dan dosen; ubah hanya BAAK dan Super Admin (rules/05). */
final class MasterDataPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActiveRole(Role::Dosen, Role::Baak, Role::Keuangan, Role::Kaprodi, Role::Pimpinan, Role::SuperAdmin);
    }

    public function view(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function manage(User $user): bool
    {
        return $user->isActiveRole(Role::Baak, Role::SuperAdmin);
    }
}
