<?php

declare(strict_types=1);

namespace App\Domain\Identity\Http\Resources;

use App\Domain\Identity\Models\ActivityLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ActivityLog */
class ActivityLogResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'at' => $this->created_at?->toIso8601String(),
            'action' => $this->action,
            'category' => explode('.', $this->action)[0],
            'actor' => $this->whenLoaded('user', fn () => $this->user ? ['id' => $this->user->id, 'name' => $this->user->name, 'username' => $this->user->username] : null),
            'active_role' => $this->active_role,
            'subject_type' => $this->subject_type,
            'subject_id' => $this->subject_id,
            'properties' => $this->properties,
            'ip' => $this->ip,
        ];
    }
}
