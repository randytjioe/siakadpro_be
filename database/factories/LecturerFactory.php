<?php

namespace Database\Factories;

use App\Domain\Academic\Models\StudyProgram;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;
use App\Domain\People\Models\Lecturer;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Lecturer> */
class LecturerFactory extends Factory
{
    protected $model = Lecturer::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory()->withRoles(Role::Dosen),
            'study_program_id' => StudyProgram::factory(),
            'nidn' => fake()->unique()->numerify('00########'),
            'nip' => null,
            'name' => 'Dr. '.fake()->name(),
            'phone' => null,
            'is_active' => true,
        ];
    }
}
