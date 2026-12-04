<?php

declare(strict_types=1);

namespace App\Domain\Classes\Services;

use App\Domain\Academic\Enums\PeriodStatus;
use App\Domain\Academic\Models\AcademicPeriod;
use App\Domain\Academic\Models\Room;
use App\Domain\Classes\Models\ClassMeeting;
use App\Domain\Classes\Models\CourseClass;
use App\Domain\Curriculum\Models\Course;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\ActivityLogger;
use App\Domain\People\Models\Lecturer;
use App\Support\Conflict;
use App\Support\RuleViolation;
use Illuminate\Support\Facades\DB;

/**
 * Kelas paralel + dosen pengampu + jadwal mingguan (rules/06 §3).
 * Penyimpanan jadwal berjalan dalam SATU transaksi yang mengunci baris ruang dan dosen terlibat (urut id agar tidak
 * saling tunggu), lalu memeriksa bentrok. Di MySQL penguncian itu menserialkan dua penyimpanan yang berebut
 * ruang/dosen yang sama; di SQLite (test) semua tulis memang berurutan.
 */
final class ClassService
{
    public function __construct(
        private readonly ScheduleConflictDetector $detector,
        private readonly ActivityLogger $audit,
    ) {}

    /**
     * @param  array{academic_period_id: int, course_id: int, section: string, capacity: int, lecturer_ids: list<int>, coordinator_id?: int|null, meetings?: list<array{day: int, starts_at: string, ends_at: string, room_id: int}>}  $data
     */
    public function create(array $data, User $actor): CourseClass
    {
        $period = AcademicPeriod::query()->findOrFail($data['academic_period_id']);
        $this->assertPeriodOpen($period);

        $course = Course::query()->with('curriculum:id,study_program_id')->findOrFail($data['course_id']);
        if (! $course->is_active) {
            throw new RuleViolation('Data tidak valid.', ['course_id' => ['Mata kuliah tidak aktif.']]);
        }

        $lecturerIds = array_values(array_unique(array_map('intval', $data['lecturer_ids'])));
        $meetings = $this->normalizeMeetings($data['meetings'] ?? []);

        return DB::transaction(function () use ($data, $period, $course, $lecturerIds, $meetings, $actor) {
            $this->lockResources($meetings, $lecturerIds);
            $this->assertNoConflict($period->id, $meetings, $lecturerIds, null);

            $class = CourseClass::create([
                'academic_period_id' => $period->id,
                'course_id' => $course->id,
                'study_program_id' => $course->curriculum->study_program_id,
                'section' => $data['section'],
                'capacity' => $data['capacity'],
                'is_active' => true,
            ])->refresh();
            $this->syncLecturers($class, $lecturerIds, $data['coordinator_id'] ?? null);
            $this->writeMeetings($class, $meetings);

            $this->audit->record('classes.created', $actor, $class, [
                'after' => ['course_id' => $course->id, 'section' => $class->section, 'capacity' => $class->capacity, 'lecturers' => $lecturerIds, 'meetings' => count($meetings)],
            ]);

            return $class;
        });
    }

    /**
     * Ubah sebagian: kapasitas, aktif/nonaktif, dosen, jadwal. Mata kuliah dan periode tidak dapat dipindah.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(CourseClass $class, array $data, User $actor): CourseClass
    {
        $this->assertPeriodOpen($class->period()->firstOrFail());

        return DB::transaction(function () use ($class, $data, $actor) {
            // Kunci baris kelas agar perubahan kapasitas tidak berpapasan dengan penambahan KRS (Sesi 3).
            $class = CourseClass::query()->whereKey($class->id)->lockForUpdate()->firstOrFail();

            if (array_key_exists('capacity', $data) && (int) $data['capacity'] < $class->enrolled_count) {
                throw new RuleViolation('Data tidak valid.', ['capacity' => ["Kapasitas tidak boleh di bawah jumlah peserta ({$class->enrolled_count})."]]);
            }

            $before = $class->only(['section', 'capacity', 'is_active']);
            $lecturerIds = isset($data['lecturer_ids'])
                ? array_values(array_unique(array_map('intval', $data['lecturer_ids'])))
                : $class->lecturers()->pluck('lecturers.id')->map(fn ($id) => (int) $id)->all();
            $meetings = array_key_exists('meetings', $data)
                ? $this->normalizeMeetings($data['meetings'])
                : $class->meetings()->get()->map(fn (ClassMeeting $m) => ['day' => $m->day, 'starts_at' => $m->starts_at, 'ends_at' => $m->ends_at, 'room_id' => $m->room_id])->all();

            // Dosen atau jadwal berubah -> periksa ulang bentrok dengan kunci.
            if (isset($data['lecturer_ids']) || array_key_exists('meetings', $data)) {
                $this->lockResources($meetings, $lecturerIds);
                $this->assertNoConflict($class->academic_period_id, $meetings, $lecturerIds, $class->id);
            }

            $class->fill(array_intersect_key($data, array_flip(['section', 'capacity', 'is_active'])))->save();
            if (isset($data['lecturer_ids'])) {
                $this->syncLecturers($class, $lecturerIds, $data['coordinator_id'] ?? null);
            }
            if (array_key_exists('meetings', $data)) {
                $this->writeMeetings($class, $meetings);
            }

            $this->audit->record('classes.updated', $actor, $class, [
                'before' => $before,
                'after' => $class->only(['section', 'capacity', 'is_active']) + [
                    'lecturers' => isset($data['lecturer_ids']) ? $lecturerIds : null,
                    'meetings' => array_key_exists('meetings', $data) ? count($meetings) : null,
                ],
            ]);

            return $class;
        });
    }

    /** Ganti seluruh jadwal mingguan satu kelas. */
    public function setMeetings(CourseClass $class, array $meetings, User $actor): CourseClass
    {
        return $this->update($class, ['meetings' => $meetings], $actor);
    }

