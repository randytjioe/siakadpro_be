<?php

declare(strict_types=1);

namespace App\Domain\Finance\Http\Resources;

use App\Domain\Finance\Models\Payment;
use App\Support\Badge;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Payment */
class PaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'invoice_id' => $this->invoice_id,
            'invoice' => $this->whenLoaded('invoice', fn () => $this->invoice === null ? null : [
                'id' => $this->invoice->id, 'description' => $this->invoice->description, 'amount' => $this->invoice->amount,
                'remaining' => $this->invoice->remaining(), 'status' => Badge::of($this->invoice->status),
                'student' => $this->invoice->relationLoaded('student') ? ['nim' => $this->invoice->student->nim, 'name' => $this->invoice->student->name] : null,
            ]),
            'provider' => $this->provider,
            'provider_ref' => $this->provider_ref,
            // Nomor VA tampil sebagian saja di daftar rekonsiliasi (rules/12).
            'va_number_masked' => str_repeat('•', max(0, strlen($this->va_number) - 4)).substr($this->va_number, -4),
            'amount' => $this->amount,
            'paid_at' => $this->paid_at->toIso8601String(),
            'paid_on' => $this->paid_on->toDateString(),
            'status' => Badge::of($this->status),
            'reconcile_reason' => $this->reconcile_reason === null ? null : Badge::of($this->reconcile_reason),
            'note' => $this->note,
            'reconciled_at' => $this->reconciled_at?->toIso8601String(),
        ];
    }
}
