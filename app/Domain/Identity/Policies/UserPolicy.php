<?php

declare(strict_types=1);

namespace App\Domain\Identity\Policies;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;

/** Pengguna, peran, dan reset kata sandi: hanya Super Admin (rules/05). */
final class UserPolicy
{
    public function manage(User $user): bool
    {
        return $user->isActiveRole(Role::SuperAdmin);
    }
}
