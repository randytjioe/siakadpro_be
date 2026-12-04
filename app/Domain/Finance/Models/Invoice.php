<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use App\Domain\Academic\Models\AcademicPeriod;
use App\Domain\Finance\Enums\InvoiceStatus;
use App\Domain\Finance\Enums\VaStatus;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;
use App\Domain\People\Models\Student;
use App\Support\Clock;
use Database\Factories\InvoiceFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Tagihan. `amount`, `description`, `due_date` adalah snapshot saat dibuat. `paid_amount` kolom turunan yang
 * hanya diubah di dalam transaksi pembayaran (rules/04).
 */
#[UseFactory(InvoiceFactory::class)]
class Invoice extends Model
{
    use HasFactory;

    protected $fillable = [
        'student_id', 'academic_period_id', 'fee_type_id', 'description', 'amount', 'due_date', 'status',
        'created_by', 'generation_run_id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'paid_amount' => 'integer',
            'due_date' => 'date:Y-m-d',
            'status' => InvoiceStatus::class,
            'cancelled_at' => 'datetime',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(AcademicPeriod::class, 'academic_period_id');
    }

    public function feeType(): BelongsTo
    {
        return $this->belongsTo(FeeType::class);
    }

    public function virtualAccounts(): HasMany
    {
        return $this->hasMany(VirtualAccount::class);
    }

    public function activeVirtualAccount(): HasOne
    {
        return $this->hasOne(VirtualAccount::class)->where('status', VaStatus::Aktif->value);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function installmentPlan(): HasOne
    {
        return $this->hasOne(InstallmentPlan::class);
    }

    public function dispensations(): HasMany
    {
        return $this->hasMany(Dispensation::class);
    }

    public function remaining(): int
    {
        return max(0, $this->amount - $this->paid_amount);
    }

    /** Status turunan "lewat jatuh tempo" (rules/07 §2): jatuh tempo lewat dan masih terbuka. */
    public function isOverdue(): bool
    {
        return $this->status->isOpen() && $this->due_date->lt(Clock::campusToday()->startOfDay());
    }

    /** Lingkup per peran aktif (IDOR dicegah di query, rules/12). Baak dan dosen tidak membaca tagihan. */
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
