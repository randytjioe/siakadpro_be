<?php

namespace Database\Factories;

use App\Domain\Academic\Models\Room;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Room> */
class RoomFactory extends Factory
{
    protected $model = Room::class;

    public function definition(): array
    {
        return ['code' => 'R'.fake()->unique()->numerify('###'), 'name' => 'Ruang '.fake()->word(), 'capacity' => 40, 'kind' => 'kelas', 'is_active' => true];
    }
}
