<?php

namespace Tests\Feature\Academic;

use App\Domain\Academic\Models\Faculty;
use App\Domain\Academic\Models\Room;
use App\Domain\Academic\Models\StudyProgram;
use App\Domain\Identity\Enums\Role;
use App\Domain\People\Models\Student;
use Tests\TestCase;

class MasterDataTest extends TestCase
{
    public function test_baak_membuat_dan_mengubah_fakultas_prodi_dan_ruang(): void
    {
        $this->signInAs(Role::Baak);

        $fac = $this->postJson('/api/v1/faculties', ['code' => 'FIK', 'name' => 'Fakultas Ilmu Komputer'])
            ->assertStatus(201)->assertJsonPath('data.is_active', true)->json('data.id');
        $prog = $this->postJson('/api/v1/study-programs', ['faculty_id' => $fac, 'code' => 'TI', 'name' => 'Teknik Informatika'])
            ->assertStatus(201)->assertJsonPath('data.degree', 'S1')->assertJsonPath('data.faculty.name', 'Fakultas Ilmu Komputer')->json('data.id');
        $room = $this->postJson('/api/v1/rooms', ['code' => 'LAB-JK', 'name' => 'Lab Jaringan', 'capacity' => 30, 'kind' => 'lab'])
            ->assertStatus(201)->assertJsonPath('data.capacity', 30)->json('data.id');

        $this->putJson("/api/v1/faculties/{$fac}", ['name' => 'FIK Baru'])->assertOk()->assertJsonPath('data.name', 'FIK Baru');
        $this->putJson("/api/v1/study-programs/{$prog}", ['name' => 'Informatika'])->assertOk()->assertJsonPath('data.name', 'Informatika');
        $this->putJson("/api/v1/rooms/{$room}", ['capacity' => 35])->assertOk()->assertJsonPath('data.capacity', 35);

        $this->assertDatabaseHas('activity_logs', ['action' => 'master.faculties.created']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'master.study_programs.updated']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'master.rooms.updated']);
    }

    public function test_kode_harus_unik_tetapi_boleh_dipertahankan_saat_ubah(): void
    {
        $this->signInAs(Role::Baak);
        $a = Faculty::factory()->create(['code' => 'FA']);
        Faculty::factory()->create(['code' => 'FB']);

        $this->postJson('/api/v1/faculties', ['code' => 'FA', 'name' => 'Duplikat'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->putJson("/api/v1/faculties/{$a->id}", ['code' => 'FB'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->putJson("/api/v1/faculties/{$a->id}", ['code' => 'FA', 'name' => 'Sama kode'])->assertOk();
    }

    public function test_validasi_masukan_master(): void
    {
        $this->signInAs(Role::Baak);

        $this->postJson('/api/v1/study-programs', ['faculty_id' => 999, 'code' => '', 'name' => ''])
            ->assertStatus(422)->assertJsonValidationErrors(['faculty_id', 'code', 'name']);
        $this->postJson('/api/v1/rooms', ['code' => 'R1', 'name' => 'R', 'capacity' => 0, 'kind' => 'gudang'])
            ->assertStatus(422)->assertJsonValidationErrors(['capacity', 'kind']);
    }

    public function test_membaca_master_diizinkan_untuk_dosen_tetapi_tidak_untuk_mahasiswa(): void
    {
        $this->makeCampus();

        $this->signInAs(Role::Mahasiswa);
        $this->getJson('/api/v1/study-programs')->assertStatus(403);

        $this->signInAs(Role::Dosen);
        $this->getJson('/api/v1/study-programs')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/faculties')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_menonaktifkan_fakultas_dengan_prodi_aktif_ditolak(): void
    {
        $this->signInAs(Role::Baak);
        $campus = $this->makeCampus();

        $this->putJson("/api/v1/faculties/{$campus['faculty']->id}", ['is_active' => false])
            ->assertStatus(409)->assertJsonPath('message', 'Fakultas masih memiliki program studi aktif.');
        $this->assertTrue($campus['faculty']->refresh()->is_active);
    }

    public function test_menonaktifkan_prodi_dengan_mahasiswa_aktif_ditolak_dan_tanpa_mahasiswa_boleh(): void
    {
        $this->signInAs(Role::Baak);
        $campus = $this->makeCampus();
        Student::factory()->create(['study_program_id' => $campus['ti']->id]);

        $this->putJson("/api/v1/study-programs/{$campus['ti']->id}", ['is_active' => false])->assertStatus(409);
        $this->putJson("/api/v1/study-programs/{$campus['si']->id}", ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertSame(1, StudyProgram::query()->where('is_active', false)->count());
    }

    public function test_ruang_nonaktif_tetap_tersimpan_tidak_dihapus(): void
    {
        $this->signInAs(Role::Baak);
        $room = Room::factory()->create();

        $this->putJson("/api/v1/rooms/{$room->id}", ['is_active' => false])->assertOk();

        $this->assertDatabaseHas('rooms', ['id' => $room->id, 'is_active' => false, 'deleted_at' => null]);
        $this->deleteJson("/api/v1/rooms/{$room->id}")->assertStatus(405);
    }
}
