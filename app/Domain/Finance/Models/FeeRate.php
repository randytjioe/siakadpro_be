<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use App\Domain\Academic\Models\StudyProgram;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tarif per jenis biaya x prodi x angkatan (0 = semua) x golongan ('' = semua). Rupiah integer. */
class FeeRate extends Model
{
    protected $fillable = ['fee_type_id', 'study_program_id', 'cohort', 'ukt_group', 'amount'];

    protected function casts(): array
    {
        return ['cohort' => 'integer', 'amount' => 'integer'];
    }

    public function feeType(): BelongsTo
    {
        return $this->belongsTo(FeeType::class);
    }

    public function studyProgram(): BelongsTo
    {
        return $this->belongsTo(StudyProgram::class);
    }
}
