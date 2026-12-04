<?php

namespace Database\Factories;

use App\Domain\Finance\Models\FeeType;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<FeeType> */
class FeeTypeFactory extends Factory
{
    protected $model = FeeType::class;

    public function definition(): array
    {
        return ['code' => 'FT'.fake()->unique()->numerify('####'), 'name' => 'Biaya '.fake()->word(), 'is_active' => true];
    }

    public function ukt(): static
    {
        return $this->state(['code' => 'UKT', 'name' => 'UKT']);
    }
}
