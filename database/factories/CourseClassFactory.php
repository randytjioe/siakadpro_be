<?php

namespace Database\Factories;

use App\Domain\Academic\Models\AcademicPeriod;
use App\Domain\Classes\Models\CourseClass;
use App\Domain\Curriculum\Models\Course;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CourseClass> */
class CourseClassFactory extends Factory
{
    protected $model = CourseClass::class;

    public function definition(): array
    {
        return [
            'academic_period_id' => AcademicPeriod::factory(),
            'course_id' => Course::factory(),
            // Disalin dari kurikulum MK (service melakukan hal yang sama); diisi afterMaking agar konsisten.
            'study_program_id' => null,
            'section' => 'A',
            'capacity' => 40,
            'is_active' => true,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (CourseClass $class) {
            if ($class->study_program_id === null) {
                $class->study_program_id = Course::query()->with('curriculum')->findOrFail($class->course_id)->curriculum->study_program_id;
            }
        });
    }
}
