<?php

declare(strict_types=1);

namespace App\Domain\Academic\Http\Resources;

use App\Domain\Academic\Models\AcademicPeriod;
use App\Support\Badge;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin AcademicPeriod */
class PeriodResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'year' => $this->year,
            'term' => $this->term,
            'status' => Badge::of($this->status),
            'closed_at' => $this->closed_at?->toIso8601String(),
            'dates' => $this->whenLoaded('dates', fn () => $this->dates->map(fn ($d) => [
                'study_program_id' => $d->study_program_id,
                'type' => Badge::of($d->type),
                'starts_on' => $d->starts_on->toDateString(),
                'ends_on' => $d->ends_on->toDateString(),
            ])->values()),
        ];
    }
}
