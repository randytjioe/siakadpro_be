<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Enums\DispensationStage;
use App\Domain\Finance\Enums\DispensationStatus;
use App\Domain\Finance\Enums\InvoiceStatus;
use App\Domain\Finance\Models\Dispensation;
use App\Domain\Finance\Models\DispensationDecision;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\ActivityLog;
use App\Domain\Identity\Models\Notification;
use App\Domain\Identity\Models\User;
use App\Domain\People\Models\Student;
use Tests\Support\BuildsFinanceWorld;
use Tests\TestCase;

/** Dispensasi bertingkat kaprodi -> keuangan -> pimpinan (rules/07 §5). */
class DispensationTest extends TestCase
{
    use BuildsFinanceWorld;

    private array $w;

    private Student $student;

    private Invoice $invoice;

    private User $kaprodi;

    private User $finance;

    private User $leader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = $this->financeWorld();
        $this->student = $this->makeStudent($this->w['ti']);
        $this->invoice = $this->makeInvoice($this->student, $this->w['period'], $this->w['ukt']);
        $this->kaprodi = $this->makeKaprodi($this->w['ti']);
        $this->finance = $this->makeUser(Role::Keuangan);
        $this->leader = $this->makeUser(Role::Pimpinan);
    }

    private function submit(?Invoice $invoice = null, array $over = []): int
    {
        $this->signInAsStudent($invoice?->student ?? $this->student);

        return (int) $this->postJson('/api/v1/dispensations', array_merge([
            'invoice_id' => ($invoice ?? $this->invoice)->id, 'reason' => 'Orang tua terdampak PHK, mohon perpanjangan.', 'requested_due_date' => '2026-12-15',
        ], $over))->assertCreated()->json('data.id');
    }

    private function decide(int $id, Role $role, User $user, string $decision, ?string $note = null)
    {
        $this->signInAs($role, $user);

        return $this->postJson("/api/v1/dispensations/{$id}/decide", ['decision' => $decision, 'note' => $note]);
    }

    public function test_mahasiswa_mengajukan_dan_masuk_tahap_kaprodi(): void
    {
        $this->signInAsStudent($this->student);

        $res = $this->postJson('/api/v1/dispensations', ['invoice_id' => $this->invoice->id, 'reason' => 'Menunggu pencairan beasiswa bulan depan.', 'requested_due_date' => '2026-12-15'])->assertCreated();

        $res->assertJsonPath('data.stage.value', 'kaprodi')->assertJsonPath('data.status.value', 'diproses')
            ->assertJsonPath('data.requested_due_date', '2026-12-15')->assertJsonPath('data.student.nim', $this->student->nim)->assertJsonPath('data.decisions', []);
        $this->assertSame(1, ActivityLog::query()->where('action', 'dispensations.submitted')->count());
    }

    public function test_pengajuan_divalidasi_alasan_minimal_sepuluh_karakter_dan_tanggal(): void
    {
        $this->signInAsStudent($this->student);

        $this->postJson('/api/v1/dispensations', ['invoice_id' => $this->invoice->id, 'reason' => 'singkat'])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson('/api/v1/dispensations', ['invoice_id' => $this->invoice->id, 'reason' => 'Alasan yang cukup panjang', 'requested_due_date' => '15/12/2026'])->assertUnprocessable();
        $this->postJson('/api/v1/dispensations', ['reason' => 'Alasan yang cukup panjang'])->assertUnprocessable()->assertJsonValidationErrors('invoice_id');
        $this->assertSame(0, Dispensation::query()->count());
    }

    public function test_pengajuan_ganda_untuk_tagihan_yang_sama_selama_diproses_ditolak(): void
    {
        $this->submit();
        $this->signInAsStudent($this->student);

        $this->postJson('/api/v1/dispensations', ['invoice_id' => $this->invoice->id, 'reason' => 'Pengajuan kedua yang cukup panjang'])->assertStatus(409);
        $this->assertSame(1, Dispensation::query()->count());
    }

    public function test_pengajuan_baru_diperbolehkan_setelah_yang_lama_ditolak(): void
    {
        $id = $this->submit();
        $this->decide($id, Role::Kaprodi, $this->kaprodi, 'tolak', 'Dokumen belum lengkap')->assertOk();

        $this->submit();
        $this->assertSame(2, Dispensation::query()->count());
    }

    public function test_tagihan_orang_lain_diperlakukan_sebagai_tidak_ada(): void
    {
        $other = $this->makeInvoice($this->makeStudent($this->w['ti']), $this->w['period'], $this->w['ukt']);
        $this->signInAsStudent($this->student);

        $this->postJson('/api/v1/dispensations', ['invoice_id' => $other->id, 'reason' => 'Mencoba tagihan orang lain'])->assertNotFound();
        $this->assertSame(0, Dispensation::query()->count());
    }

    public function test_tagihan_lunas_atau_dibatalkan_tidak_perlu_dispensasi(): void
    {
        foreach ([InvoiceStatus::Lunas, InvoiceStatus::Dibatalkan] as $status) {
            $student = $this->makeStudent($this->w['ti']);
            $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt'], 3_800_000, ['status' => $status]);
            $this->signInAsStudent($student);
            $this->postJson('/api/v1/dispensations', ['invoice_id' => $invoice->id, 'reason' => 'Tidak seharusnya diterima'])->assertStatus(409);
        }
        $this->assertSame(0, Dispensation::query()->count());
    }

    public function test_alur_penuh_tiga_tahap_menyetujui_dan_menggeser_jatuh_tempo(): void
    {
        $id = $this->submit();

        $this->decide($id, Role::Kaprodi, $this->kaprodi, 'setuju', 'Mahasiswa aktif')->assertOk()
            ->assertJsonPath('data.stage.value', 'keuangan')->assertJsonPath('data.status.value', 'diproses');
        $this->decide($id, Role::Keuangan, $this->finance, 'setuju')->assertOk()
            ->assertJsonPath('data.stage.value', 'pimpinan')->assertJsonPath('data.status.value', 'diproses');
        $res = $this->decide($id, Role::Pimpinan, $this->leader, 'setuju', 'Disetujui')->assertOk();

        $res->assertJsonPath('data.status.value', 'disetujui')->assertJsonCount(3, 'data.decisions');
        $this->assertSame(['kaprodi', 'keuangan', 'pimpinan'], array_column(array_column($res->json('data.decisions'), 'stage'), 'value'));
        $this->assertSame('2026-12-15', $this->invoice->refresh()->due_date->toDateString(), 'jatuh tempo bergeser ke tanggal yang diminta');
        $this->assertSame(InvoiceStatus::BelumBayar, $this->invoice->status, 'dispensasi tidak melunasi tagihan');
        $this->assertNotNull(Dispensation::query()->firstOrFail()->decided_at);
    }

    public function test_jatuh_tempo_tidak_mundur_bila_tanggal_diminta_lebih_awal(): void
    {
        $id = $this->submit(over: ['requested_due_date' => '2026-11-01']);
        $this->decide($id, Role::Kaprodi, $this->kaprodi, 'setuju')->assertOk();
        $this->decide($id, Role::Keuangan, $this->finance, 'setuju')->assertOk();
        $this->decide($id, Role::Pimpinan, $this->leader, 'setuju')->assertOk();

        $this->assertSame('2026-11-30', $this->invoice->refresh()->due_date->toDateString());
    }

    public function test_urutan_tahap_dipaksa(): void
    {
        $id = $this->submit();

        // Tahap 1 belum diputuskan: keuangan dan pimpinan belum giliran.
        $this->decide($id, Role::Keuangan, $this->finance, 'setuju')->assertStatus(409);
        $this->decide($id, Role::Pimpinan, $this->leader, 'setuju')->assertStatus(409);
        $this->assertSame(0, DispensationDecision::query()->count());

        $this->decide($id, Role::Kaprodi, $this->kaprodi, 'setuju')->assertOk();
        // Tahap 1 tidak bisa diputuskan dua kali dan pimpinan tetap belum giliran.
        $this->decide($id, Role::Kaprodi, $this->kaprodi, 'setuju')->assertStatus(409);
        $this->decide($id, Role::Pimpinan, $this->leader, 'setuju')->assertStatus(409);
        $this->assertSame(1, DispensationDecision::query()->count());
    }

    public function test_satu_penolakan_menghentikan_alur(): void
    {
        $id = $this->submit();
        $this->decide($id, Role::Kaprodi, $this->kaprodi, 'setuju')->assertOk();

        $this->decide($id, Role::Keuangan, $this->finance, 'tolak', 'Riwayat tunggakan berulang')->assertOk()->assertJsonPath('data.status.value', 'ditolak');

        $this->decide($id, Role::Pimpinan, $this->leader, 'setuju')->assertStatus(409);
        $row = Dispensation::query()->firstOrFail();
        $this->assertSame(DispensationStatus::Ditolak, $row->status);
        $this->assertSame(DispensationStage::Keuangan, $row->stage, 'berhenti di tahap yang menolak');
        $this->assertSame('2026-11-30', $this->invoice->refresh()->due_date->toDateString(), 'jatuh tempo tidak bergeser');
    }

    public function test_penolakan_wajib_catatan_minimal_lima_karakter(): void
    {
        $id = $this->submit();

        $this->decide($id, Role::Kaprodi, $this->kaprodi, 'tolak')->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->decide($id, Role::Kaprodi, $this->kaprodi, 'tolak', 'abc')->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->decide($id, Role::Kaprodi, $this->kaprodi, 'mungkin')->assertUnprocessable()->assertJsonValidationErrors('decision');
        $this->assertSame(DispensationStatus::Diproses, Dispensation::query()->firstOrFail()->status);
        $this->decide($id, Role::Kaprodi, $this->kaprodi, 'tolak', 'Alasan tidak memadai')->assertOk();
    }

    public function test_penyetuju_tidak_boleh_sama_dengan_pemohon_pada_akun_multi_peran(): void
    {
        // Satu akun yang mahasiswa sekaligus kaprodi prodi yang sama.
        $user = $this->makeUser([Role::Mahasiswa, Role::Kaprodi]);
        $user->studyPrograms()->attach($this->w['ti']->id);
        $self = Student::factory()->create(['user_id' => $user->id, 'study_program_id' => $this->w['ti']->id]);
        $invoice = $this->makeInvoice($self, $this->w['period'], $this->w['ukt']);

        $this->useToken($user, Role::Mahasiswa);
        $id = (int) $this->postJson('/api/v1/dispensations', ['invoice_id' => $invoice->id, 'reason' => 'Mengajukan sebagai mahasiswa'])->assertCreated()->json('data.id');

        $this->decide($id, Role::Kaprodi, $user, 'setuju')->assertForbidden();
        $this->assertSame(0, DispensationDecision::query()->count());
        // Kaprodi lain boleh.
        $this->decide($id, Role::Kaprodi, $this->kaprodi, 'setuju')->assertOk();
    }

    public function test_kaprodi_prodi_lain_dan_peran_lain_tidak_dapat_memutuskan(): void
    {
        $id = $this->submit();
        $siKaprodi = $this->makeKaprodi($this->w['si']);

        $this->decide($id, Role::Kaprodi, $siKaprodi, 'setuju')->assertForbidden();
        foreach ([[Role::Mahasiswa, $this->student->user], [Role::Dosen, $this->makeUser(Role::Dosen)], [Role::Baak, $this->makeUser(Role::Baak)], [Role::SuperAdmin, $this->makeUser(Role::SuperAdmin)]] as [$role, $user]) {
            $this->decide($id, $role, $user, 'setuju')->assertForbidden();
        }
        $this->assertSame(0, DispensationDecision::query()->count());
        $this->assertSame(DispensationStage::Kaprodi, Dispensation::query()->firstOrFail()->stage);
    }

    public function test_tagihan_yang_dibatalkan_setelah_pengajuan_menghentikan_keputusan(): void
    {
        $id = $this->submit();
        $this->invoice->forceFill(['status' => InvoiceStatus::Dibatalkan])->save();

        $this->decide($id, Role::Kaprodi, $this->kaprodi, 'setuju')->assertStatus(409);
        $this->assertSame(0, DispensationDecision::query()->count());
    }

    public function test_antrean_per_peran_hanya_menampilkan_tahap_miliknya(): void
    {
        $id = $this->submit();
        $second = $this->makeInvoice($this->makeStudent($this->w['ti']), $this->w['period'], $this->w['ukt']);
        $secondId = $this->submit($second);
        $this->decide($secondId, Role::Kaprodi, $this->kaprodi, 'setuju')->assertOk();

        $this->signInAs(Role::Kaprodi, $this->kaprodi);
        $this->getJson('/api/v1/dispensations')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $id);
        $this->signInAs(Role::Keuangan, $this->finance);
        $this->getJson('/api/v1/dispensations')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $secondId);
        $this->getJson('/api/v1/dispensations?scope=all')->assertOk()->assertJsonPath('meta.total', 2);
        $this->signInAs(Role::Pimpinan, $this->leader);
        $this->getJson('/api/v1/dispensations')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_kaprodi_hanya_melihat_pengajuan_prodinya_dan_mahasiswa_hanya_miliknya(): void
    {
        $this->submit();
        $siInvoice = $this->makeInvoice($this->makeStudent($this->w['si']), $this->w['period'], $this->w['ukt']);
        $siId = $this->submit($siInvoice);
        $siKaprodi = $this->makeKaprodi($this->w['si']);

        $this->signInAs(Role::Kaprodi, $siKaprodi);
        $this->getJson('/api/v1/dispensations?scope=all')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $siId);
        $this->signInAs(Role::Kaprodi, $this->kaprodi);
        $this->getJson("/api/v1/dispensations/{$siId}")->assertForbidden();

        $this->signInAsStudent($this->student);
        $this->getJson('/api/v1/dispensations')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson("/api/v1/dispensations/{$siId}")->assertForbidden();
    }

    public function test_peran_tanpa_akses_tidak_membaca_daftar_dispensasi(): void
    {
        foreach ([Role::Dosen, Role::Baak] as $role) {
            $this->signInAs($role);
            $this->getJson('/api/v1/dispensations')->assertForbidden();
        }
    }

    public function test_hanya_mahasiswa_mengajukan(): void
    {
        foreach ([Role::Dosen, Role::Baak, Role::Keuangan, Role::Kaprodi, Role::Pimpinan, Role::SuperAdmin] as $role) {
            $this->signInAs($role);
            $this->postJson('/api/v1/dispensations', ['invoice_id' => $this->invoice->id, 'reason' => 'Staf tidak boleh mengajukan'])->assertForbidden();
        }
        $this->assertSame(0, Dispensation::query()->count());
    }

    public function test_notifikasi_ke_pemohon_dan_penyetuju_tahap_berikutnya_saja(): void
    {
        $siKaprodi = $this->makeKaprodi($this->w['si']);
        $id = $this->submit();

        // Pengajuan baru -> hanya kaprodi prodi mahasiswa.
        $this->assertSame(1, Notification::query()->where('user_id', $this->kaprodi->id)->where('type', 'dispensation.pending')->count());
        $this->assertSame(0, Notification::query()->where('user_id', $siKaprodi->id)->count());
        $this->assertSame(0, Notification::query()->where('user_id', $this->finance->id)->count());

        $this->decide($id, Role::Kaprodi, $this->kaprodi, 'setuju')->assertOk();
        $this->assertSame(1, Notification::query()->where('user_id', $this->finance->id)->where('type', 'dispensation.pending')->count());
        $this->assertSame(0, Notification::query()->where('user_id', $this->leader->id)->count());

        $decided = Notification::query()->where('user_id', $this->student->user_id)->where('type', 'dispensation.decided')->firstOrFail();
        $this->assertStringContainsString('diteruskan ke Tahap 2 · Keuangan', $decided->body);

        $this->decide($id, Role::Keuangan, $this->finance, 'tolak', 'Tidak memenuhi syarat')->assertOk();
        $this->assertStringContainsString('ditolak', Notification::query()->where('user_id', $this->student->user_id)->where('type', 'dispensation.decided')->latest('id')->firstOrFail()->body);
        $this->assertSame(0, Notification::query()->where('user_id', $this->leader->id)->count(), 'ditolak: tidak diteruskan');
    }

    public function test_setiap_keputusan_tercatat_dengan_sebelum_dan_sesudah(): void
    {
        $id = $this->submit();
        $this->decide($id, Role::Kaprodi, $this->kaprodi, 'setuju', 'Layak')->assertOk();

        $log = ActivityLog::query()->where('action', 'dispensations.decided')->firstOrFail();
        $this->assertSame('kaprodi', $log->properties['before']['stage']);
        $this->assertSame('keuangan', $log->properties['after']['stage']);
        $this->assertSame('setuju', $log->properties['after']['decision']);
        $this->assertSame('Layak', $log->properties['note']);
        $this->assertSame($this->kaprodi->id, $log->user_id);
        $this->assertSame('kaprodi', $log->active_role);
    }

    public function test_dispensasi_tidak_pernah_mengubah_pembayaran_atau_status_tagihan(): void
    {
        $id = $this->submit();
        $this->decide($id, Role::Kaprodi, $this->kaprodi, 'setuju')->assertOk();
        $this->decide($id, Role::Keuangan, $this->finance, 'setuju')->assertOk();
        $this->decide($id, Role::Pimpinan, $this->leader, 'setuju')->assertOk();

        $this->invoice->refresh();
        $this->assertSame(0, $this->invoice->paid_amount);
        $this->assertSame(InvoiceStatus::BelumBayar, $this->invoice->status);
        $this->assertDatabaseCount('payments', 0);
    }
}
