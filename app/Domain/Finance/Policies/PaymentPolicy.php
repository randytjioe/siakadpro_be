<?php

declare(strict_types=1);

namespace App\Domain\Finance\Policies;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;

/** Pembayaran dan rekonsiliasi: keuangan menulis; pimpinan dan Super Admin membaca (rules/05). */
final class PaymentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActiveRole(Role::Keuangan, Role::Pimpinan, Role::SuperAdmin);
    }

    public function reconcile(User $user): bool
    {
        return $user->isActiveRole(Role::Keuangan, Role::SuperAdmin);
    }
}
