<?php

declare(strict_types=1);

namespace App\Domain\Curriculum\Models;

use App\Domain\Academic\Models\StudyProgram;
use Database\Factories\CplFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[UseFactory(CplFactory::class)]
class Cpl extends Model
{
    use HasFactory;

    protected $fillable = ['study_program_id', 'code', 'description'];

    public function studyProgram(): BelongsTo
    {
        return $this->belongsTo(StudyProgram::class);
    }

    public function cpmks(): BelongsToMany
    {
        return $this->belongsToMany(Cpmk::class, 'cpmk_cpl')->withPivot('weight')->withTimestamps();
    }
}
