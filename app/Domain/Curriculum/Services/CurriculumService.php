<?php

declare(strict_types=1);

namespace App\Domain\Curriculum\Services;

use App\Domain\Curriculum\Models\Course;
use App\Domain\Curriculum\Models\CoursePrerequisite;
use App\Domain\Curriculum\Models\Curriculum;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\ActivityLogger;
use App\Support\RuleViolation;

final class CurriculumService
{
    public function __construct(private readonly ActivityLogger $audit) {}

    public function create(array $data, User $actor): Curriculum
    {
        $curriculum = Curriculum::create($data)->refresh();
        $this->audit->record('curricula.created', $actor, $curriculum, ['after' => $data]);

        return $curriculum;
    }

    public function update(Curriculum $curriculum, array $data, User $actor): Curriculum
    {
        $before = $curriculum->only(array_keys($data));
        $curriculum->update($data);
        $this->audit->record('curricula.updated', $actor, $curriculum, ['before' => $before, 'after' => $data]);

        return $curriculum;
    }

    public function createCourse(Curriculum $curriculum, array $data, User $actor): Course
    {
        $course = $curriculum->courses()->create($data)->refresh();
        $this->audit->record('courses.created', $actor, $course, ['after' => $data]);

        return $course;
    }

    public function updateCourse(Course $course, array $data, User $actor): Course
    {
        if (isset($data['semester']) && (int) $data['semester'] !== $course->semester) {
            $this->assertSemesterKeepsPrerequisitesValid($course, (int) $data['semester']);
        }

        $before = $course->only(array_keys($data));
        $course->update($data);
        $this->audit->record('courses.updated', $actor, $course, ['before' => $before, 'after' => $data]);

        return $course;
    }

    /** Memindah semester tidak boleh membuat prasyarat (ke dua arah) melanggar urutan semester. */
    private function assertSemesterKeepsPrerequisitesValid(Course $course, int $newSemester): void
    {
        $own = CoursePrerequisite::query()->with('prerequisite')->where('course_id', $course->id)->get();
        foreach ($own as $p) {
            if (! PrerequisiteService::semesterOrderOk($p->prerequisite->semester, $newSemester, $p->allow_concurrent)) {
                throw new RuleViolation('Data tidak valid.', ['semester' => ["Semester baru melanggar urutan prasyarat {$p->prerequisite->code}."]]);
            }
        }
        $dependents = CoursePrerequisite::query()->with('course')->where('prerequisite_id', $course->id)->get();
        foreach ($dependents as $d) {
            if (! PrerequisiteService::semesterOrderOk($newSemester, $d->course->semester, $d->allow_concurrent)) {
                throw new RuleViolation('Data tidak valid.', ['semester' => ["Semester baru melanggar urutan: {$d->course->code} mensyaratkan MK ini."]]);
            }
        }
    }
}
