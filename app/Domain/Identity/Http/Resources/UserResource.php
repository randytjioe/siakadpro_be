<?php

declare(strict_types=1);

namespace App\Domain\Identity\Http\Resources;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;
use App\Support\Badge;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $active = $this->resource->activeRole();

        return [
            'id' => $this->id,
            'username' => $this->username,
            'name' => $this->name,
            'email' => $this->email,
            'is_active' => $this->is_active,
            'must_change_password' => $this->must_change_password,
            'roles' => array_map(fn ($r) => Badge::of($r), $this->resource->roles()),
            'active_role' => $active ? Badge::of($active) : null,
            'study_program_ids' => $this->when($this->resource->hasRole(Role::Kaprodi), fn () => $this->resource->scopedProgramIds()),
            'student_id' => $this->whenLoaded('student', fn () => $this->student?->id),
            'lecturer_id' => $this->whenLoaded('lecturer', fn () => $this->lecturer?->id),
            'last_login_at' => $this->last_login_at?->toIso8601String(),
        ];
    }
}
