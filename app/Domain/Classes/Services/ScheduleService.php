<?php

declare(strict_types=1);

namespace App\Domain\Classes\Services;

use App\Domain\Academic\Enums\PeriodStatus;
use App\Domain\Academic\Models\AcademicPeriod;
use App\Domain\Classes\Models\ClassMeeting;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;
use App\Support\Clock;
use Carbon\CarbonInterface;

/**
 * Jadwal pribadi (rules/15 `schedule`). Dosen: pertemuan kelas yang diampu pada periode berjalan.
 * Mahasiswa: diisi dari KRS yang disetujui pada Sesi 3; sampai saat itu daftarnya kosong.
 */
final class ScheduleService
{
    /**
     * @return list<array<string, mixed>>
     */
    public function forUser(User $user, string $range, ?CarbonInterface $date = null): array
    {
        $date ??= Clock::campusToday();
        if ($user->activeRole() !== Role::Dosen) {
            return [];
        }

        $period = AcademicPeriod::query()->where('status', PeriodStatus::Active->value)->first();
        if ($period === null) {
            return [];
        }

        $meetings = ClassMeeting::query()
            ->with(['courseClass.course:id,code,name', 'room:id,code,name'])
            ->whereHas('courseClass', fn ($q) => $q
                ->where('classes.academic_period_id', $period->id)->where('classes.is_active', true)
                ->whereHas('lecturers', fn ($l) => $l->where('lecturers.user_id', $user->id)))
            ->when($range === 'day', fn ($q) => $q->where('class_meetings.day', $date->dayOfWeekIso))
            ->orderBy('class_meetings.day')->orderBy('class_meetings.starts_at')
            ->get();

        return $meetings->map(fn (ClassMeeting $m) => [
            'class_id' => $m->class_id,
            'course_code' => $m->courseClass->course->code,
            'course_name' => $m->courseClass->course->name,
            'section' => $m->courseClass->section,
            'day' => $m->day,
            'day_label' => $m->weekday()->label(),
            'starts_at' => $m->starts_at,
            'ends_at' => $m->ends_at,
            'room' => ['id' => $m->room->id, 'code' => $m->room->code, 'name' => $m->room->name],
        ])->values()->all();
    }
}
