<?php

namespace Database\Factories;

use App\Domain\Academic\Models\Faculty;
use App\Domain\Academic\Models\StudyProgram;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<StudyProgram> */
class StudyProgramFactory extends Factory
{
    protected $model = StudyProgram::class;

    public function definition(): array
    {
        return [
            'faculty_id' => Faculty::factory(),
            'code' => 'P'.fake()->unique()->numerify('###'),
            'name' => 'Prodi '.fake()->word(),
            'degree' => 'S1',
            'is_active' => true,
        ];
    }
}
