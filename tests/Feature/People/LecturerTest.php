<?php

namespace Tests\Feature\People;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\RoleAssignment;
use App\Domain\Identity\Models\User;
use App\Domain\People\Models\Lecturer;
use App\Domain\People\Models\Student;
use Tests\TestCase;

class LecturerTest extends TestCase
{
    private array $campus;

    protected function setUp(): void
    {
        parent::setUp();
        $this->campus = $this->makeCampus();
        $this->signInAs(Role::Baak);
    }

    private function payload(array $over = []): array
    {
        return array_replace(['nidn' => '0012345678', 'name' => 'Dr. Rina Kartika, M.Kom.', 'study_program_id' => $this->campus['ti']->id, 'phone' => '081234567890'], $over);
    }

    public function test_membuat_dosen_dengan_nidn_beserta_akun_berperan_dosen(): void
    {
        $res = $this->postJson('/api/v1/lecturers', $this->payload())->assertStatus(201)
            ->assertJsonPath('data.nidn', '0012345678')->assertJsonPath('data.is_active', true)->assertJsonPath('data.study_program.code', 'TI');

        $lecturer = Lecturer::query()->findOrFail($res->json('data.id'));
        $user = User::query()->findOrFail($lecturer->user_id);
        $this->assertSame('0012345678', $user->username);
        $this->assertSame([Role::Dosen], $user->roles());
        $this->assertTrue($user->must_change_password);
    }

    public function test_dosen_dengan_nip_saja_diterima_dan_tanpa_keduanya_ditolak(): void
    {
        $this->postJson('/api/v1/lecturers', $this->payload(['nidn' => null, 'nip' => '198001012005011001']))->assertStatus(201)
            ->assertJsonPath('data.nip', '198001012005011001');
        $this->assertDatabaseHas('users', ['username' => '198001012005011001']);

        $this->postJson('/api/v1/lecturers', $this->payload(['nidn' => null, 'nip' => null]))->assertStatus(422)->assertJsonValidationErrors('nidn');
    }

    public function test_validasi_dan_keunikan_identitas_dosen(): void
    {
        $this->postJson('/api/v1/lecturers', $this->payload())->assertStatus(201);

        $this->postJson('/api/v1/lecturers', $this->payload(['name' => 'Lain']))->assertStatus(422)->assertJsonValidationErrors('nidn');
        $this->postJson('/api/v1/lecturers', $this->payload(['nidn' => '123']))->assertStatus(422)->assertJsonValidationErrors('nidn');
        $this->postJson('/api/v1/lecturers', $this->payload(['nidn' => '0099999999', 'nip' => '123']))->assertStatus(422)->assertJsonValidationErrors('nip');
        $this->postJson('/api/v1/lecturers', $this->payload(['nidn' => '0099999999', 'phone' => 'abc']))->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->postJson('/api/v1/lecturers', $this->payload(['nidn' => '0099999999', 'study_program_id' => 999]))->assertStatus(422)->assertJsonValidationErrors('study_program_id');
    }

    public function test_akun_yang_sudah_ada_dipakai_dan_diberi_peran_dosen(): void
    {
        $kaprodi = $this->makeUser(Role::Kaprodi, ['username' => '0012345678']);

        $res = $this->postJson('/api/v1/lecturers', $this->payload())->assertStatus(201);

        $this->assertSame($kaprodi->id, Lecturer::query()->find($res->json('data.id'))->user_id);
        $this->assertEqualsCanonicalizing([Role::Kaprodi, Role::Dosen], $kaprodi->refresh()->roles());
        $this->assertDatabaseCount('users', 2); // baak + kaprodi: tidak membuat akun ganda
    }

    public function test_username_milik_mahasiswa_tidak_dapat_dipakai_dosen(): void
    {
        Student::factory()->create(['study_program_id' => $this->campus['ti']->id])->user()->update(['username' => '0012345678']);

        $this->postJson('/api/v1/lecturers', $this->payload())->assertStatus(422)->assertJsonValidationErrors('nidn');
        $this->assertDatabaseCount('lecturers', 0);
    }

    public function test_ubah_dosen_menjaga_keunikan_dan_menyinkronkan_nama_akun(): void
    {
        $a = Lecturer::factory()->create(['nidn' => '0011111111', 'study_program_id' => $this->campus['ti']->id]);
        Lecturer::factory()->create(['nidn' => '0022222222', 'study_program_id' => $this->campus['ti']->id]);

        $this->putJson("/api/v1/lecturers/{$a->id}", ['nidn' => '0022222222'])->assertStatus(422)->assertJsonValidationErrors('nidn');
        $this->putJson("/api/v1/lecturers/{$a->id}", ['nidn' => '0011111111', 'name' => 'Nama Baru'])->assertOk()->assertJsonPath('data.name', 'Nama Baru');

        $this->assertSame('Nama Baru', User::query()->find($a->user_id)->name);
        $this->assertDatabaseHas('activity_logs', ['action' => 'lecturers.updated', 'subject_id' => $a->id]);
    }

    public function test_nonaktifkan_dosen_menutup_akun_hanya_bila_dosen_satu_satunya_peran(): void
    {
        $only = Lecturer::factory()->create(['study_program_id' => $this->campus['ti']->id]);
        $multi = Lecturer::factory()->create(['study_program_id' => $this->campus['ti']->id]);
        $multiUser = User::query()->find($multi->user_id);
        RoleAssignment::create(['user_id' => $multiUser->id, 'role' => 'kaprodi']);
        $multiUser->createToken('hp');

        $this->postJson("/api/v1/lecturers/{$only->id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
        $this->postJson("/api/v1/lecturers/{$multi->id}/deactivate")->assertOk();

        $this->assertFalse(User::query()->find($only->user_id)->is_active);
        $this->assertTrue($multiUser->refresh()->is_active, 'akun multi peran tetap aktif');
        $this->assertDatabaseHas('lecturers', ['id' => $only->id]); // tidak dihapus

        $this->postJson("/api/v1/lecturers/{$only->id}/activate")->assertOk()->assertJsonPath('data.is_active', true);
        $this->assertTrue(User::query()->find($only->user_id)->is_active);
    }

    public function test_nomor_hp_dosen_hanya_terlihat_oleh_pengelola(): void
    {
        $lecturer = Lecturer::factory()->create(['study_program_id' => $this->campus['ti']->id, 'phone' => '081234567890']);

        $this->getJson("/api/v1/lecturers/{$lecturer->id}")->assertOk()->assertJsonPath('data.phone', '081234567890');

        $this->signInAs(Role::Pimpinan);
        $this->getJson("/api/v1/lecturers/{$lecturer->id}")->assertOk()->assertJsonMissingPath('data.phone');
    }

    public function test_pencarian_dan_filter_prodi(): void
    {
        Lecturer::factory()->create(['name' => 'Dr. Agus Wibowo', 'nidn' => '0033333333', 'study_program_id' => $this->campus['ti']->id]);
        Lecturer::factory()->create(['name' => 'Dewi Anggraeni', 'nidn' => '0044444444', 'study_program_id' => $this->campus['si']->id]);

        $this->getJson('/api/v1/lecturers?q=agus')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/lecturers?q=0044')->assertOk()->assertJsonPath('data.0.name', 'Dewi Anggraeni');
        $this->getJson("/api/v1/lecturers?study_program_id={$this->campus['ti']->id}")->assertOk()->assertJsonPath('meta.total', 1);
    }
}
