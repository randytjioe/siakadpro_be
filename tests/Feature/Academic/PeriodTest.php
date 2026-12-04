<?php

namespace Tests\Feature\Academic;

use App\Domain\Academic\Enums\PeriodDateType;
use App\Domain\Academic\Enums\PeriodStatus;
use App\Domain\Academic\Models\AcademicPeriod;
use App\Domain\Academic\Models\Faculty;
use App\Domain\Academic\Models\PeriodDate;
use App\Domain\Academic\Models\StudyProgram;
use App\Domain\Academic\Services\PeriodService;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\ActivityLog;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class PeriodTest extends TestCase
{
    /** @var array{faculty: Faculty, ti: StudyProgram, si: StudyProgram} */
    private array $campus;

    protected function setUp(): void
    {
        parent::setUp();
        $this->campus = $this->makeCampus();
    }

    private function dates(array $overrides = []): array
    {
        return array_replace([
            ['type' => 'krs', 'starts_on' => '2026-10-27', 'ends_on' => '2026-11-02'],
            ['type' => 'advising', 'starts_on' => '2026-10-28', 'ends_on' => '2026-11-05'],
            ['type' => 'lectures', 'starts_on' => '2026-11-04', 'ends_on' => '2027-02-07'],
        ], $overrides);
    }

    public function test_membuat_periode_kode_dan_nama_diturunkan_dari_tahun_dan_semester(): void
    {
        $this->signInAs(Role::Baak);

        $this->postJson('/api/v1/periods', ['year' => 2026, 'term' => 1])->assertStatus(201)
            ->assertJsonPath('data.code', '20261')
            ->assertJsonPath('data.name', 'Ganjil 2026/2027')
            ->assertJsonPath('data.status.value', 'draft')
            ->assertJsonPath('data.status.label', 'Draf');
        $this->postJson('/api/v1/periods', ['year' => 2026, 'term' => 2])->assertStatus(201)
            ->assertJsonPath('data.name', 'Genap 2026/2027');
        $this->assertDatabaseHas('activity_logs', ['action' => 'periods.created']);
    }

    public function test_kode_periode_unik_dan_validasi_masukan(): void
    {
        $this->signInAs(Role::Baak);
        AcademicPeriod::factory()->create(['code' => '20261', 'year' => 2026, 'term' => 1]);

        $this->postJson('/api/v1/periods', ['year' => 2026, 'term' => 1])->assertStatus(422)->assertJsonValidationErrors('year');
        $this->postJson('/api/v1/periods', ['year' => 1900, 'term' => 3])->assertStatus(422)->assertJsonValidationErrors(['year', 'term']);
    }

    public function test_hanya_satu_periode_aktif_pada_satu_waktu(): void
    {
        $this->signInAs(Role::Baak);
        $a = AcademicPeriod::factory()->create();
        $b = AcademicPeriod::factory()->create();

        $this->postJson("/api/v1/periods/{$a->id}/activate")->assertOk()->assertJsonPath('data.status.value', 'active');
        $this->postJson("/api/v1/periods/{$b->id}/activate")->assertStatus(409)
            ->assertJsonPath('message', "Periode {$a->code} masih berjalan. Tutup dulu sebelum mengaktifkan periode lain.");

        $this->postJson("/api/v1/periods/{$a->id}/close")->assertOk()->assertJsonPath('data.status.value', 'closed');
        $this->postJson("/api/v1/periods/{$b->id}/activate")->assertOk();
    }

    public function test_aktivasi_dan_penutupan_hanya_dari_status_yang_benar(): void
    {
        $this->signInAs(Role::Baak);
        $draft = AcademicPeriod::factory()->create();
        $closed = AcademicPeriod::factory()->status(PeriodStatus::Closed)->create();

        $this->postJson("/api/v1/periods/{$draft->id}/close")->assertStatus(409);
        $this->postJson("/api/v1/periods/{$closed->id}/activate")->assertStatus(409);
    }

    public function test_perubahan_status_tercatat_dengan_sebelum_dan_sesudah(): void
    {
        $this->signInAs(Role::Baak);
        $p = AcademicPeriod::factory()->create();

        $this->postJson("/api/v1/periods/{$p->id}/activate")->assertOk();

        $log = ActivityLog::query()->where('action', 'periods.activated')->firstOrFail();
        $this->assertSame(['status' => 'draft'], $log->properties['before']);
        $this->assertSame(['status' => 'active'], $log->properties['after']);
        $this->assertSame('baak', $log->active_role);
    }

    public function test_tanggal_per_prodi_disimpan_dan_prodi_lain_tidak_terpengaruh(): void
    {
        $this->signInAs(Role::Baak);
        $p = AcademicPeriod::factory()->create();

        $this->putJson("/api/v1/periods/{$p->id}/dates", ['study_program_id' => $this->campus['ti']->id, 'dates' => $this->dates()])
            ->assertOk()->assertJsonCount(3, 'data.dates');
        $this->putJson("/api/v1/periods/{$p->id}/dates", ['study_program_id' => $this->campus['si']->id, 'dates' => [
            ['type' => 'krs', 'starts_on' => '2026-11-01', 'ends_on' => '2026-11-10'],
        ]])->assertOk()->assertJsonCount(4, 'data.dates');

        $this->assertSame(3, PeriodDate::query()->where('study_program_id', $this->campus['ti']->id)->count());
        $this->assertSame('2026-11-01', PeriodDate::query()->where('study_program_id', $this->campus['si']->id)->value('starts_on')->toDateString());
    }

    public function test_tanggal_mengganti_seluruh_daftar_prodi_itu(): void
    {
        $this->signInAs(Role::Baak);
        $p = AcademicPeriod::factory()->create();
        $ti = $this->campus['ti']->id;

        $this->putJson("/api/v1/periods/{$p->id}/dates", ['study_program_id' => $ti, 'dates' => $this->dates()])->assertOk();
        $this->putJson("/api/v1/periods/{$p->id}/dates", ['study_program_id' => $ti, 'dates' => [$this->dates()[0]]])->assertOk();

        $this->assertSame(1, PeriodDate::query()->where('study_program_id', $ti)->count());
    }

    public function test_tanggal_tidak_valid_ditolak(): void
    {
        $this->signInAs(Role::Baak);
        $p = AcademicPeriod::factory()->create();
        $ti = $this->campus['ti']->id;

        $this->putJson("/api/v1/periods/{$p->id}/dates", ['study_program_id' => $ti, 'dates' => [
            ['type' => 'krs', 'starts_on' => '2026-11-05', 'ends_on' => '2026-11-01'],
        ]])->assertStatus(422)->assertJsonValidationErrors('dates.0.ends_on');

        $this->putJson("/api/v1/periods/{$p->id}/dates", ['study_program_id' => $ti, 'dates' => [
            ['type' => 'krs', 'starts_on' => '2026-11-01', 'ends_on' => '2026-11-05'],
            ['type' => 'krs', 'starts_on' => '2026-11-02', 'ends_on' => '2026-11-06'],
        ]])->assertStatus(422)->assertJsonValidationErrors('dates.1.type');

        $this->putJson("/api/v1/periods/{$p->id}/dates", ['study_program_id' => $ti, 'dates' => [
            ['type' => 'bukan-jenis', 'starts_on' => '2026-11-01', 'ends_on' => '2026-11-05'],
        ]])->assertStatus(422)->assertJsonValidationErrors('dates.0.type');

        $this->assertSame(0, PeriodDate::query()->count());
    }

    public function test_periode_ditutup_hanya_diubah_super_admin_dengan_alasan(): void
    {
        $closed = AcademicPeriod::factory()->status(PeriodStatus::Closed)->create();
        $ti = $this->campus['ti']->id;
        $body = ['study_program_id' => $ti, 'dates' => $this->dates()];

        $this->signInAs(Role::Baak);
        $this->putJson("/api/v1/periods/{$closed->id}/dates", $body)->assertStatus(409);
        $this->putJson("/api/v1/periods/{$closed->id}", ['name' => 'Ubah'])->assertStatus(409);

        $this->signInAs(Role::SuperAdmin);
        $this->putJson("/api/v1/periods/{$closed->id}/dates", $body)->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->putJson("/api/v1/periods/{$closed->id}/dates", $body + ['reason' => 'ok'])->assertStatus(422);
        $this->putJson("/api/v1/periods/{$closed->id}/dates", $body + ['reason' => 'Koreksi kalender resmi'])->assertOk();

        $log = ActivityLog::query()->where('action', 'periods.dates_changed')->firstOrFail();
        $this->assertSame('Koreksi kalender resmi', $log->properties['reason']);
    }

    public function test_fase_dihitung_dari_tanggal_kampus_dan_hanya_untuk_periode_aktif(): void
    {
        $period = AcademicPeriod::factory()->status(PeriodStatus::Active)->create();
        foreach ($this->dates() as $row) {
            PeriodDate::create(['academic_period_id' => $period->id, 'study_program_id' => $this->campus['ti']->id] + $row);
        }
        $service = app(PeriodService::class);
        $ti = $this->campus['ti'];

        // 28 Okt: pengisian KRS + persetujuan wali berjalan, kuliah belum
        $phases = $service->phases($ti, Carbon::parse('2026-10-28'));
        $this->assertSame([PeriodDateType::KrsFilling, PeriodDateType::Advising], $phases);
        $this->assertTrue($service->isOpen($ti, PeriodDateType::KrsFilling, Carbon::parse('2026-10-28')));
        $this->assertFalse($service->isOpen($ti, PeriodDateType::Lectures, Carbon::parse('2026-10-28')));

        // batas tanggal inklusif: 2 Nov masih KRS, 3 Nov bukan
        $this->assertTrue($service->isOpen($ti, PeriodDateType::KrsFilling, Carbon::parse('2026-11-02')));
        $this->assertFalse($service->isOpen($ti, PeriodDateType::KrsFilling, Carbon::parse('2026-11-03')));

        // prodi lain tanpa tanggal -> tanpa fase
        $this->assertSame([], $service->phases($this->campus['si'], Carbon::parse('2026-10-28')));

        // periode ditutup -> tanpa fase
        $period->update(['status' => PeriodStatus::Closed]);
        $this->assertSame([], $service->phases($ti, Carbon::parse('2026-10-28')));
    }

    public function test_fase_default_memakai_hari_ini_zona_kampus(): void
    {
        $period = AcademicPeriod::factory()->status(PeriodStatus::Active)->create();
        PeriodDate::create(['academic_period_id' => $period->id, 'study_program_id' => $this->campus['ti']->id,
            'type' => 'krs', 'starts_on' => '2026-10-31', 'ends_on' => '2026-11-02']);
        $service = app(PeriodService::class);

        // 30 Okt 17.30 UTC = 31 Okt 00.30 WIB: hari kampus sudah berganti
        Carbon::setTestNow('2026-10-30 17:30:00');
        $this->assertTrue($service->isOpen($this->campus['ti'], PeriodDateType::KrsFilling));

        Carbon::setTestNow('2026-10-30 16:30:00'); // 23.30 WIB masih 30 Okt
        $this->assertFalse($service->isOpen($this->campus['ti'], PeriodDateType::KrsFilling));
    }

    public function test_endpoint_periode_berjalan_memuat_fase_per_prodi_untuk_semua_peran(): void
    {
        $period = AcademicPeriod::factory()->status(PeriodStatus::Active)->create(['code' => '20261', 'year' => 2026, 'term' => 1, 'name' => 'Ganjil 2026/2027']);
        foreach ($this->dates() as $row) {
            PeriodDate::create(['academic_period_id' => $period->id, 'study_program_id' => $this->campus['ti']->id] + $row);
        }
        Carbon::setTestNow('2026-10-30 03:00:00'); // 30 Okt: krs & advising

        $this->signInAs(Role::Mahasiswa);
        $res = $this->getJson('/api/v1/periods/current')->assertOk()->assertJsonPath('data.period.code', '20261');

        $ti = collect($res->json('data.programs'))->firstWhere('study_program.code', 'TI');
        $this->assertSame(['krs', 'advising'], array_column($ti['phases'], 'value'));
        $this->assertSame('Pengisian KRS', $ti['phases'][0]['label']);
        $si = collect($res->json('data.programs'))->firstWhere('study_program.code', 'SI');
        $this->assertSame([], $si['phases']);
    }

    public function test_tanpa_periode_aktif_endpoint_berjalan_mengembalikan_null(): void
    {
        $this->signInAs(Role::Dosen);

        $this->getJson('/api/v1/periods/current')->assertOk()->assertJsonPath('data.period', null)->assertJsonPath('data.programs', []);
    }

    public function test_daftar_dan_detail_periode_urut_terbaru_dahulu(): void
    {
        AcademicPeriod::factory()->create(['code' => '20251', 'year' => 2025, 'term' => 1]);
        $new = AcademicPeriod::factory()->create(['code' => '20262', 'year' => 2026, 'term' => 2]);
        $this->signInAs(Role::Mahasiswa);

        $this->getJson('/api/v1/periods')->assertOk()->assertJsonPath('data.0.code', '20262');
        $this->getJson("/api/v1/periods/{$new->id}")->assertOk()->assertJsonPath('data.code', '20262');
        $this->getJson('/api/v1/periods/999999')->assertStatus(404)->assertJsonPath('message', 'Data tidak ditemukan.');
    }
}
