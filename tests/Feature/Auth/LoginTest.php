<?php

namespace Tests\Feature\Auth;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\ActivityLog;
use App\Domain\Identity\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class LoginTest extends TestCase
{
    private function login(string $username, string $password)
    {
        return $this->postJson('/api/v1/auth/login', ['username' => $username, 'password' => $password]);
    }

    public function test_login_berhasil_mengembalikan_token_dan_peran_aktif_default(): void
    {
        $user = $this->makeUser([Role::Dosen, Role::Kaprodi], ['username' => 'agus']);

        $res = $this->login('agus', UserFactory::TEST_PASSWORD)->assertOk();

        $res->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.user.username', 'agus')
            // prioritas: kaprodi sebelum dosen
            ->assertJsonPath('data.user.active_role.value', 'kaprodi')
            ->assertJsonCount(2, 'data.user.roles');
        $this->assertNotEmpty($res->json('data.token'));
        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_id' => $user->id, 'active_role' => 'kaprodi']);
        $this->assertNotNull($user->refresh()->last_login_at);
        $this->assertDatabaseHas('activity_logs', ['action' => 'auth.login', 'user_id' => $user->id]);
    }

    public function test_kata_sandi_salah_dan_akun_tidak_ada_memberi_pesan_yang_sama(): void
    {
        $this->makeUser(Role::Baak, ['username' => 'sri']);

        $wrong = $this->login('sri', 'salah-salah')->assertStatus(401);
        $unknown = $this->login('tidak-ada', 'apa-saja')->assertStatus(401);

        $this->assertSame($wrong->json('message'), $unknown->json('message'));
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertSame(2, ActivityLog::query()->where('action', 'auth.login_failed')->count());
    }

    public function test_akun_nonaktif_tidak_dapat_masuk_dan_pesannya_generik(): void
    {
        $this->makeUser(Role::Baak, ['username' => 'sri', 'is_active' => false]);

        $res = $this->login('sri', UserFactory::TEST_PASSWORD)->assertStatus(401);

        $this->assertStringNotContainsStringIgnoringCase('nonaktif', $res->json('message'));
        $this->assertDatabaseHas('activity_logs', ['action' => 'auth.login_failed']);
    }

    public function test_akun_tanpa_peran_ditolak_403(): void
    {
        User::factory()->create(['username' => 'kosong']);

        $this->login('kosong', UserFactory::TEST_PASSWORD)->assertStatus(403);
    }

    public function test_login_dibatasi_5_per_menit_per_ip_dan_akun(): void
    {
        $this->makeUser(Role::Baak, ['username' => 'sri']);

        for ($i = 0; $i < 5; $i++) {
            $this->login('sri', 'salah-salah')->assertStatus(401);
        }
        $this->login('sri', 'salah-salah')->assertStatus(429)
            ->assertJsonPath('message', 'Terlalu banyak percobaan. Coba lagi beberapa saat lagi.');
        // akun lain dari IP yang sama tidak ikut terkunci
        $this->login('lain', 'salah-salah')->assertStatus(401);
    }

    public function test_validasi_login_422_dengan_pesan_indonesia(): void
    {
        $this->postJson('/api/v1/auth/login', [])->assertStatus(422)
            ->assertJsonValidationErrors(['username', 'password']);
    }

    public function test_logout_mencabut_token(): void
    {
        $user = $this->makeUser(Role::Baak, ['username' => 'sri']);
        $token = $this->login('sri', UserFactory::TEST_PASSWORD)->json('data.token');

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertDatabaseCount('personal_access_tokens', 0);

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me')->assertStatus(401);
        $this->assertDatabaseHas('activity_logs', ['action' => 'auth.logout', 'user_id' => $user->id]);
    }

    public function test_tanpa_token_401_dengan_pesan_indonesia(): void
    {
        $this->getJson('/api/v1/me')->assertStatus(401)
            ->assertJsonPath('message', 'Anda belum masuk atau sesi telah berakhir.');
    }

    public function test_me_mengembalikan_pengguna_beserta_peran_aktif(): void
    {
        $user = $this->signInAs(Role::Pimpinan);

        $this->getJson('/api/v1/me')->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.active_role.value', 'pimpinan')
            ->assertJsonPath('data.active_role.label', 'Pimpinan')
            ->assertJsonMissingPath('data.password');
    }

    public function test_token_kedaluwarsa_ditolak(): void
    {
        $user = $this->signInAs(Role::Baak);
        Carbon::setTestNow('2026-10-31 04:00:01'); // > 12 jam
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/me')->assertStatus(401);
        $this->assertNotNull($user);
    }
}
