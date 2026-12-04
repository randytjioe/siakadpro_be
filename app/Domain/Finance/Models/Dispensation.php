<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use App\Domain\Finance\Enums\DispensationStage;
use App\Domain\Finance\Enums\DispensationStatus;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;
use App\Domain\People\Models\Student;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Dispensation extends Model
{
    protected $fillable = ['student_id', 'invoice_id', 'reason', 'requested_due_date', 'stage', 'status', 'decided_at'];

    protected function casts(): array
    {
        return [
            'requested_due_date' => 'date:Y-m-d',
            'stage' => DispensationStage::class,
            'status' => DispensationStatus::class,
            'decided_at' => 'datetime',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function decisions(): HasMany
    {
        return $this->hasMany(DispensationDecision::class)->orderBy('id');
    }

    /** Lingkup: mahasiswa = miliknya; kaprodi = prodinya; keuangan/pimpinan/super_admin = semua. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return match ($user->activeRole()) {
            Role::Keuangan, Role::Pimpinan, Role::SuperAdmin => $query,
            Role::Kaprodi => $query->whereHas('student', fn (Builder $s) => $s->whereIn('students.study_program_id', $user->scopedProgramIds())),
            Role::Mahasiswa => $query->whereHas('student', fn (Builder $s) => $s->where('students.user_id', $user->id)),
            default => $query->whereRaw('1 = 0'),
        };
    }
}
