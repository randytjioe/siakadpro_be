<?php

declare(strict_types=1);

namespace App\Domain\Finance\Policies;

use App\Domain\Finance\Models\Invoice;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;

/**
 * Tagihan. Lingkup lewat scope `visibleTo` yang sama dengan daftar (IDOR dicegah di query, rules/12).
 * Mahasiswa hanya membuat VA untuk tagihannya sendiri; kelola (generate, tambahan, batal, cicilan) = keuangan/Super Admin.
 */
final class InvoicePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActiveRole(Role::Mahasiswa, Role::Keuangan, Role::Kaprodi, Role::Pimpinan, Role::SuperAdmin);
    }

    public function view(User $user, Invoice $invoice): bool
    {
        return $this->viewAny($user) && Invoice::query()->visibleTo($user)->whereKey($invoice->getKey())->exists();
    }

    public function manage(User $user): bool
    {
        return $user->isActiveRole(Role::Keuangan, Role::SuperAdmin);
    }

    /** Membuat VA: mahasiswa pemilik tagihan. */
    public function createVirtualAccount(User $user, Invoice $invoice): bool
    {
        return $user->isActiveRole(Role::Mahasiswa) && Invoice::query()->visibleTo($user)->whereKey($invoice->getKey())->exists();
    }

    /** Simulator "bayar": pemilik tagihan atau keuangan/Super Admin (hanya hidup saat mode simulasi). */
    public function simulatePay(User $user, Invoice $invoice): bool
    {
        return $this->manage($user) || $this->createVirtualAccount($user, $invoice);
    }

    /** Laporan tunggakan: keuangan, kaprodi (prodinya), pimpinan, Super Admin. */
    public function viewArrears(User $user): bool
    {
        return $user->isActiveRole(Role::Keuangan, Role::Kaprodi, Role::Pimpinan, Role::SuperAdmin);
    }
}
