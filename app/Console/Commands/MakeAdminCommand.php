<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\RoleAssignment;
use App\Domain\Identity\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Membuat Super Admin pertama (produksi). Kata sandi dibaca lewat prompt tersembunyi, tidak lewat argumen. */
#[Signature('siakad:make-admin {username : Username Super Admin} {name : Nama lengkap}')]
#[Description('Buat akun Super Admin (kata sandi diminta lewat prompt)')]
class MakeAdminCommand extends Command
{
    public function handle(): int
    {
        $username = (string) $this->argument('username');
        $name = (string) $this->argument('name');

        $password = (string) $this->secret('Kata sandi (minimal 8 karakter)');
        $confirm = (string) $this->secret('Ulangi kata sandi');

        $validator = Validator::make(
            ['username' => $username, 'name' => $name, 'password' => $password, 'password_confirmation' => $confirm],
            [
                'username' => ['required', 'regex:/^[A-Za-z0-9._-]+$/', 'max:100', 'unique:users,username'],
                'name' => ['required', 'max:150'],
                'password' => ['required', 'min:8', 'confirmed'],
            ],
        );
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        DB::transaction(function () use ($username, $name, $password) {
            $user = User::create(['username' => $username, 'name' => $name, 'password' => $password, 'is_active' => true, 'must_change_password' => false]);
            RoleAssignment::create(['user_id' => $user->id, 'role' => Role::SuperAdmin->value]);
        });
        $this->info("Super Admin '{$username}' dibuat.");

        return self::SUCCESS;
    }
}
