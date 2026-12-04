<?php

declare(strict_types=1);

namespace App\Domain\Curriculum\Policies;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;

/**
 * Kurikulum, MK, CPL/CPMK: baca untuk semua kecuali Keuangan; ubah BAAK/Super Admin.
 * Kaprodi "W (usul)" belum ada alur usulannya (sesi berikutnya) sehingga hanya membaca.
 */
final class CurriculumPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActiveRole(Role::Mahasiswa, Role::Dosen, Role::Baak, Role::Kaprodi, Role::Pimpinan, Role::SuperAdmin);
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
