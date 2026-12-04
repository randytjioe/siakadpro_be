<?php

declare(strict_types=1);

namespace App\Domain\Identity\Policies;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;

/** Log audit: dibaca Super Admin saja (rules/18). Tidak ada ability tulis/hapus. */
final class ActivityLogPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActiveRole(Role::SuperAdmin);
    }
}
