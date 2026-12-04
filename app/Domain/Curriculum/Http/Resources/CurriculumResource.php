<?php

declare(strict_types=1);

namespace App\Domain\Curriculum\Http\Resources;

use App\Domain\Curriculum\Models\Curriculum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Curriculum */
class CurriculumResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'study_program_id' => $this->study_program_id,
            'code' => $this->code,
            'name' => $this->name,
            'effective_from_year' => $this->effective_from_year,
            'is_active' => $this->is_active,
            'total_credits' => $this->when(isset($this->courses_sum_credits), fn () => (int) $this->courses_sum_credits),
            'course_count' => $this->when(isset($this->courses_count), fn () => (int) $this->courses_count),
        ];
    }
}
