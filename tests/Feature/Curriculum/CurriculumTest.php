<?php

namespace Tests\Feature\Curriculum;

use App\Domain\Curriculum\Models\Course;
use App\Domain\Curriculum\Models\Cpl;
use App\Domain\Curriculum\Models\Cpmk;
use App\Domain\Curriculum\Models\Curriculum;
use App\Domain\Identity\Enums\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CurriculumTest extends TestCase
{
    private Curriculum $curriculum;

    protected function setUp(): void
    {
        parent::setUp();
        $campus = $this->makeCampus();
        $this->curriculum = Curriculum::factory()->create(['study_program_id' => $campus['ti']->id, 'code' => 'TIF24']);
    }

    private function course(string $code, int $semester, int $credits = 3): Course
    {
        return Course::factory()->create(['curriculum_id' => $this->curriculum->id, 'code' => $code, 'semester' => $semester, 'credits' => $credits]);
    }

    public function test_baak_membuat_kurikulum_dan_mata_kuliah(): void
    {
        $this->signInAs(Role::Baak);
        $campus = $this->makeCampus();

        $id = $this->postJson('/api/v1/curricula', [
            'study_program_id' => $campus['si']->id, 'code' => 'SIF24', 'name' => 'Kurikulum SI 2024', 'effective_from_year' => 2024,
        ])->assertStatus(201)->assertJsonPath('data.is_active', true)->json('data.id');

        $this->postJson("/api/v1/curricula/{$id}/courses", ['code' => 'SIF2401', 'name' => 'Dasar Pemrograman', 'credits' => 4, 'semester' => 1])
            ->assertStatus(201)->assertJsonPath('data.kind.value', 'wajib')->assertJsonPath('data.kind.label', 'Wajib');
        $this->postJson("/api/v1/curricula/{$id}/courses", ['code' => 'SIF2402', 'name' => 'Pilihan A', 'credits' => 2, 'semester' => 5, 'kind' => 'pilihan'])
            ->assertStatus(201)->assertJsonPath('data.kind.color', 'amber');

        $this->getJson("/api/v1/curricula/{$id}")->assertOk()->assertJsonPath('data.total_credits', 6)->assertJsonPath('data.course_count', 2);
    }

    public function test_validasi_mata_kuliah_dan_kode_unik(): void
    {
        $this->signInAs(Role::Baak);
        $this->course('MK001', 1);

        $this->postJson("/api/v1/curricula/{$this->curriculum->id}/courses", ['code' => 'MK001', 'name' => 'Dobel', 'credits' => 3, 'semester' => 1])
            ->assertStatus(422)->assertJsonValidationErrors('code');
        $this->postJson("/api/v1/curricula/{$this->curriculum->id}/courses", ['code' => 'MK002', 'name' => 'X', 'credits' => 0, 'semester' => 20])
            ->assertStatus(422)->assertJsonValidationErrors(['credits', 'semester']);
    }

    public function test_prodi_kurikulum_tidak_dapat_dipindah_setelah_dibuat(): void
    {
        $this->signInAs(Role::Baak);
        $campus = $this->makeCampus();

        $this->putJson("/api/v1/curricula/{$this->curriculum->id}", ['study_program_id' => $campus['si']->id])
            ->assertStatus(422)->assertJsonValidationErrors('study_program_id');
    }

    public function test_daftar_mk_memuat_prasyarat_dan_urut_semester(): void
    {
        $a = $this->course('A', 1);
        $b = $this->course('B', 2);
        $this->signInAs(Role::Baak);
        $this->putJson("/api/v1/courses/{$b->id}/prerequisites", ['prerequisites' => [['prerequisite_id' => $a->id, 'min_grade' => 'C']]])->assertOk();

        $res = $this->getJson("/api/v1/curricula/{$this->curriculum->id}/courses")->assertOk();

        $this->assertSame(['A', 'B'], array_column($res->json('data'), 'code'));
        $this->assertSame('C', $res->json('data.1.prerequisites.0.min_grade'));
        $this->assertSame('A', $res->json('data.1.prerequisites.0.code'));
    }

    // ---------- prasyarat ----------

    public function test_prasyarat_valid_tersimpan_dan_diganti_seluruhnya(): void
    {
        $a = $this->course('A', 1);
        $b = $this->course('B', 1);
        $c = $this->course('C', 2);
        $this->signInAs(Role::Baak);

        $this->putJson("/api/v1/courses/{$c->id}/prerequisites", ['prerequisites' => [
            ['prerequisite_id' => $a->id, 'min_grade' => 'C'], ['prerequisite_id' => $b->id],
        ]])->assertOk()->assertJsonCount(2, 'data.prerequisites');
        $this->putJson("/api/v1/courses/{$c->id}/prerequisites", ['prerequisites' => [['prerequisite_id' => $b->id, 'min_grade' => 'B']]])
            ->assertOk()->assertJsonCount(1, 'data.prerequisites');

        $this->assertDatabaseCount('course_prerequisites', 1);
        $this->assertDatabaseHas('course_prerequisites', ['course_id' => $c->id, 'prerequisite_id' => $b->id, 'min_grade' => 'B']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'courses.prerequisites_changed', 'subject_id' => $c->id]);
    }

    public function test_prasyarat_diri_sendiri_ditolak(): void
    {
        $a = $this->course('A', 2);
        $this->signInAs(Role::Baak);

        $this->putJson("/api/v1/courses/{$a->id}/prerequisites", ['prerequisites' => [['prerequisite_id' => $a->id]]])
            ->assertStatus(422)->assertJsonValidationErrors('prerequisites.0.prerequisite_id');
    }

    public function test_prasyarat_lintas_kurikulum_ditolak(): void
    {
        $a = $this->course('A', 2);
        $other = Course::factory()->create(['code' => 'ZZ', 'semester' => 1]);
        $this->signInAs(Role::Baak);

        $this->putJson("/api/v1/courses/{$a->id}/prerequisites", ['prerequisites' => [['prerequisite_id' => $other->id]]])
            ->assertStatus(422)->assertJsonValidationErrors('prerequisites.0.prerequisite_id');
    }

    public function test_prasyarat_timbal_balik_dua_mk_ditolak(): void
    {
        $a = $this->course('A', 1);
        $b = $this->course('B', 2);
        $this->signInAs(Role::Baak);
        $this->putJson("/api/v1/courses/{$b->id}/prerequisites", ['prerequisites' => [['prerequisite_id' => $a->id]]])->assertOk();

        // A butuh B sementara B butuh A: ditolak (di sini oleh urutan semester; siklus murni diuji di test berikutnya)
        $res = $this->putJson("/api/v1/courses/{$a->id}/prerequisites", ['prerequisites' => [['prerequisite_id' => $b->id, 'allow_concurrent' => true]]]);

        $res->assertStatus(422);
        $this->assertDatabaseMissing('course_prerequisites', ['course_id' => $a->id]);
    }

    public function test_siklus_tiga_mk_di_semester_sama_ditolak_dengan_jalur_siklus(): void
    {
        $a = $this->course('A', 3);
        $b = $this->course('B', 3);
        $c = $this->course('C', 3);
        $this->signInAs(Role::Baak);
        $con = fn (Course $p) => ['prerequisites' => [['prerequisite_id' => $p->id, 'allow_concurrent' => true]]];

        $this->putJson("/api/v1/courses/{$a->id}/prerequisites", $con($b))->assertOk(); // A <- B
        $this->putJson("/api/v1/courses/{$b->id}/prerequisites", $con($c))->assertOk(); // B <- C

        $res = $this->putJson("/api/v1/courses/{$c->id}/prerequisites", $con($a))->assertStatus(422); // C <- A menutup siklus
        $this->assertStringContainsString('siklus', $res->json('errors.prerequisites.0'));
        $this->assertStringContainsString('C → A → B → C', $res->json('errors.prerequisites.0'));
        $this->assertDatabaseMissing('course_prerequisites', ['course_id' => $c->id]);
    }

    public function test_rantai_tanpa_siklus_diterima(): void
    {
        $a = $this->course('A', 1);
        $b = $this->course('B', 2);
        $c = $this->course('C', 3);
        $d = $this->course('D', 4);
        $this->signInAs(Role::Baak);

        foreach ([[$b, $a], [$c, $b], [$d, $c], [$d, $a]] as [$course, $pre]) {
            $current = Course::query()->find($course->id)->prerequisites()->pluck('prerequisite_id')->map(fn ($i) => ['prerequisite_id' => $i])->all();
            $this->putJson("/api/v1/courses/{$course->id}/prerequisites", ['prerequisites' => [...$current, ['prerequisite_id' => $pre->id]]])->assertOk();
        }
        $this->assertDatabaseCount('course_prerequisites', 4);
    }

    public function test_prasyarat_harus_di_semester_sebelumnya_kecuali_boleh_bersamaan(): void
    {
        $same = $this->course('S1', 3);
        $target = $this->course('T', 3);
        $later = $this->course('L', 5);
        $this->signInAs(Role::Baak);

        $this->putJson("/api/v1/courses/{$target->id}/prerequisites", ['prerequisites' => [['prerequisite_id' => $same->id]]])->assertStatus(422);
        $this->putJson("/api/v1/courses/{$target->id}/prerequisites", ['prerequisites' => [['prerequisite_id' => $later->id, 'allow_concurrent' => true]]])->assertStatus(422);
        $this->putJson("/api/v1/courses/{$target->id}/prerequisites", ['prerequisites' => [['prerequisite_id' => $same->id, 'allow_concurrent' => true]]])->assertOk();
    }

    public function test_nilai_minimum_harus_ada_di_skala_nilai(): void
    {
        $a = $this->course('A', 1);
        $b = $this->course('B', 2);
        $this->signInAs(Role::Baak);

        $this->putJson("/api/v1/courses/{$b->id}/prerequisites", ['prerequisites' => [['prerequisite_id' => $a->id, 'min_grade' => 'Z']]])
            ->assertStatus(422)->assertJsonValidationErrors('prerequisites.0.min_grade');
        $this->putJson("/api/v1/courses/{$b->id}/prerequisites", ['prerequisites' => [['prerequisite_id' => $a->id, 'min_grade' => 'B+']]])->assertOk();
    }

    public function test_prasyarat_duplikat_ditolak(): void
    {
        $a = $this->course('A', 1);
        $b = $this->course('B', 2);
        $this->signInAs(Role::Baak);

        $this->putJson("/api/v1/courses/{$b->id}/prerequisites", ['prerequisites' => [['prerequisite_id' => $a->id], ['prerequisite_id' => $a->id]]])
            ->assertStatus(422)->assertJsonValidationErrors('prerequisites');
    }

    public function test_memindah_semester_yang_melanggar_urutan_prasyarat_ditolak(): void
    {
        $a = $this->course('A', 1);
        $b = $this->course('B', 2);
        $this->signInAs(Role::Baak);
        $this->putJson("/api/v1/courses/{$b->id}/prerequisites", ['prerequisites' => [['prerequisite_id' => $a->id]]])->assertOk();

        $this->putJson("/api/v1/courses/{$b->id}", ['semester' => 1])->assertStatus(422)->assertJsonValidationErrors('semester');
        $this->putJson("/api/v1/courses/{$a->id}", ['semester' => 3])->assertStatus(422)->assertJsonValidationErrors('semester');
        $this->putJson("/api/v1/courses/{$b->id}", ['semester' => 4])->assertOk()->assertJsonPath('data.semester', 4);
    }

    public function test_kaprodi_dan_dosen_hanya_membaca_kurikulum(): void
    {
        $a = $this->course('A', 1);
        foreach ([Role::Kaprodi, Role::Dosen, Role::Mahasiswa, Role::Pimpinan] as $role) {
            $this->signInAs($role);
            $this->getJson("/api/v1/curricula/{$this->curriculum->id}/courses")->assertOk();
            $this->putJson("/api/v1/courses/{$a->id}", ['name' => 'Ubah'])->assertStatus(403);
        }
        $this->signInAs(Role::Keuangan);
        $this->getJson('/api/v1/curricula')->assertStatus(403);
    }

    // ---------- CPL / CPMK / matriks ----------

    public function test_cpl_cpmk_dan_pemetaan_berbobot(): void
    {
        $course = $this->course('A', 1);
        $this->signInAs(Role::Baak);

        $cpl1 = $this->postJson("/api/v1/study-programs/{$this->curriculum->study_program_id}/cpls", ['code' => 'CPL01', 'description' => 'Sikap'])
            ->assertStatus(201)->json('data.id');
        $cpl2 = $this->postJson("/api/v1/study-programs/{$this->curriculum->study_program_id}/cpls", ['code' => 'CPL02', 'description' => 'Pengetahuan'])
            ->assertStatus(201)->json('data.id');
        $cpmk = $this->postJson("/api/v1/courses/{$course->id}/cpmks", ['code' => 'CPMK1', 'description' => 'Memahami konsep'])
            ->assertStatus(201)->json('data.id');

        $this->putJson("/api/v1/cpmks/{$cpmk}/cpl-mapping", ['mappings' => [
            ['cpl_id' => $cpl1, 'weight' => 60], ['cpl_id' => $cpl2, 'weight' => 40],
        ]])->assertOk()->assertJsonCount(2, 'data.cpls');

        $this->assertDatabaseHas('cpmk_cpl', ['cpmk_id' => $cpmk, 'cpl_id' => $cpl1, 'weight' => 60]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'cpmks.mapped']);
    }

    public function test_kode_cpl_unik_per_prodi_dan_cpmk_unik_per_mk(): void
    {
        $course = $this->course('A', 1);
        $other = $this->course('B', 1);
        $this->signInAs(Role::Baak);
        $prog = $this->curriculum->study_program_id;

        $this->postJson("/api/v1/study-programs/{$prog}/cpls", ['code' => 'CPL01', 'description' => 'a'])->assertStatus(201);
        $this->postJson("/api/v1/study-programs/{$prog}/cpls", ['code' => 'CPL01', 'description' => 'b'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->postJson("/api/v1/courses/{$course->id}/cpmks", ['code' => 'CPMK1', 'description' => 'a'])->assertStatus(201);
        $this->postJson("/api/v1/courses/{$course->id}/cpmks", ['code' => 'CPMK1', 'description' => 'b'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->postJson("/api/v1/courses/{$other->id}/cpmks", ['code' => 'CPMK1', 'description' => 'boleh di MK lain'])->assertStatus(201);
    }

    public function test_pemetaan_ditolak_bila_cpl_prodi_lain_bobot_melebihi_100_atau_cpl_ganda(): void
    {
        $course = $this->course('A', 1);
        $cpmk = Cpmk::factory()->create(['course_id' => $course->id]);
        $own = Cpl::factory()->create(['study_program_id' => $this->curriculum->study_program_id]);
        $own2 = Cpl::factory()->create(['study_program_id' => $this->curriculum->study_program_id]);
        $foreign = Cpl::factory()->create();
        $this->signInAs(Role::Baak);

        $this->putJson("/api/v1/cpmks/{$cpmk->id}/cpl-mapping", ['mappings' => [['cpl_id' => $foreign->id, 'weight' => 100]]])
            ->assertStatus(422)->assertJsonValidationErrors('mappings.0.cpl_id');
        $this->putJson("/api/v1/cpmks/{$cpmk->id}/cpl-mapping", ['mappings' => [['cpl_id' => $own->id, 'weight' => 70], ['cpl_id' => $own2->id, 'weight' => 40]]])
            ->assertStatus(422)->assertJsonValidationErrors('mappings');
        $this->putJson("/api/v1/cpmks/{$cpmk->id}/cpl-mapping", ['mappings' => [['cpl_id' => $own->id, 'weight' => 50], ['cpl_id' => $own->id, 'weight' => 50]]])
            ->assertStatus(422)->assertJsonValidationErrors('mappings');
        $this->putJson("/api/v1/cpmks/{$cpmk->id}/cpl-mapping", ['mappings' => [['cpl_id' => $own->id, 'weight' => 101]]])
            ->assertStatus(422)->assertJsonValidationErrors('mappings.0.weight');
        $this->assertDatabaseCount('cpmk_cpl', 0);
    }

    public function test_matriks_cpl_x_mk_dihitung_dari_pemetaan(): void
    {
        $prog = $this->curriculum->study_program_id;
        $cpl1 = Cpl::factory()->create(['study_program_id' => $prog, 'code' => 'CPL01']);
        $cpl2 = Cpl::factory()->create(['study_program_id' => $prog, 'code' => 'CPL02']);
        $a = $this->course('A', 1);
        $b = $this->course('B', 2);
        $a1 = Cpmk::factory()->create(['course_id' => $a->id]);
        $a2 = Cpmk::factory()->create(['course_id' => $a->id]);
        $a1->cpls()->attach($cpl1->id, ['weight' => 60]);
        $a1->cpls()->attach($cpl2->id, ['weight' => 40]);
        $a2->cpls()->attach($cpl1->id, ['weight' => 100]);

        $this->signInAs(Role::Kaprodi);
        $res = $this->getJson("/api/v1/curricula/{$this->curriculum->id}/cpl-matrix")->assertOk();

        $this->assertSame(['CPL01', 'CPL02'], array_column($res->json('data.cpls'), 'code'));
        $rowA = $res->json('data.courses.0');
        $this->assertSame('A', $rowA['code']);
        $this->assertSame(['cpmk_count' => 2, 'total_weight' => 160], $rowA['cells']['CPL01']);
        $this->assertSame(['cpmk_count' => 1, 'total_weight' => 40], $rowA['cells']['CPL02']);
        $rowB = $res->json('data.courses.1');
        $this->assertSame('B', $rowB['code']);
        $this->assertNull($rowB['cells']['CPL01']);
        $this->assertNull($rowB['cells']['CPL02']);
        $this->assertNotNull($b);
    }

    public function test_cpl_yang_dipetakan_tidak_dapat_dihapus_dan_yang_bebas_dapat(): void
    {
        $course = $this->course('A', 1);
        $cpmk = Cpmk::factory()->create(['course_id' => $course->id]);
        $used = Cpl::factory()->create(['study_program_id' => $this->curriculum->study_program_id]);
        $free = Cpl::factory()->create(['study_program_id' => $this->curriculum->study_program_id]);
        $cpmk->cpls()->attach($used->id, ['weight' => 100]);
        $this->signInAs(Role::Baak);

        $this->deleteJson("/api/v1/cpls/{$used->id}")->assertStatus(409);
        $this->deleteJson("/api/v1/cpls/{$free->id}")->assertOk();
        $this->assertDatabaseHas('cpls', ['id' => $used->id]);
        $this->assertDatabaseMissing('cpls', ['id' => $free->id]);
    }

    public function test_cpmk_yang_dipakai_komponen_nilai_tidak_dapat_dihapus(): void
    {
        // Tabel komponen nilai baru ada di sesi 4; di sini disimulasikan agar penjaga terbukti bekerja.
        Schema::create('grade_components', function ($t) {
            $t->id();
            $t->unsignedBigInteger('cpmk_id');
        });
        $course = $this->course('A', 1);
        $used = Cpmk::factory()->create(['course_id' => $course->id]);
        $free = Cpmk::factory()->create(['course_id' => $course->id]);
        DB::table('grade_components')->insert(['cpmk_id' => $used->id]);
        $this->signInAs(Role::Baak);

        $this->deleteJson("/api/v1/cpmks/{$used->id}")->assertStatus(409)
            ->assertJsonPath('message', 'CPMK sudah dipakai komponen nilai dan tidak dapat dihapus.');
        $this->deleteJson("/api/v1/cpmks/{$free->id}")->assertOk();
        $this->assertDatabaseHas('cpmks', ['id' => $used->id]);
        Schema::drop('grade_components');
    }
}
