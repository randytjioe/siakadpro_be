<?php

namespace Database\Factories;

use App\Domain\Curriculum\Enums\CourseKind;
use App\Domain\Curriculum\Models\Course;
use App\Domain\Curriculum\Models\Curriculum;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Course> */
class CourseFactory extends Factory
{
    protected $model = Course::class;

    public function definition(): array
    {
        return [
            'curriculum_id' => Curriculum::factory(),
            'code' => 'MK'.fake()->unique()->numerify('####'),
            'name' => 'Mata Kuliah '.fake()->word(),
            'credits' => 3,
            'semester' => 1,
            'kind' => CourseKind::Wajib,
            'is_active' => true,
        ];
    }
}
