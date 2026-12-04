<?php

declare(strict_types=1);

namespace App\Domain\People\Policies;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;
use App\Domain\People\Models\Lecturer;

final class LecturerPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActiveRole(Role::Dosen, Role::Baak, Role::Kaprodi, Role::Pimpinan, Role::SuperAdmin);
    }

    public function view(User $user, Lecturer $lecturer): bool
    {
        return Lecturer::query()->visibleTo($user)->whereKey($lecturer->getKey())->exists();
    }

    public function manage(User $user): bool
    {
        return $user->isActiveRole(Role::Baak, Role::SuperAdmin);
    }
}
