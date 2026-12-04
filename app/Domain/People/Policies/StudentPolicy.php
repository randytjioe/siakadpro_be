<?php

declare(strict_types=1);

namespace App\Domain\People\Policies;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;
use App\Domain\People\Models\Student;

/**
 * Data mahasiswa. Lingkup (prodi/anak wali/diri) ditegakkan lewat scope `visibleTo` yang sama dengan daftar,
 * sehingga Policy dan query tidak bisa berbeda.
 */
final class StudentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActiveRole(Role::Dosen, Role::Baak, Role::Keuangan, Role::Kaprodi, Role::Pimpinan, Role::SuperAdmin);
    }

    public function view(User $user, Student $student): bool
    {
        return Student::query()->visibleTo($user)->whereKey($student->getKey())->exists();
    }

    public function manage(User $user): bool
    {
        return $user->isActiveRole(Role::Baak, Role::SuperAdmin);
    }

    /** NIK & nama ibu hanya untuk BAAK dan Super Admin (rules/12). */
    public function viewSensitive(User $user): bool
    {
        return $this->manage($user);
    }
}
