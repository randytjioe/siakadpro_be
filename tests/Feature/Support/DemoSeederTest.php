<?php

namespace Tests\Feature\Support;

use App\Domain\Academic\Enums\PeriodStatus;
use App\Domain\Academic\Models\AcademicPeriod;
use App\Domain\Academic\Models\Room;
use App\Domain\Academic\Models\StudyProgram;
use App\Domain\Curriculum\Models\Course;
use App\Domain\Curriculum\Models\CoursePrerequisite;
use App\Domain\Curriculum\Models\Cpl;
use App\Domain\Curriculum\Models\Cpmk;
use App\Domain\Curriculum\Models\Curriculum;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;
use App\Domain\People\Models\Lecturer;
use App\Domain\People\Models\Student;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use RuntimeException;
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    private const PASSWORD = 'sandi-demo-khusus-test-1';

    private function seedDemo(): void
    {
        config(['demo.password' => self::PASSWORD]);
        $this->seed(DemoSeeder::class);
    }

    public function test_seeder_menghasilkan_kampus_demo_dengan_periode_aktif_dan_ratusan_mahasiswa(): void
    {
        $this->seedDemo();

        $active = AcademicPeriod::query()->where('status', PeriodStatus::Active->value)->get();
        $this->assertCount(1, $active);
        $this->assertSame('20261', $active[0]->code);
        $this->assertSame('Ganjil 2026/2027', $active[0]->name);
        $this->assertSame(16, $active[0]->dates()->count(), '8 jenis tanggal x 2 prodi pada periode aktif');

        $this->assertSame(373, Student::query()->count());
        $this->assertSame(17, Lecturer::query()->count());
        $this->assertSame(2, StudyProgram::query()->count());
        $this->assertSame(12, Room::query()->count());
        $this->assertSame(373 + 17 + 3, User::query()->count(), 'mahasiswa + dosen (termasuk kaprodi) + 3 staf (BAAK, keuangan, pimpinan/admin)');
    }

    public function test_kurikulum_ti_lengkap_144_sks_delapan_semester_dengan_prasyarat_dan_cpl_cpmk(): void
    {
        $this->seedDemo();
        $ti = Curriculum::query()->where('code', 'TIF24')->firstOrFail();

        $this->assertSame(144, (int) $ti->courses()->sum('credits'));
        $this->assertSame(48, $ti->courses()->count());
        $perSemester = $ti->courses()->selectRaw('semester, SUM(credits) as sks')->groupBy('semester')->pluck('sks', 'semester')->all();
        $this->assertSame(range(1, 8), array_keys($perSemester));
        $this->assertSame(array_fill(1, 8, 18), array_map('intval', $perSemester));

        $this->assertGreaterThan(20, CoursePrerequisite::query()->whereHas('course', fn ($q) => $q->where('curriculum_id', $ti->id))->count());
        $this->assertSame(8, Cpl::query()->where('study_program_id', $ti->study_program_id)->count());
        $this->assertSame(96, Cpmk::query()->whereHas('course', fn ($q) => $q->where('curriculum_id', $ti->id))->count());
        $this->assertSame(1, Course::query()->where('name', 'Skripsi')->where('curriculum_id', $ti->id)->count());
    }

    public function test_data_seed_lolos_aturan_yang_sama_dengan_api(): void
    {
        $this->seedDemo();
        $this->signInAs(Role::Baak);

        // semua prasyarat seed menaati urutan semester dan tidak membentuk siklus: menyimpannya ulang lewat API harus lolos
        $ti = Curriculum::query()->where('code', 'TIF24')->firstOrFail();
        foreach (Course::query()->where('curriculum_id', $ti->id)->with('prerequisites')->get() as $course) {
            $body = ['prerequisites' => $course->prerequisites->map(fn ($p) => ['prerequisite_id' => $p->prerequisite_id, 'min_grade' => $p->min_grade, 'allow_concurrent' => $p->allow_concurrent])->all()];
            $this->putJson("/api/v1/courses/{$course->id}/prerequisites", $body)->assertOk();
        }

        // semua NIM seed memenuhi pola NIM; NIK seed 16 digit
        $this->assertSame(0, Student::query()->get()->filter(fn ($s) => preg_match(config('academic.nim_pattern'), $s->nim) !== 1)->count());
        $this->assertSame(0, Student::query()->get()->filter(fn ($s) => $s->nik !== null && preg_match('/^\d{16}$/', $s->nik) !== 1)->count());
    }

    public function test_akun_demo_dapat_login_dengan_kata_sandi_dari_konfigurasi_dan_peran_benar(): void
    {
        $this->seedDemo();

        $expect = [
            'sri' => ['baak'], 'hendra' => ['keuangan'], 'agus' => ['kaprodi', 'dosen'],
            'dewi' => ['kaprodi', 'dosen'], 'rina' => ['dosen'], 'bambang' => ['super_admin', 'pimpinan'], '2311102045' => ['mahasiswa'],
        ];
        foreach ($expect as $username => $roles) {
            $username = (string) $username; // kunci numerik array menjadi int di PHP
            $res = $this->postJson('/api/v1/auth/login', ['username' => $username, 'password' => self::PASSWORD])->assertOk();
            $this->assertEqualsCanonicalizing($roles, array_column($res->json('data.user.roles'), 'value'), $username);
        }
        $this->postJson('/api/v1/auth/login', ['username' => 'sri', 'password' => 'salah-salah-salah'])->assertStatus(401);
    }

    public function test_mahasiswa_demo_andi_pratama_dan_dosen_wali_dr_rina_ada(): void
    {
        $this->seedDemo();

        $andi = Student::query()->where('nim', '2311102045')->firstOrFail();
        $this->assertSame('Andi Pratama', $andi->name);
        $this->assertSame(2023, $andi->cohort);
        $this->assertSame('TI', $andi->studyProgram->code);
        $this->assertSame('Dr. Rina Kartika, M.Kom.', Lecturer::query()->where('user_id', User::query()->where('username', 'rina')->value('id'))->value('name'));
    }

    public function test_kaprodi_demo_terikat_prodi_dan_hanya_melihat_mahasiswa_prodinya(): void
    {
        $this->seedDemo();
        $agus = User::query()->where('username', 'agus')->firstOrFail();

        $this->signInAs(Role::Kaprodi, $agus);
        $this->getJson('/api/v1/students?per_page=1')->assertOk()->assertJsonPath('meta.total', 222);
        $dewi = User::query()->where('username', 'dewi')->firstOrFail();
        $this->signInAs(Role::Kaprodi, $dewi);
        $this->getJson('/api/v1/students?per_page=1')->assertOk()->assertJsonPath('meta.total', 151);
    }

    public function test_sebagian_data_biodata_sengaja_tidak_lengkap_untuk_validator_pddikti_nanti(): void
    {
        $this->seedDemo();

        $incomplete = Student::query()->get()->filter(fn ($s) => $s->nik === null || $s->mother_name === null || $s->phone === null)->count();
        $this->assertGreaterThan(20, $incomplete);
        $this->assertLessThan(120, $incomplete);
    }

    public function test_nik_seed_berawalan_9900_agar_jelas_palsu(): void
    {
        $this->seedDemo();

        foreach (Student::query()->whereNotNull('nik')->limit(50)->get() as $student) {
            $this->assertStringStartsWith('9900', $student->nik);
        }
    }

    public function test_tanpa_kata_sandi_konfigurasi_seeder_membuat_acak_dan_menampilkannya_sekali(): void
    {
        config(['demo.password' => null]);

        $this->artisan('db:seed', ['--class' => DemoSeeder::class])
            ->expectsOutputToContain('Kata sandi demo (dibuat acak, tampil sekali)')->assertSuccessful();
        $this->assertSame(373, Student::query()->count());
    }

    public function test_seeder_demo_menolak_berjalan_di_produksi_kecuali_diizinkan_eksplisit(): void
    {
        $this->app['env'] = 'production';
        config(['demo.allow_in_production' => false]);

        try {
            (new DemoSeeder)->run();
            $this->fail('Seeder demo seharusnya menolak di produksi.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('tidak berjalan di produksi', $e->getMessage());
        }
        $this->assertSame(0, Student::query()->count());

        // DatabaseSeeder biasa tidak memanggil seeder demo di produksi
        (new DatabaseSeeder)->run();
        $this->assertSame(0, Student::query()->count());
    }

    public function test_seeder_demo_dapat_dipaksa_di_produksi_dengan_flag_eksplisit(): void
    {
        $this->app['env'] = 'production';
        config(['demo.allow_in_production' => true, 'demo.password' => self::PASSWORD]);

        (new DemoSeeder)->run();

        $this->assertSame(373, Student::query()->count());
    }
}
