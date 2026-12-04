<?php

namespace Tests\Feature\Support;

use App\Console\Commands\MakeAdminCommand;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;
use Tests\TestCase;

class MakeAdminCommandTest extends TestCase
{
    public function test_membuat_super_admin_pertama_dengan_kata_sandi_dari_prompt(): void
    {
        $this->artisan('siakad:make-admin', ['username' => 'admin', 'name' => 'Admin Kampus'])
            ->expectsQuestion('Kata sandi (minimal 8 karakter)', 'sandi-admin-uji-1')
            ->expectsQuestion('Ulangi kata sandi', 'sandi-admin-uji-1')
            ->expectsOutput("Super Admin 'admin' dibuat.")
            ->assertSuccessful();

        $user = User::query()->where('username', 'admin')->firstOrFail();
        $this->assertSame([Role::SuperAdmin], $user->roles());
        $this->assertFalse($user->must_change_password);
        $this->postJson('/api/v1/auth/login', ['username' => 'admin', 'password' => 'sandi-admin-uji-1'])->assertOk()
            ->assertJsonPath('data.user.active_role.value', 'super_admin');
    }

    public function test_kata_sandi_pendek_atau_tidak_cocok_dan_username_ganda_ditolak(): void
    {
        $this->artisan('siakad:make-admin', ['username' => 'admin', 'name' => 'A'])
            ->expectsQuestion('Kata sandi (minimal 8 karakter)', 'pendek')
            ->expectsQuestion('Ulangi kata sandi', 'pendek')
            ->assertFailed();
        $this->artisan('siakad:make-admin', ['username' => 'admin', 'name' => 'A'])
            ->expectsQuestion('Kata sandi (minimal 8 karakter)', 'sandi-panjang-1')
            ->expectsQuestion('Ulangi kata sandi', 'sandi-lain-lagi-2')
            ->assertFailed();
        $this->assertDatabaseCount('users', 0);

        $this->makeUser(Role::Baak, ['username' => 'admin']);
        $this->artisan('siakad:make-admin', ['username' => 'admin', 'name' => 'A'])
            ->expectsQuestion('Kata sandi (minimal 8 karakter)', 'sandi-panjang-1')
            ->expectsQuestion('Ulangi kata sandi', 'sandi-panjang-1')
            ->assertFailed();
        $this->assertDatabaseCount('users', 1);
    }

    public function test_kata_sandi_tidak_diterima_sebagai_argumen_baris_perintah(): void
    {
        $signature = (new MakeAdminCommand)->getDefinition();

        $this->assertFalse($signature->hasArgument('password'));
        $this->assertFalse($signature->hasOption('password'));
    }
}
