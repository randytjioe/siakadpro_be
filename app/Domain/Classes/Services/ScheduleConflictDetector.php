<?php

declare(strict_types=1);

namespace App\Domain\Classes\Services;

use App\Domain\Classes\Enums\Weekday;
use App\Domain\Classes\Models\ClassMeeting;
use App\Domain\People\Models\Lecturer;

/**
 * Deteksi bentrok jadwal (rules/06 §3). Irisan = `start < other.end AND end > other.start` pada hari yang sama,
 * jadi dua pertemuan yang hanya bersentuhan (10.00 selesai, 10.00 mulai) BUKAN bentrok.
 * Hanya kelas aktif pada periode yang sama yang dibandingkan.
 */
final class ScheduleConflictDetector
{
    /** Dua rentang "HH:MM" beririsan? (urutan teks = urutan waktu). */
    public static function overlaps(string $startA, string $endA, string $startB, string $endB): bool
    {
        return $startA < $endB && $endA > $startB;
    }

    /**
     * Bentrok di dalam satu kelas: dosen yang sama mengajar, jadi pertemuan beririsan pada hari yang sama tidak mungkin.
     *
     * @param  list<array{day: int, starts_at: string, ends_at: string, room_id: int}>  $meetings
     * @return list<string>
     */
    public function internalConflicts(array $meetings): array
    {
        $out = [];
        $count = count($meetings);
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $a = $meetings[$i];
                $b = $meetings[$j];
                if ($a['day'] === $b['day'] && self::overlaps($a['starts_at'], $a['ends_at'], $b['starts_at'], $b['ends_at'])) {
                    $out[] = sprintf('Pertemuan %s %s dan %s saling beririsan.', Weekday::from($a['day'])->label(), self::range($a['starts_at'], $a['ends_at']), self::range($b['starts_at'], $b['ends_at']));
                }
            }
        }

        return $out;
    }

    /**
     * Bentrok terhadap kelas lain pada periode yang sama.
     *
     * @param  list<array{day: int, starts_at: string, ends_at: string, room_id: int}>  $meetings
     * @param  list<int>  $lecturerIds
     * @return list<string> pesan Indonesia yang menyebut kelas yang bertabrakan
     */
    public function externalConflicts(int $periodId, array $meetings, array $lecturerIds, ?int $ignoreClassId = null): array
    {
        $lecturerNames = Lecturer::query()->whereIn('id', $lecturerIds)->pluck('name', 'id')->all();
        $out = [];

        foreach ($meetings as $m) {
            $others = ClassMeeting::query()
                ->with(['courseClass.course:id,code', 'courseClass.lecturers:id,name', 'room:id,code'])
                ->where('class_meetings.day', $m['day'])
                ->where('class_meetings.starts_at', '<', $m['ends_at'])
                ->where('class_meetings.ends_at', '>', $m['starts_at'])
                ->whereHas('courseClass', function ($q) use ($periodId, $ignoreClassId) {
                    $q->where('classes.academic_period_id', $periodId)->where('classes.is_active', true)
                        ->when($ignoreClassId !== null, fn ($w) => $w->where('classes.id', '!=', $ignoreClassId));
                })
                ->where(function ($q) use ($m, $lecturerIds) {
                    $q->where('class_meetings.room_id', $m['room_id'])
                        ->orWhereHas('courseClass.lecturers', fn ($l) => $l->whereIn('lecturers.id', $lecturerIds));
                })
                ->get();

            foreach ($others as $other) {
                $where = sprintf('%s %s', Weekday::from($other->day)->label(), self::range($other->starts_at, $other->ends_at));
                $label = $other->courseClass->label();
                if ($other->room_id === $m['room_id']) {
                    $out[] = sprintf('Bentrok ruang %s dengan %s (%s).', $other->room->code, $label, $where);
                }
                foreach ($other->courseClass->lecturers as $lecturer) {
                    if (in_array($lecturer->id, $lecturerIds, true)) {
                        $out[] = sprintf('Bentrok dosen %s dengan %s (%s).', $lecturerNames[$lecturer->id] ?? $lecturer->name, $label, $where);
                    }
                }
            }
        }

        return array_values(array_unique($out));
    }

    public static function range(string $start, string $end): string
    {
        return str_replace(':', '.', $start).'–'.str_replace(':', '.', $end);
    }
}
