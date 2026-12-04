<?php

namespace Database\Factories;

use App\Domain\Academic\Models\Faculty;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Faculty> */
class FacultyFactory extends Factory
{
    protected $model = Faculty::class;

    public function definition(): array
    {
        return ['code' => 'F'.fake()->unique()->numerify('###'), 'name' => 'Fakultas '.fake()->word(), 'is_active' => true];
    }
}
