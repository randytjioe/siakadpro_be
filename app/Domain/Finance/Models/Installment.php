<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Installment extends Model
{
    protected $fillable = ['installment_plan_id', 'seq', 'amount', 'paid_amount', 'due_date'];

    protected function casts(): array
    {
        return ['seq' => 'integer', 'amount' => 'integer', 'paid_amount' => 'integer', 'due_date' => 'date:Y-m-d'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(InstallmentPlan::class, 'installment_plan_id');
    }

    public function remaining(): int
    {
        return max(0, $this->amount - $this->paid_amount);
    }
}
