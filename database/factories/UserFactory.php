<?php

namespace Database\Factories;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\RoleAssignment;
use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<User> */
class UserFactory extends Factory
{
    protected $model = User::class;

    /** Kata sandi uji: hanya untuk test (BCRYPT_ROUNDS=4). */
    public const TEST_PASSWORD = 'test-password-123';

    public function definition(): array
    {
        return [
            'username' => 'user'.fake()->unique()->numerify('######'),
            'name' => fake()->name(),
            'email' => null,
            'password' => self::TEST_PASSWORD,
            'is_active' => true,
            'must_change_password' => false,
        ];
    }

    /** @param  Role|list<Role>  $roles */
    public function withRoles(Role|array $roles): static
    {
        $roles = is_array($roles) ? $roles : [$roles];

        return $this->afterCreating(function (User $user) use ($roles) {
            foreach ($roles as $role) {
                RoleAssignment::create(['user_id' => $user->id, 'role' => $role->value]);
            }
        });
    }
}
