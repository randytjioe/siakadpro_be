<?php

namespace Tests\Feature\People;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\ActivityLog;
use App\Domain\Identity\Models\User;
use App\Domain\People\Enums\StudentStatus;
use App\Domain\People\Models\AdvisorAssignment;
use App\Domain\People\Models\Lecturer;
use App\Domain\People\Models\Student;
use Database\Factories\UserFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StudentTest extends TestCase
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
        return array_replace([
            'nim' => '2311102045', 'name' => 'Andi Pratama', 'study_program_id' => $this->campus['ti']->id, 'cohort' => 2023,
            'nik' => '9900123456789012', 'mother_name' => 'Ibu Andi', 'birth_date' => '2004-05-17', 'phone' => '081234567890',
        ], $over);
    }

    public function test_membuat_mahasiswa_beserta_akun_yang_wajib_ganti_kata_sandi(): void
    {
        $res = $this->postJson('/api/v1/students', $this->payload())->assertStatus(201)
            ->assertJsonPath('data.nim', '2311102045')
            ->assertJsonPath('data.status.value', 'aktif')
            ->assertJsonPath('data.study_program.code', 'TI')
            ->assertJsonPath('data.nik', '9900123456789012'); // BAAK melihat NIK

        $student = Student::query()->findOrFail($res->json('data.id'));
        $user = User::query()->findOrFail($student->user_id);
        $this->assertSame('2311102045', $user->username);
        $this->assertTrue($user->must_change_password);
        $this->assertSame([Role::Mahasiswa], $user->roles());
        // tidak ada cara masuk dengan NIM sebagai kata sandi
        $this->postJson('/api/v1/auth/login', ['username' => '2311102045', 'password' => '2311102045'])->assertStatus(401);
    }

    public function test_nik_dan_nama_ibu_terenkripsi_di_database_dan_tidak_masuk_audit(): void
    {
        $this->postJson('/api/v1/students', $this->payload())->assertStatus(201);

        $raw = DB::table('students')->first();
        $this->assertNotSame('9900123456789012', $raw->nik);
        $this->assertNotSame('Ibu Andi', $raw->mother_name);
        $this->assertStringNotContainsString('9900123456789012', $raw->nik);

        $log = ActivityLog::query()->where('action', 'students.created')->firstOrFail();
        $this->assertSame('[disembunyikan]', $log->properties['after']['nik']);
        $this->assertSame('[disembunyikan]', $log->properties['after']['mother_name']);
        $this->assertStringNotContainsString('9900123456789012', json_encode($log->properties));
    }

    public function test_validasi_data_mahasiswa(): void
    {
        $cases = [
            'nik 15 digit' => [['nik' => '990012345678901'], 'nik'],
            'nik huruf' => [['nik' => '99001234567890AB'], 'nik'],
            'nim terlalu pendek' => [['nim' => '123'], 'nim'],
            'tanggal lahir di masa depan' => [['birth_date' => '2099-01-01'], 'birth_date'],
            'format tanggal salah' => [['birth_date' => '17/05/2004'], 'birth_date'],
            'hp tidak berformat' => [['phone' => '12345'], 'phone'],
            'prodi tidak ada' => [['study_program_id' => 999], 'study_program_id'],
            'angkatan tidak masuk akal' => [['cohort' => 1800], 'cohort'],
            'dosen wali tidak ada' => [['advisor_lecturer_id' => 999], 'advisor_lecturer_id'],
        ];
        foreach ($cases as $label => [$over, $field]) {
            $this->postJson('/api/v1/students', $this->payload($over))->assertStatus(422)->assertJsonValidationErrors($field);
        }
        $this->assertDatabaseCount('students', 0);
    }

    public function test_nim_harus_unik_dan_tidak_boleh_bentrok_dengan_username_lain(): void
    {
        $this->postJson('/api/v1/students', $this->payload())->assertStatus(201);
        $this->postJson('/api/v1/students', $this->payload(['nik' => null]))->assertStatus(422)->assertJsonValidationErrors('nim');

        User::factory()->withRoles(Role::Baak)->create(['username' => '2311109999']);
        $this->postJson('/api/v1/students', $this->payload(['nim' => '2311109999']))->assertStatus(422)->assertJsonValidationErrors('nim');
    }

    public function test_gagal_menyimpan_tidak_meninggalkan_akun_setengah_jadi(): void
    {
        $lecturer = Lecturer::factory()->create(['study_program_id' => $this->campus['ti']->id, 'is_active' => false]);

        $this->postJson('/api/v1/students', $this->payload(['advisor_lecturer_id' => $lecturer->id]))->assertStatus(422);

        $this->assertDatabaseMissing('users', ['username' => '2311102045']);
        $this->assertDatabaseCount('students', 0);
    }

    public function test_dosen_wali_saat_membuat_menjadi_penugasan_aktif(): void
    {
        $lecturer = Lecturer::factory()->create(['study_program_id' => $this->campus['ti']->id]);

        $res = $this->postJson('/api/v1/students', $this->payload(['advisor_lecturer_id' => $lecturer->id]))->assertStatus(201)
            ->assertJsonPath('data.advisor.lecturer_id', $lecturer->id)->assertJsonPath('data.advisor.name', $lecturer->name);

        $this->assertDatabaseHas('advisor_assignments', ['student_id' => $res->json('data.id'), 'lecturer_id' => $lecturer->id, 'ends_on' => null, 'starts_on' => '2026-10-30 00:00:00']);
    }

    public function test_ubah_sebagian_nim_tidak_dapat_diubah_dan_perubahan_tercatat(): void
    {
        $student = Student::factory()->create(['study_program_id' => $this->campus['ti']->id, 'nim' => '2311100001', 'name' => 'Lama']);

        $this->putJson("/api/v1/students/{$student->id}", ['nim' => '2311100002'])->assertStatus(422)->assertJsonValidationErrors('nim');
        $this->putJson("/api/v1/students/{$student->id}", ['name' => 'Baru', 'nik' => '9900111122223333'])->assertOk()
            ->assertJsonPath('data.name', 'Baru')->assertJsonPath('data.nim', '2311100001');

        $this->assertSame('Baru', $student->user()->first()->name);
        $log = ActivityLog::query()->where('action', 'students.updated')->firstOrFail();
        $this->assertSame(['name', 'nik'], $log->properties['changed']);
        $this->assertSame('Lama', $log->properties['before']['name']);
        $this->assertSame('[disembunyikan]', $log->properties['after']['nik']);
    }

    public function test_ubah_tanpa_perubahan_tidak_mencatat_audit(): void
    {
        $student = Student::factory()->create(['study_program_id' => $this->campus['ti']->id, 'name' => 'Sama']);

        $this->putJson("/api/v1/students/{$student->id}", ['name' => 'Sama'])->assertOk();

        $this->assertDatabaseMissing('activity_logs', ['action' => 'students.updated']);
    }

    public function test_nonaktifkan_mencabut_akses_dan_aktifkan_memulihkan(): void
    {
        $student = Student::factory()->create(['study_program_id' => $this->campus['ti']->id]);
        $user = $student->user()->first();
        $user->createToken('hp');

        $this->postJson("/api/v1/students/{$student->id}/deactivate")->assertOk()->assertJsonPath('data.status.value', 'nonaktif');
        $this->assertFalse($user->refresh()->is_active);
        $this->assertSame(0, $user->tokens()->count());
        $this->postJson('/api/v1/auth/login', ['username' => $user->username, 'password' => UserFactory::TEST_PASSWORD])->assertStatus(401);

        $this->postJson("/api/v1/students/{$student->id}/activate")->assertOk()->assertJsonPath('data.status.value', 'aktif');
        $this->assertTrue($user->refresh()->is_active);
        $this->assertSame(StudentStatus::Aktif, $student->refresh()->status);
        $this->assertDatabaseHas('students', ['id' => $student->id]); // tidak pernah dihapus
    }

    public function test_ganti_dosen_wali_menyimpan_riwayat(): void
    {
        $student = Student::factory()->create(['study_program_id' => $this->campus['ti']->id]);
        $a = Lecturer::factory()->create(['study_program_id' => $this->campus['ti']->id]);
        $b = Lecturer::factory()->create(['study_program_id' => $this->campus['ti']->id]);

        $this->putJson("/api/v1/students/{$student->id}/advisor", ['lecturer_id' => $a->id])->assertOk();
        Carbon::setTestNow('2026-11-02 03:00:00');
        $this->putJson("/api/v1/students/{$student->id}/advisor", ['lecturer_id' => $b->id])->assertOk()->assertJsonPath('data.advisor.lecturer_id', $b->id);
        $this->putJson("/api/v1/students/{$student->id}/advisor", ['lecturer_id' => $b->id])->assertOk(); // tanpa perubahan

        $rows = AdvisorAssignment::query()->where('student_id', $student->id)->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame('2026-11-02', $rows[0]->ends_on->toDateString());
        $this->assertNull($rows[1]->ends_on);
        $this->assertSame(2, ActivityLog::query()->where('action', 'students.advisor_changed')->count());
    }

    public function test_dosen_wali_nonaktif_ditolak(): void
    {
        $student = Student::factory()->create(['study_program_id' => $this->campus['ti']->id]);
        $inactive = Lecturer::factory()->create(['study_program_id' => $this->campus['ti']->id, 'is_active' => false]);

        $this->putJson("/api/v1/students/{$student->id}/advisor", ['lecturer_id' => $inactive->id])
            ->assertStatus(422)->assertJsonValidationErrors('advisor_lecturer_id');
        $this->assertDatabaseCount('advisor_assignments', 0);
    }

    public function test_daftar_mendukung_filter_pencarian_dan_paginasi(): void
    {
        foreach (range(1, 30) as $i) {
            Student::factory()->create(['study_program_id' => $this->campus['ti']->id, 'cohort' => 2023, 'nim' => '231110'.str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'name' => "Mahasiswa TI {$i}"]);
        }
        Student::factory()->create(['study_program_id' => $this->campus['si']->id, 'cohort' => 2024, 'nim' => '241110'.'0001', 'name' => 'Budi Santoso']);

        $this->getJson('/api/v1/students')->assertOk()
            ->assertJsonCount(25, 'data')->assertJsonPath('meta.total', 31)->assertJsonPath('meta.page', 1)->assertJsonPath('meta.per_page', 25);
        $this->getJson('/api/v1/students?per_page=10&page=4')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/students?per_page=500')->assertOk()->assertJsonPath('meta.per_page', 100);
        $this->getJson("/api/v1/students?study_program_id={$this->campus['si']->id}")->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/students?cohort=2024')->assertOk()->assertJsonPath('data.0.name', 'Budi Santoso');
        $this->getJson('/api/v1/students?q=santoso')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/students?q=2311100005')->assertOk()->assertJsonPath('data.0.nim', '2311100005');
        $this->getJson('/api/v1/students?status=lulus')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_pencarian_menganggap_persen_dan_garis_bawah_sebagai_huruf_biasa(): void
    {
        Student::factory()->create(['study_program_id' => $this->campus['ti']->id, 'name' => 'Andi']);

        $this->getJson('/api/v1/students?q=%25')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/students?q=_ndi')->assertOk()->assertJsonPath('meta.total', 0);
    }
}
