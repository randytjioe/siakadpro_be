<?php

namespace Tests\Feature\Identity;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\ActivityLog;
use App\Domain\Identity\Models\User;
use App\Domain\People\Models\Student;
use Database\Factories\UserFactory;
use Tests\TestCase;

class UserAdminTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->signInAs(Role::SuperAdmin);
    }

    public function test_membuat_akun_staf_menampilkan_kata_sandi_sementara_sekali(): void
    {
        $res = $this->postJson('/api/v1/users', [
            'username' => 'hendra', 'name' => 'Hendra Gunawan', 'roles' => ['keuangan', 'dosen'],
        ])->assertStatus(201)->assertJsonPath('data.user.username', 'hendra')->assertJsonCount(2, 'data.user.roles');

        $temporary = $res->json('data.temporary_password');
        $this->assertGreaterThanOrEqual(12, strlen($temporary));
        $user = User::query()->where('username', 'hendra')->firstOrFail();
        $this->assertTrue($user->must_change_password);
        $this->assertNotSame($temporary, $user->password); // tersimpan sebagai hash

        // tidak ada endpoint yang membaca kembali kata sandi
        $this->getJson("/api/v1/users/{$user->id}")->assertOk()->assertJsonMissingPath('data.temporary_password')->assertJsonMissingPath('data.password');

        // kata sandi sementara berfungsi untuk login tetapi akun dikunci sampai diganti
        $this->postJson('/api/v1/auth/login', ['username' => 'hendra', 'password' => $temporary])->assertOk();
        $log = ActivityLog::query()->where('action', 'users.created')->firstOrFail();
        $this->assertStringNotContainsString($temporary, json_encode($log->properties));
    }

    public function test_validasi_pembuatan_akun(): void
    {
        $this->makeUser(Role::Baak, ['username' => 'sri']);

        $this->postJson('/api/v1/users', ['username' => 'sri', 'name' => 'X', 'roles' => ['baak']])->assertStatus(422)->assertJsonValidationErrors('username');
        $this->postJson('/api/v1/users', ['username' => 'a b', 'name' => 'X', 'roles' => ['baak']])->assertStatus(422)->assertJsonValidationErrors('username');
        $this->postJson('/api/v1/users', ['username' => 'baru', 'name' => 'X', 'roles' => []])->assertStatus(422)->assertJsonValidationErrors('roles');
        $this->postJson('/api/v1/users', ['username' => 'baru', 'name' => 'X', 'roles' => ['dewa']])->assertStatus(422)->assertJsonValidationErrors('roles.0');
        $this->postJson('/api/v1/users', ['username' => 'baru', 'name' => 'X', 'roles' => ['baak', 'baak']])->assertStatus(422)->assertJsonValidationErrors('roles.0');
    }

    public function test_mengubah_peran_tercatat_sebelum_sesudah_dan_mencabut_token_peran_yang_dilepas(): void
    {
        $target = $this->makeUser([Role::Baak, Role::Dosen]);
        $baakToken = $this->useTokenFor($target, Role::Baak);
        $dosenToken = $this->useTokenFor($target, Role::Dosen);
        $this->signInAs(Role::SuperAdmin, $this->admin);

        $this->putJson("/api/v1/users/{$target->id}/roles", ['roles' => ['dosen', 'kaprodi']])->assertOk()->assertJsonCount(2, 'data.roles');

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $baakToken]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $dosenToken]);
        $log = ActivityLog::query()->where('action', 'users.roles_changed')->firstOrFail();
        $this->assertEqualsCanonicalizing(['baak', 'dosen'], $log->properties['before']['roles']);
        $this->assertEqualsCanonicalizing(['dosen', 'kaprodi'], $log->properties['after']['roles']);
        $this->assertSame($this->admin->id, $log->user_id);
        $this->assertSame($target->id, $log->subject_id);
    }

    public function test_peran_super_admin_terakhir_tidak_dapat_dicabut_atau_dinonaktifkan(): void
    {
        $other = $this->makeUser(Role::SuperAdmin);

        // ada dua super admin: boleh mencabut peran yang lain
        $this->putJson("/api/v1/users/{$other->id}/roles", ['roles' => ['baak']])->assertOk();

        // tinggal satu: tidak boleh
        $this->putJson("/api/v1/users/{$this->admin->id}/roles", ['roles' => ['baak']])->assertStatus(409);
        $this->assertTrue($this->admin->refresh()->hasRole(Role::SuperAdmin));

        $second = $this->makeUser(Role::SuperAdmin);
        $this->postJson("/api/v1/users/{$second->id}/deactivate")->assertOk();
        $third = $this->makeUser(Role::SuperAdmin);
        $this->postJson("/api/v1/users/{$third->id}/deactivate")->assertOk();
        $this->assertTrue($this->admin->refresh()->is_active);
    }

    public function test_tidak_dapat_menonaktifkan_diri_sendiri(): void
    {
        $this->postJson("/api/v1/users/{$this->admin->id}/deactivate")->assertStatus(409);
        $this->assertTrue($this->admin->refresh()->is_active);
    }

    public function test_nonaktifkan_mencabut_semua_token_dan_aktifkan_memulihkan_login(): void
    {
        $target = $this->makeUser(Role::Baak);
        $target->createToken('a');
        $target->createToken('b');

        $this->postJson("/api/v1/users/{$target->id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertSame(0, $target->tokens()->count());
        $this->postJson('/api/v1/auth/login', ['username' => $target->username, 'password' => UserFactory::TEST_PASSWORD])->assertStatus(401);

        $this->signInAs(Role::SuperAdmin, $this->admin);
        $this->postJson("/api/v1/users/{$target->id}/activate")->assertOk();
        $this->postJson('/api/v1/auth/login', ['username' => $target->username, 'password' => UserFactory::TEST_PASSWORD])->assertOk();
    }

    public function test_reset_kata_sandi_mewajibkan_ganti_dan_mencabut_token(): void
    {
        $target = $this->makeUser(Role::Baak);
        $target->createToken('hp');

        $temporary = $this->postJson("/api/v1/users/{$target->id}/reset-password")->assertOk()->json('data.temporary_password');

        $this->assertSame(0, $target->tokens()->count());
        $this->assertTrue($target->refresh()->must_change_password);
        $this->postJson('/api/v1/auth/login', ['username' => $target->username, 'password' => UserFactory::TEST_PASSWORD])->assertStatus(401);
        $token = $this->postJson('/api/v1/auth/login', ['username' => $target->username, 'password' => $temporary])->assertOk()->json('data.token');

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/students')->assertStatus(403)->assertJsonPath('code', 'password_change_required');
        $log = ActivityLog::query()->where('action', 'users.password_reset')->firstOrFail();
        $this->assertStringNotContainsString($temporary, json_encode($log->properties));
    }

    public function test_lingkup_prodi_hanya_untuk_akun_kaprodi_dan_memengaruhi_data_yang_terlihat(): void
    {
        $campus = $this->makeCampus();
        $kaprodi = $this->makeUser(Role::Kaprodi);
        $dosen = $this->makeUser(Role::Dosen);
        Student::factory()->create(['study_program_id' => $campus['ti']->id]);
        Student::factory()->create(['study_program_id' => $campus['si']->id]);

        $this->putJson("/api/v1/users/{$dosen->id}/program-scopes", ['study_program_ids' => [$campus['ti']->id]])->assertStatus(422);
        $this->putJson("/api/v1/users/{$kaprodi->id}/program-scopes", ['study_program_ids' => [9999]])->assertStatus(422);
        $this->putJson("/api/v1/users/{$kaprodi->id}/program-scopes", ['study_program_ids' => [$campus['ti']->id]])->assertOk()
            ->assertJsonPath('data.study_program_ids', [$campus['ti']->id]);

        $this->signInAs(Role::Kaprodi, $kaprodi);
        $this->getJson('/api/v1/students')->assertOk()->assertJsonPath('meta.total', 1);

        $this->signInAs(Role::SuperAdmin, $this->admin);
        $this->putJson("/api/v1/users/{$kaprodi->id}/program-scopes", ['study_program_ids' => []])->assertOk();
        $this->signInAs(Role::Kaprodi, $kaprodi);
        $this->getJson('/api/v1/students')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_daftar_pengguna_mendukung_filter_peran_status_dan_pencarian(): void
    {
        $this->makeUser(Role::Baak, ['username' => 'sri', 'name' => 'Sri Handayani']);
        $this->makeUser(Role::Keuangan, ['username' => 'hendra', 'name' => 'Hendra']);
        $this->makeUser(Role::Keuangan, ['username' => 'tono', 'name' => 'Tono', 'is_active' => false]);

        $this->getJson('/api/v1/users?role=keuangan')->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/users?role=keuangan&is_active=1')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/users?q=sri')->assertOk()->assertJsonPath('data.0.username', 'sri');
    }

    /** Membuat token untuk peran tertentu tanpa mengubah header; mengembalikan id token. */
    private function useTokenFor(User $user, Role $role): int
    {
        $new = $user->createToken('t');
        $new->accessToken->forceFill(['active_role' => $role->value])->save();

        return $new->accessToken->id;
    }
}
