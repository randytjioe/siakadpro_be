<?php

namespace Database\Factories;

use App\Domain\Academic\Models\StudyProgram;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;
use App\Domain\People\Enums\StudentStatus;
use App\Domain\People\Models\Student;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Student> */
class StudentFactory extends Factory
{
    protected $model = Student::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory()->withRoles(Role::Mahasiswa),
            'study_program_id' => StudyProgram::factory(),
            'nim' => fake()->unique()->numerify('23111########'),
            'name' => fake()->name(),
            'cohort' => 2023,
            'status' => StudentStatus::Aktif,
            'nik' => null,
            'mother_name' => null,
            'birth_date' => null,
            'phone' => null,
        ];
    }
}
