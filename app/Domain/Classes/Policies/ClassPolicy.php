<?php

declare(strict_types=1);

namespace App\Domain\Classes\Policies;

use App\Domain\Classes\Models\CourseClass;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;

/** Kelas & jadwal: baca sesuai lingkup (kaprodi = prodi, dosen = kelasnya); ubah hanya BAAK dan Super Admin. */
final class ClassPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActiveRole(Role::Dosen, Role::Baak, Role::Kaprodi, Role::Pimpinan, Role::SuperAdmin);
    }

    public function view(User $user, CourseClass $class): bool
    {
        return $this->viewAny($user) && CourseClass::query()->visibleTo($user)->whereKey($class->getKey())->exists();
    }

    public function manage(User $user): bool
    {
        return $user->isActiveRole(Role::Baak, Role::SuperAdmin);
    }
}