    /**
     * @param  list<array<string, mixed>>  $meetings
     * @return list<array{day: int, starts_at: string, ends_at: string, room_id: int}>
     */
    private function normalizeMeetings(array $meetings): array
    {
        $out = [];
        foreach ($meetings as $i => $m) {
            if ($m['starts_at'] >= $m['ends_at']) {
                throw new RuleViolation('Data tidak valid.', ["meetings.$i.ends_at" => ['Jam selesai harus setelah jam mulai.']]);
            }
            $out[] = ['day' => (int) $m['day'], 'starts_at' => (string) $m['starts_at'], 'ends_at' => (string) $m['ends_at'], 'room_id' => (int) $m['room_id']];
        }

        return $out;
    }

    /**
     * @param  list<array{day: int, starts_at: string, ends_at: string, room_id: int}>  $meetings
     * @param  list<int>  $lecturerIds
     */
    private function assertNoConflict(int $periodId, array $meetings, array $lecturerIds, ?int $ignoreClassId): void
    {
        $messages = array_merge(
            $this->detector->internalConflicts($meetings),
            $this->detector->externalConflicts($periodId, $meetings, $lecturerIds, $ignoreClassId),
        );
        if ($messages !== []) {
            throw new RuleViolation('Jadwal bentrok. '.$messages[0], ['meetings' => $messages], 'schedule_conflict');
        }
    }

    /**
     * @param  list<array{day: int, starts_at: string, ends_at: string, room_id: int}>  $meetings
     * @param  list<int>  $lecturerIds
     */
    private function lockResources(array $meetings, array $lecturerIds): void
    {
        $roomIds = array_values(array_unique(array_column($meetings, 'room_id')));
        sort($roomIds);
        sort($lecturerIds);
        if ($roomIds !== []) {
            Room::query()->whereIn('id', $roomIds)->orderBy('id')->lockForUpdate()->get(['id']);
        }
        if ($lecturerIds !== []) {
            Lecturer::query()->whereIn('id', $lecturerIds)->orderBy('id')->lockForUpdate()->get(['id']);
        }
    }

    /** @param  list<int>  $lecturerIds */
    private function syncLecturers(CourseClass $class, array $lecturerIds, ?int $coordinatorId): void
    {
        $coordinator = $coordinatorId !== null && in_array($coordinatorId, $lecturerIds, true) ? $coordinatorId : $lecturerIds[0];
        $class->lecturers()->sync(collect($lecturerIds)->mapWithKeys(
            fn (int $id) => [$id => ['is_coordinator' => $id === $coordinator]],
        )->all());
    }

    /** @param  list<array{day: int, starts_at: string, ends_at: string, room_id: int}>  $meetings */
    private function writeMeetings(CourseClass $class, array $meetings): void
    {
        $class->meetings()->delete();
        foreach ($meetings as $m) {
            $class->meetings()->create($m);
        }
    }

    private function assertPeriodOpen(AcademicPeriod $period): void
    {
        if ($period->status === PeriodStatus::Closed) {
            throw new Conflict('Periode sudah ditutup; kelas tidak dapat diubah.');
        }
    }
}
