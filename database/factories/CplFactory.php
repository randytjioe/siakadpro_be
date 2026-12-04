<?php

namespace Database\Factories;

use App\Domain\Academic\Models\StudyProgram;
use App\Domain\Curriculum\Models\Cpl;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Cpl> */
class CplFactory extends Factory
{
    protected $model = Cpl::class;

    public function definition(): array
    {
        return ['study_program_id' => StudyProgram::factory(), 'code' => 'CPL'.fake()->unique()->numerify('###'), 'description' => fake()->sentence()];
    }
}
