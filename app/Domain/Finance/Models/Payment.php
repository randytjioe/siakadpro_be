<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use App\Domain\Finance\Enums\PaymentStatus;
use App\Domain\Finance\Enums\ReconcileReason;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pembayaran dari penyedia. Tidak pernah dihapus (rules/04); `UNIQUE(provider, provider_ref)` menjamin idempotensi. */
class Payment extends Model
{
    protected $fillable = [
        'invoice_id', 'provider', 'provider_ref', 'va_number', 'amount', 'paid_at', 'paid_on', 'status',
        'reconcile_reason', 'note', 'reconciled_by', 'reconciled_at', 'raw',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'paid_at' => 'datetime',
            'paid_on' => 'date:Y-m-d',
            'status' => PaymentStatus::class,
            'reconcile_reason' => ReconcileReason::class,
            'reconciled_at' => 'datetime',
            'raw' => 'array',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
