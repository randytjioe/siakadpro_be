<?php

declare(strict_types=1);

namespace App\Domain\Academic\Policies;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;

/** Periode & kalender: semua peran membaca; BAAK dan Super Admin mengubah (rules/05). */
final class AcademicPeriodPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->activeRole() !== null;
    }

    public function view(User $user): bool
    {
        return $user->activeRole() !== null;
    }

    public function manage(User $user): bool
    {
        return $user->isActiveRole(Role::Baak, Role::SuperAdmin);
    }
}
