<?php

declare(strict_types=1);

namespace App\Domain\Classes\Models;

use App\Domain\Academic\Models\AcademicPeriod;
use App\Domain\Academic\Models\StudyProgram;
use App\Domain\Curriculum\Models\Course;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;
use App\Domain\People\Models\Lecturer;
use Database\Factories\CourseClassFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Kelas paralel: MK x periode x seksi. (`Class` kata terlindung PHP, jadi bernama CourseClass.) */
#[UseFactory(CourseClassFactory::class)]
class CourseClass extends Model
{
    use HasFactory;

    protected $table = 'classes';

    protected $fillable = ['academic_period_id', 'course_id', 'study_program_id', 'section', 'capacity', 'is_active'];

    protected function casts(): array
    {
        return ['capacity' => 'integer', 'enrolled_count' => 'integer', 'is_active' => 'boolean'];
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(AcademicPeriod::class, 'academic_period_id');
    }

    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    public function studyProgram(): BelongsTo
    {
        return $this->belongsTo(StudyProgram::class);
    }

    public function lecturers(): BelongsToMany
    {
        return $this->belongsToMany(Lecturer::class, 'class_lecturers', 'class_id', 'lecturer_id')
            ->withPivot('is_coordinator')->withTimestamps();
    }

    public function meetings(): HasMany
    {
        return $this->hasMany(ClassMeeting::class, 'class_id');
    }

    /** Lingkup per peran aktif (rules/05): kaprodi = prodinya, dosen = kelas yang diampu. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return match ($user->activeRole()) {
            Role::Baak, Role::SuperAdmin, Role::Pimpinan => $query,
            Role::Kaprodi => $query->whereIn('classes.study_program_id', $user->scopedProgramIds()),
            Role::Dosen => $query->whereHas('lecturers', fn (Builder $q) => $q->where('lecturers.user_id', $user->id)),
            default => $query->whereRaw('1 = 0'),
        };
    }

    /** "TIF2401 · Kelas B" untuk pesan bentrok. */
    public function label(): string
    {
        return ($this->course?->code ?? '#'.$this->course_id).' Kelas '.$this->section;
    }
}
