<?php

namespace Tests\Feature\Auth;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\ActivityLog;
use App\Domain\Identity\Models\RoleAssignment;
use App\Domain\Identity\Models\User;
use Database\Factories\UserFactory;
use Tests\TestCase;

class RoleSwitchAndPasswordTest extends TestCase
{
    public function test_ganti_peran_ke_peran_yang_dimiliki_berhasil_dan_dicatat(): void
    {
        $user = $this->makeUser([Role::Dosen, Role::Kaprodi]);
        $this->useToken($user, Role::Dosen);

        $this->postJson('/api/v1/auth/switch-role', ['role' => 'kaprodi'])->assertOk()
            ->assertJsonPath('data.active_role.value', 'kaprodi');

        $log = ActivityLog::query()->where('action', 'auth.role_switched')->firstOrFail();
        $this->assertSame(['active_role' => 'dosen'], $log->properties['before']);
        $this->assertSame(['active_role' => 'kaprodi'], $log->properties['after']);
    }

    public function test_ganti_ke_peran_yang_tidak_dimiliki_403_dan_dicatat(): void
    {
        $user = $this->makeUser(Role::Dosen);
        $this->useToken($user, Role::Dosen);

        $this->postJson('/api/v1/auth/switch-role', ['role' => 'super_admin'])->assertStatus(403);
        $this->postJson('/api/v1/auth/switch-role', ['role' => 'bukan-peran'])->assertStatus(403);

        $this->assertSame(2, ActivityLog::query()->where('action', 'auth.role_switch_denied')->count());
        $this->getJson('/api/v1/me')->assertJsonPath('data.active_role.value', 'dosen');
    }

    public function test_hak_mengikuti_peran_aktif_bukan_gabungan_semua_peran(): void
    {
        // Akun BAAK + dosen: sebagai dosen tidak boleh membuat periode; sebagai BAAK boleh.
        $user = $this->makeUser([Role::Baak, Role::Dosen]);

        $this->useToken($user, Role::Dosen);
        $this->postJson('/api/v1/periods', ['year' => 2027, 'term' => 1])->assertStatus(403);

        $this->postJson('/api/v1/auth/switch-role', ['role' => 'baak'])->assertOk();
        $this->postJson('/api/v1/periods', ['year' => 2027, 'term' => 1])->assertStatus(201);
    }

    public function test_peran_yang_dicabut_membuat_token_tidak_berlaku_lagi(): void
    {
        $user = $this->makeUser([Role::Baak, Role::Dosen]);
        $this->useToken($user, Role::Baak);
        $this->getJson('/api/v1/periods')->assertOk();

        RoleAssignment::query()->where('user_id', $user->id)->where('role', 'baak')->delete();
        $user->unsetRelation('roleAssignments');
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/periods')->assertStatus(403)
            ->assertJsonPath('message', 'Peran aktif tidak valid. Silakan masuk kembali.');
    }

    public function test_token_tanpa_peran_aktif_ditolak_gagal_tertutup(): void
    {
        $user = $this->makeUser(Role::Baak);
        $plain = $user->createToken('tanpa-peran')->plainTextToken; // active_role null
        $this->app['auth']->forgetGuards();

        $this->withToken($plain)->getJson('/api/v1/periods')->assertStatus(403);
    }

    public function test_akun_dinonaktifkan_langsung_ditolak_dengan_token_lama(): void
    {
        $user = $this->signInAs(Role::Baak);
        $user->update(['is_active' => false]);
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/periods')->assertStatus(401);
    }

    public function test_akun_dengan_kata_sandi_sementara_hanya_boleh_mengganti_kata_sandi(): void
    {
        $user = $this->makeUser(Role::Baak, ['must_change_password' => true]);
        $this->useToken($user, Role::Baak);

        $this->getJson('/api/v1/periods')->assertStatus(403)->assertJsonPath('code', 'password_change_required');
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.must_change_password', true);

        $this->postJson('/api/v1/auth/change-password', [
            'current_password' => UserFactory::TEST_PASSWORD,
            'password' => 'kata-sandi-baru-1',
            'password_confirmation' => 'kata-sandi-baru-1',
        ])->assertOk();

        $this->assertFalse($user->refresh()->must_change_password);
        $this->getJson('/api/v1/periods')->assertOk();
    }

    public function test_ganti_kata_sandi_validasi_dan_mencabut_token_lain(): void
    {
        $user = $this->makeUser(Role::Baak);
        $other = $user->createToken('perangkat-lain');
        $this->useToken($user, Role::Baak);

        $this->postJson('/api/v1/auth/change-password', [
            'current_password' => 'bukan-yang-benar', 'password' => 'kata-sandi-baru-1', 'password_confirmation' => 'kata-sandi-baru-1',
        ])->assertStatus(422)->assertJsonValidationErrors('current_password');

        $this->postJson('/api/v1/auth/change-password', [
            'current_password' => UserFactory::TEST_PASSWORD, 'password' => 'pendek', 'password_confirmation' => 'pendek',
        ])->assertStatus(422)->assertJsonValidationErrors('password');

        $this->postJson('/api/v1/auth/change-password', [
            'current_password' => UserFactory::TEST_PASSWORD, 'password' => 'kata-sandi-baru-1', 'password_confirmation' => 'kata-sandi-baru-1',
        ])->assertOk();

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $other->accessToken->id]);
        $this->assertNotNull(User::query()->find($user->id));
        $this->postJson('/api/v1/auth/login', ['username' => $user->username, 'password' => 'kata-sandi-baru-1'])->assertOk();
    }

    public function test_pencabutan_token_sebagian_tidak_membuat_token_saat_ini_hilang(): void
    {
        $user = $this->signInAs(Role::Baak);

        $this->postJson('/api/v1/auth/change-password', [
            'current_password' => UserFactory::TEST_PASSWORD, 'password' => 'kata-sandi-baru-1', 'password_confirmation' => 'kata-sandi-baru-1',
        ])->assertOk();

        $this->getJson('/api/v1/me')->assertOk();
        $this->assertSame(1, $user->tokens()->count());
    }
}
