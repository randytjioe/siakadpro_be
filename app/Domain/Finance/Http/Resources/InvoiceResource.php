<?php

declare(strict_types=1);

namespace App\Domain\Finance\Http\Resources;

use App\Domain\Finance\Models\Invoice;
use App\Support\Badge;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Invoice */
class InvoiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'student_id' => $this->student_id,
            'student' => $this->whenLoaded('student', fn () => [
                'id' => $this->student->id, 'nim' => $this->student->nim, 'name' => $this->student->name,
                'study_program_id' => $this->student->study_program_id,
            ]),
            'academic_period_id' => $this->academic_period_id,
            'period' => $this->whenLoaded('period', fn () => ['id' => $this->period->id, 'code' => $this->period->code, 'name' => $this->period->name]),
            'fee_type' => $this->whenLoaded('feeType', fn () => ['id' => $this->feeType->id, 'code' => $this->feeType->code, 'name' => $this->feeType->name]),
            'description' => $this->description,
            'amount' => $this->amount,
            'paid_amount' => $this->paid_amount,
            'remaining' => $this->remaining(),
            'due_date' => $this->due_date->toDateString(),
            'status' => Badge::of($this->status),
            'is_overdue' => $this->isOverdue(),
            'cancel_reason' => $this->when($this->cancelled_at !== null, $this->cancel_reason),
            'virtual_account' => $this->whenLoaded('activeVirtualAccount', fn () => $this->activeVirtualAccount === null ? null : [
                'id' => $this->activeVirtualAccount->id,
                'number' => $this->activeVirtualAccount->number,
                'provider' => $this->activeVirtualAccount->provider,
                'status' => Badge::of($this->activeVirtualAccount->status),
                'expires_at' => $this->activeVirtualAccount->expires_at->toIso8601String(),
            ]),
            'installments' => $this->whenLoaded('installmentPlan', fn () => $this->installmentPlan === null ? null : $this->installmentPlan->installments->map(fn ($i) => [
                'seq' => $i->seq, 'amount' => $i->amount, 'paid_amount' => $i->paid_amount, 'remaining' => $i->remaining(),
                'due_date' => $i->due_date->toDateString(),
            ])->values()->all()),
        ];
    }
}
