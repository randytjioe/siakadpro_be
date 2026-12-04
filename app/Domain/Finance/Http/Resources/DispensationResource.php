<?php

declare(strict_types=1);

namespace App\Domain\Finance\Http\Resources;

use App\Domain\Finance\Models\Dispensation;
use App\Support\Badge;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Dispensation */
class DispensationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'invoice_id' => $this->invoice_id,
            'invoice' => $this->whenLoaded('invoice', fn () => [
                'id' => $this->invoice->id, 'description' => $this->invoice->description, 'amount' => $this->invoice->amount,
                'remaining' => $this->invoice->remaining(), 'due_date' => $this->invoice->due_date->toDateString(),
            ]),
            'student' => $this->whenLoaded('student', fn () => [
                'id' => $this->student->id, 'nim' => $this->student->nim, 'name' => $this->student->name, 'study_program_id' => $this->student->study_program_id,
            ]),
            'reason' => $this->reason,
            'requested_due_date' => $this->requested_due_date?->toDateString(),
            'stage' => Badge::of($this->stage),
            'status' => Badge::of($this->status),
            'decided_at' => $this->decided_at?->toIso8601String(),
            'decisions' => $this->whenLoaded('decisions', fn () => $this->decisions->map(fn ($d) => [
                'stage' => Badge::of($d->stage),
                'decision' => Badge::of($d->decision),
                'note' => $d->note,
                'decided_by' => $d->relationLoaded('decider') ? $d->decider->name : null,
                'decided_at' => $d->decided_at->toIso8601String(),
            ])->values()->all()),
        ];
    }
}
