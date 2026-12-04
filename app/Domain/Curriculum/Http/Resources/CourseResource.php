<?php

declare(strict_types=1);

namespace App\Domain\Curriculum\Http\Resources;

use App\Domain\Curriculum\Models\Course;
use App\Support\Badge;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Course */
class CourseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'curriculum_id' => $this->curriculum_id,
            'code' => $this->code,
            'name' => $this->name,
            'credits' => $this->credits,
            'semester' => $this->semester,
            'kind' => Badge::of($this->kind),
            'is_active' => $this->is_active,
            'prerequisites' => $this->whenLoaded('prerequisites', fn () => $this->prerequisites->map(fn ($p) => [
                'prerequisite_id' => $p->prerequisite_id,
                'code' => $p->relationLoaded('prerequisite') ? $p->prerequisite->code : null,
                'name' => $p->relationLoaded('prerequisite') ? $p->prerequisite->name : null,
                'min_grade' => $p->min_grade,
                'allow_concurrent' => $p->allow_concurrent,
            ])->values()),
            'cpmks' => $this->whenLoaded('cpmks', fn () => CpmkResource::collection($this->cpmks)->resolve()),
        ];
    }
}
