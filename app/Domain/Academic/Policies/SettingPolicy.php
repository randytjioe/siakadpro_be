<?php

declare(strict_types=1);

namespace App\Domain\Academic\Policies;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;

/** Pengaturan aturan akademik: hanya Super Admin (rules/05). */
final class SettingPolicy
{
    public function manage(User $user): bool
    {
        return $user->isActiveRole(Role::SuperAdmin);
    }
}
