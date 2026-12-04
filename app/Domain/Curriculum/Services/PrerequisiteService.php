<?php

declare(strict_types=1);

namespace App\Domain\Curriculum\Services;

use App\Domain\Academic\Services\AcademicRules;
use App\Domain\Curriculum\Models\Course;
use App\Domain\Curriculum\Models\CoursePrerequisite;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\ActivityLogger;
use App\Support\RuleViolation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Prasyarat MK: satu kurikulum, tanpa diri sendiri, urutan semester terjaga, huruf min dari skala nilai,
 * dan TIDAK BOLEH membentuk siklus (A->B->A).
 */
final class PrerequisiteService
{
    public function __construct(
        private readonly AcademicRules $rules,
        private readonly ActivityLogger $audit,
    ) {}

    /**
     * Mengganti seluruh daftar prasyarat sebuah MK.
     *
     * @param  list<array{prerequisite_id: int, min_grade?: string, allow_concurrent?: bool}>  $items
     */
    public function sync(Course $course, array $items, User $actor): Collection
    {
        $ids = array_map(fn ($i) => (int) $i['prerequisite_id'], $items);
        if (count($ids) !== count(array_unique($ids))) {
            throw new RuleViolation('Data tidak valid.', ['prerequisites' => ['Prasyarat duplikat.']]);
        }

        $targets = Course::query()->whereIn('id', $ids)->get()->keyBy('id');
        foreach ($items as $i => $item) {
            $prereq = $targets->get((int) $item['prerequisite_id']);
            $concurrent = (bool) ($item['allow_concurrent'] ?? false);
            $grade = (string) ($item['min_grade'] ?? 'D');

            if ($prereq === null || $prereq->curriculum_id !== $course->curriculum_id) {
                throw new RuleViolation('Data tidak valid.', ["prerequisites.$i.prerequisite_id" => ['Prasyarat harus mata kuliah pada kurikulum yang sama.']]);
            }
            if ($prereq->id === $course->id) {
                throw new RuleViolation('Data tidak valid.', ["prerequisites.$i.prerequisite_id" => ['Mata kuliah tidak boleh menjadi prasyarat dirinya sendiri.']]);
            }
            if (! self::semesterOrderOk($prereq->semester, $course->semester, $concurrent)) {
                throw new RuleViolation('Data tidak valid.', ["prerequisites.$i.prerequisite_id" => ["Prasyarat {$prereq->code} (semester {$prereq->semester}) harus berada di semester sebelum {$course->code} (semester {$course->semester})."]]);
            }
            if (! $this->rules->isGradeLetter($grade)) {
                throw new RuleViolation('Data tidak valid.', ["prerequisites.$i.min_grade" => ['Nilai minimum tidak ada dalam skala nilai.']]);
            }
        }

        if ($cycle = $this->findCycle($course, $ids)) {
            throw new RuleViolation('Data tidak valid.', ['prerequisites' => ['Prasyarat membentuk siklus: '.implode(' → ', $cycle).'.']]);
        }

        $before = $this->snapshot($course);

        DB::transaction(function () use ($course, $items, $ids) {
            CoursePrerequisite::query()->where('course_id', $course->id)->whereNotIn('prerequisite_id', $ids)->delete();
            foreach ($items as $item) {
                CoursePrerequisite::query()->updateOrCreate(
                    ['course_id' => $course->id, 'prerequisite_id' => (int) $item['prerequisite_id']],
                    ['min_grade' => $item['min_grade'] ?? 'D', 'allow_concurrent' => (bool) ($item['allow_concurrent'] ?? false)],
                );
            }
        });

        $this->audit->record('courses.prerequisites_changed', $actor, $course, [
            'before' => $before, 'after' => $this->snapshot($course),
        ]);

        return CoursePrerequisite::query()->with('prerequisite')->where('course_id', $course->id)->get();
    }

    /** Prasyarat boleh di semester lebih awal; bersamaan (concurrent) boleh di semester yang sama. */
    public static function semesterOrderOk(int $prerequisiteSemester, int $courseSemester, bool $concurrent): bool
    {
        return $concurrent ? $prerequisiteSemester <= $courseSemester : $prerequisiteSemester < $courseSemester;
    }

    /**
     * Mencari siklus bila $course memakai $newPrereqIds sebagai prasyarat (menggantikan yang lama).
     *
     * @param  list<int>  $newPrereqIds
     * @return list<string>|null kode MK sepanjang siklus
     */
    private function findCycle(Course $course, array $newPrereqIds): ?array
    {
        $graph = CoursePrerequisite::query()
            ->whereHas('course', fn ($q) => $q->where('curriculum_id', $course->curriculum_id))
            ->where('course_id', '!=', $course->id)
            ->get()->groupBy('course_id')
            ->map(fn (Collection $rows) => $rows->pluck('prerequisite_id')->map(fn ($v) => (int) $v)->all())
            ->all();
        $graph[$course->id] = $newPrereqIds;

        $codes = Course::query()->where('curriculum_id', $course->curriculum_id)->pluck('code', 'id')->all();

        // Siklus yang melalui $course: cari jalur dari $course kembali ke $course.
        $path = [];
        $visiting = [];
        $walk = function (int $node) use (&$walk, &$path, &$visiting, $graph, $course): bool {
            $path[] = $node;
            $visiting[$node] = true;
            foreach ($graph[$node] ?? [] as $next) {
                if ($next === $course->id) {
                    $path[] = $next;

                    return true;
                }
                if (! isset($visiting[$next]) && $walk($next)) {
                    return true;
                }
            }
            array_pop($path);

            return false;
        };

        return $walk($course->id) ? array_map(fn (int $id) => $codes[$id] ?? (string) $id, $path) : null;
    }

    /** @return list<array<string, mixed>> */
    private function snapshot(Course $course): array
    {
        return CoursePrerequisite::query()->where('course_id', $course->id)->orderBy('prerequisite_id')->get()
            ->map(fn ($p) => $p->only(['prerequisite_id', 'min_grade', 'allow_concurrent']))->all();
    }
}
