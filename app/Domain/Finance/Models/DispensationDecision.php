<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use App\Domain\Finance\Enums\Decision;
use App\Domain\Finance\Enums\DispensationStage;
use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DispensationDecision extends Model
{
    protected $fillable = ['dispensation_id', 'stage', 'decision', 'note', 'decided_by', 'decided_at'];

    protected function casts(): array
    {
        return ['stage' => DispensationStage::class, 'decision' => Decision::class, 'decided_at' => 'datetime'];
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
