<?php

namespace Tests\Feature\People;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;
use App\Domain\People\Models\AdvisorAssignment;
use App\Domain\People\Models\Lecturer;
use App\Domain\People\Models\Student;
use Tests\TestCase;

/** Lingkup data per peran aktif (rules/05): kaprodi = prodinya, dosen = anak wali, mahasiswa = dirinya. */
class StudentScopeTest extends TestCase
{
    private array $campus;

    private Student $ti1;

    private Student $ti2;

    private Student $si1;

    private Lecturer $advisor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->campus = $this->makeCampus();
        $this->ti1 = Student::factory()->create(['study_program_id' => $this->campus['ti']->id, 'nik' => '9900111111111111', 'mother_name' => 'Ibu A', 'phone' => '081111111111']);
        $this->ti2 = Student::factory()->create(['study_program_id' => $this->campus['ti']->id]);
        $this->si1 = Student::factory()->create(['study_program_id' => $this->campus['si']->id]);
        $this->advisor = Lecturer::factory()->create(['study_program_id' => $this->campus['ti']->id]);
        AdvisorAssignment::create(['student_id' => $this->ti1->id, 'lecturer_id' => $this->advisor->id, 'starts_on' => '2026-08-03']);
    }

    private function kaprodi(array $programs): User
    {
        $user = $this->makeUser(Role::Kaprodi);
        $user->studyPrograms()->sync($programs);

        return $user;
    }

    public function test_kaprodi_hanya_melihat_mahasiswa_prodinya(): void
    {
        $this->signInAs(Role::Kaprodi, $this->kaprodi([$this->campus['ti']->id]));

        $res = $this->getJson('/api/v1/students')->assertOk();
        $this->assertEqualsCanonicalizing([$this->ti1->nim, $this->ti2->nim], array_column($res->json('data'), 'nim'));
        $this->getJson("/api/v1/students/{$this->ti1->id}")->assertOk();
        $this->getJson("/api/v1/students/{$this->si1->id}")->assertStatus(403);
    }

    public function test_kaprodi_tanpa_lingkup_tidak_melihat_siapa_pun_dan_filter_prodi_lain_tidak_membocorkan(): void
    {
        $this->signInAs(Role::Kaprodi, $this->kaprodi([]));
        $this->getJson('/api/v1/students')->assertOk()->assertJsonPath('meta.total', 0);

        $this->signInAs(Role::Kaprodi, $this->kaprodi([$this->campus['ti']->id]));
        // meminta prodi SI lewat filter tetap tidak menghasilkan data prodi lain
        $this->getJson("/api/v1/students?study_program_id={$this->campus['si']->id}")->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_kaprodi_dengan_dua_prodi_melihat_keduanya(): void
    {
        $this->signInAs(Role::Kaprodi, $this->kaprodi([$this->campus['ti']->id, $this->campus['si']->id]));

        $this->getJson('/api/v1/students')->assertOk()->assertJsonPath('meta.total', 3);
    }

    public function test_dosen_hanya_melihat_anak_walinya_dan_penugasan_lama_tidak_berlaku(): void
    {
        $this->signInAs(Role::Dosen, $this->advisor->user()->first());

        $this->getJson('/api/v1/students')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.nim', $this->ti1->nim);
        $this->getJson("/api/v1/students/{$this->ti1->id}")->assertOk();
        $this->getJson("/api/v1/students/{$this->ti2->id}")->assertStatus(403);

        AdvisorAssignment::query()->where('student_id', $this->ti1->id)->update(['ends_on' => '2026-10-01']);
        $this->getJson("/api/v1/students/{$this->ti1->id}")->assertStatus(403);
        $this->getJson('/api/v1/students')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_mahasiswa_hanya_dapat_melihat_dirinya_sendiri(): void
    {
        $this->signInAs(Role::Mahasiswa, $this->ti1->user()->first());

        $this->getJson("/api/v1/students/{$this->ti1->id}")->assertOk()->assertJsonPath('data.nim', $this->ti1->nim);
        $this->getJson("/api/v1/students/{$this->ti2->id}")->assertStatus(403);
        $this->getJson('/api/v1/students')->assertStatus(403);
    }

    public function test_nik_nama_ibu_dan_hp_hanya_untuk_baak_dan_super_admin(): void
    {
        foreach ([Role::Baak, Role::SuperAdmin] as $role) {
            $this->signInAs($role);
            $this->getJson("/api/v1/students/{$this->ti1->id}")->assertOk()
                ->assertJsonPath('data.nik', '9900111111111111')->assertJsonPath('data.mother_name', 'Ibu A')->assertJsonPath('data.phone', '081111111111');
        }

        $views = [
            [Role::Keuangan, $this->makeUser(Role::Keuangan)],
            [Role::Pimpinan, $this->makeUser(Role::Pimpinan)],
            [Role::Kaprodi, $this->kaprodi([$this->campus['ti']->id])],
            [Role::Dosen, $this->advisor->user()->first()],
            [Role::Mahasiswa, $this->ti1->user()->first()],
        ];
        foreach ($views as [$role, $user]) {
            $this->signInAs($role, $user);
            $res = $this->getJson("/api/v1/students/{$this->ti1->id}");
            $res->assertOk(); // semua peran ini berlingkup ke ti1
            $res->assertJsonMissingPath('data.nik')->assertJsonMissingPath('data.mother_name')->assertJsonMissingPath('data.phone')->assertJsonMissingPath('data.birth_date');
        }

        // daftar untuk peran non-BAAK juga tidak memuat kolom sensitif
        $this->signInAs(Role::Keuangan);
        $this->getJson('/api/v1/students')->assertOk()->assertJsonMissingPath('data.0.nik');
        $this->signInAs(Role::Pimpinan);
        $this->getJson('/api/v1/students')->assertOk()->assertJsonMissingPath('data.0.mother_name');
    }

    public function test_kolom_sensitif_mengikuti_peran_aktif_bukan_peran_yang_dimiliki(): void
    {
        $user = $this->makeUser([Role::Baak, Role::Dosen]);

        $this->useToken($user, Role::Baak);
        $this->getJson("/api/v1/students/{$this->ti1->id}")->assertOk()->assertJsonPath('data.nik', '9900111111111111');

        $this->postJson('/api/v1/auth/switch-role', ['role' => 'dosen'])->assertOk();
        $this->getJson("/api/v1/students/{$this->ti1->id}")->assertStatus(403); // dosen ini bukan wali ti1
    }

    public function test_dosen_melihat_daftar_dosen_hanya_dirinya_dan_kaprodi_hanya_prodinya(): void
    {
        $other = Lecturer::factory()->create(['study_program_id' => $this->campus['si']->id]);

        $this->signInAs(Role::Dosen, $this->advisor->user()->first());
        $this->getJson('/api/v1/lecturers')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $this->advisor->id);
        $this->getJson("/api/v1/lecturers/{$other->id}")->assertStatus(403);

        $this->signInAs(Role::Kaprodi, $this->kaprodi([$this->campus['si']->id]));
        $this->getJson('/api/v1/lecturers')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $other->id);
        $this->getJson("/api/v1/lecturers/{$this->advisor->id}")->assertStatus(403);
    }
}
