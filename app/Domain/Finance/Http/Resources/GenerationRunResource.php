<?php

declare(strict_types=1);

namespace App\Domain\Finance\Http\Resources;

use App\Domain\Finance\Models\InvoiceGenerationRun;
use App\Support\Badge;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin InvoiceGenerationRun */
class GenerationRunResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'academic_period_id' => $this->academic_period_id,
            'fee_type_id' => $this->fee_type_id,
            'study_program_id' => $this->study_program_id,
            'cohort' => $this->cohort,
            'due_date' => $this->due_date->toDateString(),
            'status' => Badge::of($this->status),
            'eligible_count' => $this->eligible_count,
            'created_count' => $this->created_count,
            'skipped_existing_count' => $this->skipped_existing_count,
            'no_rate_count' => $this->no_rate_count,
            'no_rate' => $this->report['no_rate'] ?? [],
            'error' => $this->error,
            'started_at' => $this->started_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
        ];
    }
}
