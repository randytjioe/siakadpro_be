<?php

namespace Database\Factories;

use App\Domain\Curriculum\Models\Course;
use App\Domain\Curriculum\Models\Cpmk;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Cpmk> */
class CpmkFactory extends Factory
{
    protected $model = Cpmk::class;

    public function definition(): array
    {
        return ['course_id' => Course::factory(), 'code' => 'CPMK'.fake()->unique()->numerify('###'), 'description' => fake()->sentence()];
    }
}
