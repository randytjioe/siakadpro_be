<?php

namespace Tests\Feature\Finance;

use App\Domain\Academic\Enums\PeriodStatus;
use App\Domain\Finance\Enums\GenerationRunStatus;
use App\Domain\Finance\Models\FeeRate;
use App\Domain\Finance\Models\FeeType;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Finance\Models\InvoiceGenerationRun;
use App\Domain\Finance\Services\InvoiceGenerator;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\ActivityLog;
use App\Domain\Identity\Models\Notification;
use App\Domain\People\Enums\StudentStatus;
use App\Jobs\GenerateInvoicesJob;
use App\Support\Conflict;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BuildsFinanceWorld;
use Tests\TestCase;

/** Generate tagihan massal (rules/07 §2): idempoten, hanya mahasiswa aktif, tanpa tarif dilaporkan, lewat queue. */
class InvoiceGenerationTest extends TestCase
{
    use BuildsFinanceWorld;

    private array $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = $this->financeWorld();
        $this->signInAs(Role::Keuangan);
    }

    private function params(array $extra = []): array
    {
        return array_merge(['academic_period_id' => $this->w['period']->id, 'fee_type_id' => $this->w['ukt']->id, 'due_date' => '2026-11-02'], $extra);
    }

    private function generate(array $extra = []): array
    {
        $run = $this->postJson('/api/v1/invoices/generate', $this->params($extra))->assertStatus(202)->json('data');

        return $this->getJson("/api/v1/invoice-generation-runs/{$run['id']}")->assertOk()->json('data');
    }

    public function test_generate_membuat_tagihan_per_mahasiswa_aktif_dengan_tarif_prodinya(): void
    {
        $ti = $this->makeStudent($this->w['ti']);
        $si = $this->makeStudent($this->w['si']);

        $run = $this->generate();

        $this->assertSame('selesai', $run['status']['value']);
        $this->assertSame(2, $run['created_count']);
        $this->assertSame(3_800_000, Invoice::query()->where('student_id', $ti->id)->value('amount'));
        $this->assertSame(3_400_000, Invoice::query()->where('student_id', $si->id)->value('amount'));
        $invoice = Invoice::query()->where('student_id', $ti->id)->firstOrFail();
        $this->assertSame('belum_bayar', $invoice->status->value);
        $this->assertSame(0, $invoice->paid_amount);
        $this->assertSame('UKT Ganjil 2026/2027', $invoice->description);
        $this->assertSame('2026-11-02', $invoice->due_date->toDateString());
    }

    public function test_generate_dua_kali_tidak_menggandakan_tagihan(): void
    {
        $this->makeStudent($this->w['ti']);
        $this->makeStudent($this->w['ti']);

        $first = $this->generate();
        $second = $this->generate();

        $this->assertSame(2, $first['created_count']);
        $this->assertSame(0, $second['created_count']);
        $this->assertSame(0, $second['eligible_count']);
        $this->assertSame(2, $second['skipped_existing_count']);
        $this->assertSame(2, Invoice::query()->count());
    }

    public function test_dua_pekerjaan_yang_berjalan_bergantian_tetap_tidak_menggandakan(): void
    {
        Queue::fake();
        $this->makeStudent($this->w['ti']);
        $this->makeStudent($this->w['ti']);
        $actor = $this->signInAs(Role::Keuangan);
        $generator = app(InvoiceGenerator::class);

        // Dua pekerjaan dibuat sebelum salah satu diproses (kondisi balapan di queue paralel).
        $a = $generator->createRun($this->params(), $actor);
        $b = $generator->createRun($this->params(), $actor);
        $generator->process($a->id);
        $generator->process($b->id);

        $this->assertSame(2, Invoice::query()->count());
        $this->assertSame(2, $a->refresh()->created_count);
        $this->assertSame(0, $b->refresh()->created_count);
    }

    public function test_hanya_mahasiswa_aktif_digenerate(): void
    {
        $active = $this->makeStudent($this->w['ti']);
        foreach ([StudentStatus::Cuti, StudentStatus::Lulus, StudentStatus::Nonaktif] as $status) {
            $this->makeStudent($this->w['ti'], ['status' => $status]);
        }

        $run = $this->generate();

        $this->assertSame(1, $run['created_count']);
        $this->assertSame([$active->id], Invoice::query()->pluck('student_id')->all());
    }

    public function test_mahasiswa_tanpa_tarif_dilaporkan_bukan_dilewati_diam_diam(): void
    {
        $withRate = $this->makeStudent($this->w['ti']);
        FeeRate::query()->where('study_program_id', $this->w['si']->id)->delete();
        $noRate = $this->makeStudent($this->w['si'], ['nim' => '2311101999', 'name' => 'Tanpa Tarif']);

        $run = $this->generate();

        $this->assertSame(1, $run['created_count']);
        $this->assertSame(1, $run['no_rate_count']);
        $this->assertSame([['nim' => '2311101999', 'name' => 'Tanpa Tarif']], $run['no_rate']);
        $this->assertDatabaseMissing('invoices', ['student_id' => $noRate->id]);
        $this->assertDatabaseHas('invoices', ['student_id' => $withRate->id]);
    }

    public function test_pratinjau_menjadi_dasar_banner_belum_punya_tagihan(): void
    {
        $this->makeStudent($this->w['ti']);
        $this->makeStudent($this->w['ti']);
        $this->makeStudent($this->w['ti'], ['status' => StudentStatus::Cuti]);
        FeeRate::query()->where('study_program_id', $this->w['si']->id)->delete();
        $this->makeStudent($this->w['si']);

        $query = http_build_query(['academic_period_id' => $this->w['period']->id, 'fee_type_id' => $this->w['ukt']->id]);
        $this->getJson("/api/v1/invoices/generate/preview?{$query}")->assertOk()
            ->assertJsonPath('data.active_in_scope', 3)->assertJsonPath('data.to_generate', 3)
            ->assertJsonPath('data.without_rate', 1)->assertJsonPath('data.will_create', 2)->assertJsonPath('data.already_invoiced', 0);

        $this->generate();
        $this->getJson("/api/v1/invoices/generate/preview?{$query}")->assertOk()
            ->assertJsonPath('data.to_generate', 1)->assertJsonPath('data.already_invoiced', 2)->assertJsonPath('data.without_rate', 1);
        $this->assertSame(2, Invoice::query()->count(), 'pratinjau tidak menulis tagihan');
    }

    public function test_filter_prodi_dan_angkatan(): void
    {
        $this->makeStudent($this->w['ti'], ['cohort' => 2024]);
        $this->makeStudent($this->w['ti'], ['cohort' => 2025]);
        $this->makeStudent($this->w['si'], ['cohort' => 2025]);

        $this->assertSame(2, $this->generate(['cohort' => 2025])['created_count']);
        $this->assertSame(1, $this->generate(['study_program_id' => $this->w['ti']->id])['created_count']);
        $this->assertSame(3, Invoice::query()->count());
    }

    public function test_pemilihan_tarif_paling_spesifik_menang(): void
    {
        $ti = $this->w['ti'];
        $general = $this->makeStudent($ti, ['cohort' => 2023]);
        $byCohort = $this->makeStudent($ti, ['cohort' => 2025]);
        $byGroup = $this->makeStudent($ti, ['cohort' => 2023]);
        $both = $this->makeStudent($ti, ['cohort' => 2025]);
        foreach ([$byGroup, $both] as $s) {
            $s->forceFill(['ukt_group' => 'G2'])->save();
        }
        $type = $this->w['ukt']->id;
        FeeRate::create(['fee_type_id' => $type, 'study_program_id' => $ti->id, 'cohort' => 2025, 'ukt_group' => '', 'amount' => 4_200_000]);
        FeeRate::create(['fee_type_id' => $type, 'study_program_id' => $ti->id, 'cohort' => 0, 'ukt_group' => 'G2', 'amount' => 2_900_000]);
        FeeRate::create(['fee_type_id' => $type, 'study_program_id' => $ti->id, 'cohort' => 2025, 'ukt_group' => 'G2', 'amount' => 2_500_000]);

        $this->generate();

        $amount = fn ($s) => Invoice::query()->where('student_id', $s->id)->value('amount');
        $this->assertSame(3_800_000, $amount($general), 'umum prodi');
        $this->assertSame(4_200_000, $amount($byCohort), 'angkatan');
        $this->assertSame(2_900_000, $amount($byGroup), 'golongan');
        $this->assertSame(2_500_000, $amount($both), 'angkatan + golongan');
    }

    public function test_tagihan_lama_tidak_berubah_ketika_tarif_berubah_lalu_digenerate_lagi(): void
    {
        $first = $this->makeStudent($this->w['ti']);
        $this->generate();
        FeeRate::query()->where('study_program_id', $this->w['ti']->id)->update(['amount' => 5_000_000]);
        $second = $this->makeStudent($this->w['ti']);

        $this->generate();

        $this->assertSame(3_800_000, Invoice::query()->where('student_id', $first->id)->value('amount'));
        $this->assertSame(5_000_000, Invoice::query()->where('student_id', $second->id)->value('amount'));
    }

    public function test_endpoint_mengantrekan_pekerjaan_dan_belum_membuat_tagihan(): void
    {
        Queue::fake();
        $this->makeStudent($this->w['ti']);

        $res = $this->postJson('/api/v1/invoices/generate', $this->params())->assertStatus(202);

        Queue::assertPushed(GenerateInvoicesJob::class, fn (GenerateInvoicesJob $job) => $job->runId === $res->json('data.id'));
        $this->assertSame('antre', $res->json('data.status.value'));
        $this->assertSame(0, Invoice::query()->count(), 'tagihan baru dibuat saat worker memproses');

        // Worker memproses -> selesai.
        (new GenerateInvoicesJob($res->json('data.id')))->handle(app(InvoiceGenerator::class));
        $this->assertSame(1, Invoice::query()->count());
    }

    public function test_pekerjaan_berjalan_lewat_driver_queue_database(): void
    {
        config(['queue.default' => 'database']);
        $this->makeStudent($this->w['ti']);
        $this->makeStudent($this->w['si']);

        $run = $this->postJson('/api/v1/invoices/generate', $this->params())->assertStatus(202)->json('data');
        $this->assertDatabaseCount('jobs', 1);
        $this->assertSame(0, Invoice::query()->count());

        $this->artisan('queue:work', ['--stop-when-empty' => true, '--tries' => 1])->assertSuccessful();

        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame(2, Invoice::query()->count());
        $this->assertSame(GenerationRunStatus::Selesai, InvoiceGenerationRun::query()->findOrFail($run['id'])->status);
    }

    public function test_pekerjaan_hanya_diproses_sekali(): void
    {
        $this->makeStudent($this->w['ti']);
        $run = $this->generate();
        $before = ActivityLog::query()->where('action', 'invoices.generated')->count();

        app(InvoiceGenerator::class)->process($run['id']);

        $this->assertSame($before, ActivityLog::query()->where('action', 'invoices.generated')->count());
        $this->assertSame(1, Invoice::query()->count());
    }

    public function test_pekerjaan_yang_gagal_ditandai_gagal_dengan_pesan(): void
    {
        Queue::fake();
        $this->makeStudent($this->w['ti']);
        $run = $this->postJson('/api/v1/invoices/generate', $this->params())->assertStatus(202)->json('data');
        // Periode ditutup antara permintaan (antre) dan pemrosesan oleh worker.
        $this->w['period']->update(['status' => PeriodStatus::Closed]);

        $this->expectException(Conflict::class);
        try {
            app(InvoiceGenerator::class)->process($run['id']);
        } finally {
            app(InvoiceGenerator::class)->fail($run['id'], new \RuntimeException('Periode sudah ditutup.'));
            $row = InvoiceGenerationRun::query()->findOrFail($run['id']);
            $this->assertSame(GenerationRunStatus::Gagal, $row->status);
            $this->assertSame('Periode sudah ditutup.', $row->error);
            $this->assertSame(0, Invoice::query()->count());
        }
    }

    public function test_periode_ditutup_dan_jenis_biaya_nonaktif_ditolak(): void
    {
        $this->makeStudent($this->w['ti']);
        $this->w['ukt']->update(['is_active' => false]);
        $this->postJson('/api/v1/invoices/generate', $this->params())->assertUnprocessable()->assertJsonValidationErrors('fee_type_id');

        $this->w['ukt']->update(['is_active' => true]);
        $this->w['period']->update(['status' => PeriodStatus::Closed]);
        $this->postJson('/api/v1/invoices/generate', $this->params())->assertStatus(409);
        $this->assertSame(0, Invoice::query()->count());
    }

    public function test_mahasiswa_diberi_notifikasi_tagihan_dan_hanya_yang_dibuat(): void
    {
        $with = $this->makeStudent($this->w['ti']);
        $other = $this->makeStudent($this->w['ti'], ['status' => StudentStatus::Cuti]);

        $this->generate();

        $note = Notification::query()->where('user_id', $with->user_id)->firstOrFail();
        $this->assertSame('invoice.created', $note->type);
        $this->assertStringContainsString('UKT Ganjil 2026/2027', $note->body);
        $this->assertSame(0, Notification::query()->where('user_id', $other->user_id)->count());
        // Generate ulang tidak membuat notifikasi ganda.
        $this->generate();
        $this->assertSame(1, Notification::query()->where('user_id', $with->user_id)->count());
    }

    public function test_generate_tercatat_di_audit_dengan_hitungan_dan_tanpa_data_pribadi(): void
    {
        $this->makeStudent($this->w['ti'], ['nik' => '9900123456789012']);
        $this->generate();

        $requested = ActivityLog::query()->where('action', 'invoices.generation_requested')->firstOrFail();
        $generated = ActivityLog::query()->where('action', 'invoices.generated')->firstOrFail();
        $this->assertSame(1, $generated->properties['after']['created']);
        $this->assertSame(1, $generated->properties['after']['eligible']);
        $this->assertStringNotContainsString('9900123456789012', json_encode([$requested->properties, $generated->properties]));
    }

    public function test_uang_selalu_integer(): void
    {
        $this->makeStudent($this->w['ti']);
        $this->generate();

        $row = (array) \DB::table('invoices')->first();
        $this->assertIsInt($row['amount']);
        $this->assertIsInt($row['paid_amount']);
        $this->assertIsInt(Invoice::query()->firstOrFail()->amount);
    }

    public function test_hanya_keuangan_dan_super_admin_menjalankan_generate(): void
    {
        $this->makeStudent($this->w['ti']);

        foreach ([Role::Mahasiswa, Role::Dosen, Role::Baak, Role::Kaprodi, Role::Pimpinan] as $role) {
            $this->signInAs($role);
            $this->postJson('/api/v1/invoices/generate', $this->params())->assertForbidden();
            $this->getJson('/api/v1/invoices/generate/preview?'.http_build_query(['academic_period_id' => $this->w['period']->id, 'fee_type_id' => $this->w['ukt']->id]))->assertForbidden();
        }
        $this->assertSame(0, Invoice::query()->count());
        $this->assertSame(0, InvoiceGenerationRun::query()->count());

        $this->signInAs(Role::SuperAdmin);
        $this->postJson('/api/v1/invoices/generate', $this->params())->assertStatus(202);
    }

    public function test_status_pekerjaan_hanya_dibaca_staf_keuangan(): void
    {
        $this->makeStudent($this->w['ti']);
        $run = $this->generate();

        $this->signInAs(Role::Mahasiswa);
        $this->getJson("/api/v1/invoice-generation-runs/{$run['id']}")->assertForbidden();
        $this->signInAs(Role::Keuangan);
        $this->getJson('/api/v1/invoice-generation-runs/9999')->assertNotFound();
    }

    public function test_jenis_biaya_lain_tidak_bentrok_dengan_ukt(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $this->generate();
        $other = FeeType::factory()->create();
        FeeRate::create(['fee_type_id' => $other->id, 'study_program_id' => $this->w['ti']->id, 'cohort' => 0, 'ukt_group' => '', 'amount' => 500_000]);

        $this->assertSame(1, $this->generate(['fee_type_id' => $other->id])['created_count']);
        $this->assertSame(2, Invoice::query()->where('student_id', $student->id)->count());
    }
}
