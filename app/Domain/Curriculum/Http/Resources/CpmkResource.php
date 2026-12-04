<?php

declare(strict_types=1);

namespace App\Domain\Curriculum\Http\Resources;

use App\Domain\Curriculum\Models\Cpmk;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Cpmk */
class CpmkResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'course_id' => $this->course_id,
            'code' => $this->code,
            'description' => $this->description,
            'cpls' => $this->whenLoaded('cpls', fn () => $this->cpls->map(fn ($c) => [
                'cpl_id' => $c->id, 'code' => $c->code, 'weight' => (int) $c->pivot->weight,
            ])->values()),
        ];
    }
}
