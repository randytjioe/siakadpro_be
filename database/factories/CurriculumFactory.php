<?php

namespace Database\Factories;

use App\Domain\Academic\Models\StudyProgram;
use App\Domain\Curriculum\Models\Curriculum;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Curriculum> */
class CurriculumFactory extends Factory
{
    protected $model = Curriculum::class;

    public function definition(): array
    {
        return [
            'study_program_id' => StudyProgram::factory(),
            'code' => 'K'.fake()->unique()->numerify('####'),
            'name' => 'Kurikulum '.fake()->word(),
            'effective_from_year' => 2024,
            'is_active' => true,
        ];
    }
}
