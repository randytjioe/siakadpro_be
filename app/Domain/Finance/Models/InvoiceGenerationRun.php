<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use App\Domain\Finance\Enums\GenerationRunStatus;
use Illuminate\Database\Eloquent\Model;

/** Catatan satu pekerjaan generate tagihan massal (progres + hasil + mahasiswa tanpa tarif). */
class InvoiceGenerationRun extends Model
{
    protected $fillable = [
        'academic_period_id', 'fee_type_id', 'study_program_id', 'cohort', 'due_date', 'status', 'requested_by',
        'eligible_count', 'created_count', 'skipped_existing_count', 'no_rate_count', 'report', 'error',
        'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'date:Y-m-d',
            'status' => GenerationRunStatus::class,
            'cohort' => 'integer',
            'report' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
