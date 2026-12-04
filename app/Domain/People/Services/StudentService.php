<?php

declare(strict_types=1);

namespace App\Domain\People\Services;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccountProvisioner;
use App\Domain\Identity\Services\ActivityLogger;
use App\Domain\People\Enums\StudentStatus;
use App\Domain\People\Models\AdvisorAssignment;
use App\Domain\People\Models\Lecturer;
use App\Domain\People\Models\Student;
use App\Support\Clock;
use App\Support\Conflict;
use App\Support\RuleViolation;
use Illuminate\Support\Facades\DB;

final class StudentService
{
    /** Kolom yang nilainya tidak boleh masuk jejak audit. */
    private const SENSITIVE = ['nik', 'mother_name'];

    public function __construct(
        private readonly AccountProvisioner $accounts,
        private readonly ActivityLogger $audit,
    ) {}

    /**
     * Membuat mahasiswa + akun (kata sandi acak, wajib ganti). `$audit=false` dipakai impor (dicatat per batch).
     */
    public function create(array $data, User $actor, bool $audit = true): Student
    {
        return DB::transaction(function () use ($data, $actor, $audit) {
            if (User::query()->where('username', $data['nim'])->exists()) {
                throw new RuleViolation('Data tidak valid.', ['nim' => ['NIM sudah dipakai sebagai username akun lain.']]);
            }
            $user = $this->accounts->createFor($data['nim'], $data['name'], Role::Mahasiswa);

            $student = Student::create([
                'user_id' => $user->id,
                'study_program_id' => $data['study_program_id'],
                'nim' => $data['nim'],
                'name' => $data['name'],
                'cohort' => $data['cohort'],
                'status' => StudentStatus::Aktif,
                'nik' => $data['nik'] ?? null,
                'mother_name' => $data['mother_name'] ?? null,
                'birth_date' => $data['birth_date'] ?? null,
                'phone' => $data['phone'] ?? null,
            ]);

            if (! empty($data['advisor_lecturer_id'])) {
                $this->assign($student, (int) $data['advisor_lecturer_id']);
            }
            if ($audit) {
                $this->audit->record('students.created', $actor, $student, ['after' => $this->safe($data)]);
            }

            return $student;
        });
    }

    /**
     * Ubah hanya kolom yang dikirim. Mengembalikan daftar kolom yang benar-benar berubah lewat `changed`.
     *
     * @return array{student: Student, changed: list<string>}
     */
    public function update(Student $student, array $data, User $actor, bool $audit = true): array
    {
        return DB::transaction(function () use ($student, $data, $actor, $audit) {
            $fields = ['name', 'study_program_id', 'cohort', 'nik', 'mother_name', 'birth_date', 'phone'];
            $before = [];
            $after = [];
            foreach ($fields as $f) {
                if (! array_key_exists($f, $data)) {
                    continue;
                }
                $old = $student->{$f};
                $new = $data[$f];
                if ($this->same($old, $new)) {
                    continue;
                }
                $before[$f] = $old instanceof \DateTimeInterface ? $old->format('Y-m-d') : $old;
                $after[$f] = $new;
            }
            if ($after !== []) {
                $student->update($after);
                if (isset($after['name'])) {
                    $student->loadMissing('user')->user?->update(['name' => $after['name']]);
                }
            }

            $advisorChanged = false;
            if (! empty($data['advisor_lecturer_id'])) {
                $advisorChanged = $this->assignIfChanged($student, (int) $data['advisor_lecturer_id']);
            }

            $changed = array_keys($after);
            if ($advisorChanged) {
                $changed[] = 'advisor_lecturer_id';
            }
            if ($audit && $changed !== []) {
                $this->audit->record('students.updated', $actor, $student, [
                    'before' => $this->safe($before), 'after' => $this->safe($after),
                    'changed' => $changed,
                ]);
            }

            return ['student' => $student->refresh(), 'changed' => $changed];
        });
    }

    public function setStatus(Student $student, StudentStatus $status, User $actor): Student
    {
        if (! in_array($status, [StudentStatus::Aktif, StudentStatus::Nonaktif], true)) {
            throw new Conflict('Status cuti dan lulus ditetapkan lewat alurnya sendiri (cuti akademik, kelulusan).');
        }
        $before = $student->status;
        if ($before === $status) {
            return $student;
        }

        DB::transaction(function () use ($student, $status, $before, $actor) {
            $student->update(['status' => $status]);
            if ($student->user_id !== null) {
                $active = $status === StudentStatus::Aktif;
                $student->user()->update(['is_active' => $active]);
                if (! $active) {
                    $student->user()->first()?->tokens()->delete();
                }
            }
            $this->audit->record('students.status_changed', $actor, $student, [
                'before' => ['status' => $before->value], 'after' => ['status' => $status->value],
            ]);
        });

        return $student->refresh();
    }

    public function setAdvisor(Student $student, Lecturer $lecturer, User $actor): Student
    {
        $this->assertCanAdvise($lecturer);
        DB::transaction(function () use ($student, $lecturer, $actor) {
            $previous = $student->advisorAssignments()->whereNull('ends_on')->first();
            if ($previous?->lecturer_id === $lecturer->id) {
                return;
            }
            $this->assign($student, $lecturer->id);
            $this->audit->record('students.advisor_changed', $actor, $student, [
                'before' => ['lecturer_id' => $previous?->lecturer_id], 'after' => ['lecturer_id' => $lecturer->id],
            ]);
        });

        return $student;
    }

    private function assignIfChanged(Student $student, int $lecturerId): bool
    {
        $current = $student->advisorAssignments()->whereNull('ends_on')->first();
        if ($current?->lecturer_id === $lecturerId) {
            return false;
        }
        $this->assign($student, $lecturerId);

        return true;
    }

    /** Menutup penugasan lama (riwayat tersimpan) dan membuka yang baru. */
    private function assign(Student $student, int $lecturerId): void
    {
        $lecturer = Lecturer::query()->findOrFail($lecturerId);
        $this->assertCanAdvise($lecturer);

        $today = Clock::campusToday()->toDateString();
        AdvisorAssignment::query()->where('student_id', $student->id)->whereNull('ends_on')->update(['ends_on' => $today]);
        AdvisorAssignment::create(['student_id' => $student->id, 'lecturer_id' => $lecturerId, 'starts_on' => $today]);
    }

    private function assertCanAdvise(Lecturer $lecturer): void
    {
        if (! $lecturer->is_active) {
            throw new RuleViolation('Data tidak valid.', ['advisor_lecturer_id' => ['Dosen wali harus dosen aktif.']]);
        }
    }

    private function same(mixed $old, mixed $new): bool
    {
        if ($old instanceof \DateTimeInterface) {
            $old = $old->format('Y-m-d');
        }

        return (string) $old === (string) $new;
    }

    /** @param  array<string, mixed>  $data */
    private function safe(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            $out[$k] = in_array($k, self::SENSITIVE, true) ? '[disembunyikan]' : $v;
        }

        return $out;
    }
}
