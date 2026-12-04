<?php

declare(strict_types=1);

namespace App\Domain\People\Policies;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;
use App\Domain\People\Models\ImportBatch;

/** Impor: BAAK/Super Admin; batch hanya terlihat oleh pembuatnya (dan Super Admin) — rules/16. */
final class ImportBatchPolicy
{
    public function create(User $user): bool
    {
        return $user->isActiveRole(Role::Baak, Role::SuperAdmin);
    }

    public function view(User $user, ImportBatch $batch): bool
    {
        if (! $this->create($user)) {
            return false;
        }

        return $batch->user_id === $user->id || $user->isActiveRole(Role::SuperAdmin);
    }

    public function apply(User $user, ImportBatch $batch): bool
    {
        return $this->view($user, $batch);
    }
}
