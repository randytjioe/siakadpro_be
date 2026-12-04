<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use App\Domain\Finance\Enums\VaStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VirtualAccount extends Model
{
    protected $fillable = ['invoice_id', 'number', 'provider', 'status', 'active_invoice_id', 'expires_at'];

    protected function casts(): array
    {
        return ['status' => VaStatus::class, 'expires_at' => 'datetime'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function isUsable(): bool
    {
        return $this->status === VaStatus::Aktif && $this->expires_at->isFuture();
    }
}
