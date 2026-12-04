<?php

declare(strict_types=1);

namespace App\Domain\Identity\Services;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\RoleAssignment;
use App\Domain\Identity\Models\User;

/**
 * Membuat akun untuk mahasiswa/dosen yang dibuat sistem: kata sandi awal ACAK, tidak disimpan/ditampilkan,
 * wajib diganti saat login pertama (rules/05). Penyampaian kata sandi awal = reset oleh Super Admin (verifikasi).
 */
final class AccountProvisioner
{
    public function createFor(string $username, string $name, Role $role): User
    {
        $user = User::create([
            'username' => $username,
            'name' => $name,
            // Hash tunggal dari nilai acak yang langsung dibuang: akun tidak dapat dimasuki sebelum direset.
            'password' => bin2hex(random_bytes(16)),
            'is_active' => true,
            'must_change_password' => true,
        ]);
        RoleAssignment::create(['user_id' => $user->id, 'role' => $role->value]);
        $user->unsetRelation('roleAssignments');

        return $user;
    }

    /** Menambah peran ke akun yang sudah ada (mis. kaprodi yang juga dosen). */
    public function grant(User $user, Role $role): void
    {
        RoleAssignment::query()->firstOrCreate(['user_id' => $user->id, 'role' => $role->value]);
        $user->unsetRelation('roleAssignments');
    }
}
