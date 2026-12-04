<?php

namespace Tests\Feature\Finance;

use App\Domain\Academic\Enums\PeriodStatus;
use App\Domain\Finance\Enums\InvoiceStatus;
use App\Domain\Finance\Enums\VaStatus;
use App\Domain\Finance\Models\FeeType;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Finance\Models\VirtualAccount;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\ActivityLog;
use App\Domain\Identity\Models\Notification;
use App\Domain\People\Enums\StudentStatus;
use Tests\Support\BuildsFinanceWorld;
use Tests\TestCase;

/** Tagihan tambahan (satu/kelompok) dan pembatalan (alasan, tanpa hapus) — rules/07 §2. */
class ExtraAndCancelInvoiceTest extends TestCase
{
    use BuildsFinanceWorld;

    private array $w;

    private FeeType $extra;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = $this->financeWorld();
        $this->extra = FeeType::factory()->create(['code' => 'PRAK', 'name' => 'Biaya Praktikum']);
        $this->signInAs(Role::Keuangan);
    }

    private function extraPayload(array $studentIds, array $override = []): array
    {
        return array_merge([
            'student_ids' => $studentIds, 'fee_type_id' => $this->extra->id, 'amount' => 450_000,
            'due_date' => '2026-11-20', 'reason' => 'Biaya praktikum semester berjalan',
        ], $override);
    }

    public function test_tagihan_tambahan_untuk_satu_mahasiswa(): void
    {
        $student = $this->makeStudent($this->w['ti']);

        $res = $this->postJson('/api/v1/invoices', $this->extraPayload([$student->id]))->assertCreated();

        $res->assertJsonCount(1, 'data')->assertJsonPath('data.0.amount', 450_000)->assertJsonPath('data.0.status.value', 'belum_bayar')
            ->assertJsonPath('data.0.description', 'Biaya Praktikum Ganjil 2026/2027')->assertJsonPath('data.0.fee_type.code', 'PRAK');
        $this->assertSame($this->w['period']->id, Invoice::query()->firstOrFail()->academic_period_id);
    }

    public function test_tagihan_tambahan_kelompok_semua_atau_tidak_sama_sekali(): void
    {
        $a = $this->makeStudent($this->w['ti']);
        $b = $this->makeStudent($this->w['si']);
        $c = $this->makeStudent($this->w['ti']);
        $this->postJson('/api/v1/invoices', $this->extraPayload([$a->id, $b->id, $c->id], ['description' => 'Praktikum Lab Jaringan']))->assertCreated()->assertJsonCount(3, 'data');
        $this->assertSame(3, Invoice::query()->where('description', 'Praktikum Lab Jaringan')->count());

        // Salah satu sudah punya tagihan jenis ini pada periode ini -> seluruh kelompok ditolak, tidak ada yang masuk.
        $d = $this->makeStudent($this->w['ti']);
        $this->postJson('/api/v1/invoices', $this->extraPayload([$d->id, $a->id]))->assertStatus(409);
        $this->assertDatabaseMissing('invoices', ['student_id' => $d->id]);
    }

    public function test_tagihan_tambahan_menolak_mahasiswa_tidak_aktif_atau_tidak_dikenal_dan_jumlah_tidak_sah(): void
    {
        $inactive = $this->makeStudent($this->w['ti'], ['status' => StudentStatus::Cuti]);
        $student = $this->makeStudent($this->w['ti']);

        $this->postJson('/api/v1/invoices', $this->extraPayload([$inactive->id]))->assertUnprocessable()->assertJsonValidationErrors('student_ids');
        $this->postJson('/api/v1/invoices', $this->extraPayload([999999]))->assertUnprocessable();
        $this->postJson('/api/v1/invoices', $this->extraPayload([$student->id], ['amount' => 0]))->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->postJson('/api/v1/invoices', $this->extraPayload([$student->id], ['amount' => 100.5]))->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->postJson('/api/v1/invoices', $this->extraPayload([$student->id], ['reason' => 'x']))->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson('/api/v1/invoices', $this->extraPayload([$student->id], ['due_date' => '02-11-2026']))->assertUnprocessable();
        $this->assertSame(0, Invoice::query()->count());
    }

    public function test_tagihan_tambahan_pada_periode_ditutup_ditolak_dan_jenis_nonaktif_ditolak(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $this->extra->update(['is_active' => false]);
        $this->postJson('/api/v1/invoices', $this->extraPayload([$student->id]))->assertUnprocessable()->assertJsonValidationErrors('fee_type_id');

        $this->extra->update(['is_active' => true]);
        $this->w['period']->update(['status' => PeriodStatus::Closed]);
        $this->postJson('/api/v1/invoices', $this->extraPayload([$student->id], ['academic_period_id' => $this->w['period']->id]))->assertStatus(409);
        // Tanpa periode eksplisit dan tanpa periode berjalan: diminta memilih periode.
        $this->postJson('/api/v1/invoices', $this->extraPayload([$student->id]))->assertUnprocessable()->assertJsonValidationErrors('academic_period_id');
    }

    public function test_tagihan_tambahan_tercatat_dan_mahasiswa_diberi_tahu(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $this->postJson('/api/v1/invoices', $this->extraPayload([$student->id]))->assertCreated();

        $log = ActivityLog::query()->where('action', 'invoices.extra_created')->firstOrFail();
        $this->assertSame(1, $log->properties['after']['count']);
        $this->assertSame('Biaya praktikum semester berjalan', $log->properties['after']['reason']);
        $this->assertSame(1, Notification::query()->where('user_id', $student->user_id)->where('type', 'invoice.created')->count());
    }

    public function test_membatalkan_tagihan_butuh_alasan_dan_tidak_menghapus(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt']);

        $this->postJson("/api/v1/invoices/{$invoice->id}/cancel", [])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/invoices/{$invoice->id}/cancel", ['reason' => 'abc'])->assertUnprocessable();

        $res = $this->postJson("/api/v1/invoices/{$invoice->id}/cancel", ['reason' => 'Mahasiswa mengundurkan diri'])->assertOk();
        $res->assertJsonPath('data.status.value', 'dibatalkan')->assertJsonPath('data.cancel_reason', 'Mahasiswa mengundurkan diri');

        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Dibatalkan, $invoice->status);
        $this->assertSame('Mahasiswa mengundurkan diri', $invoice->cancel_reason);
        $this->assertNotNull($invoice->cancelled_by);
        $this->assertNotNull($invoice->cancelled_at);
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id]); // baris tagihan tetap ada
        $log = ActivityLog::query()->where('action', 'invoices.cancelled')->firstOrFail();
        $this->assertSame('belum_bayar', $log->properties['before']['status']);
        $this->assertSame('Mahasiswa mengundurkan diri', $log->properties['reason']);
    }

    public function test_tagihan_yang_sudah_ada_pembayaran_atau_lunas_atau_batal_tidak_dapat_dibatalkan(): void
    {
        $paidPart = $this->makeInvoice($this->makeStudent($this->w['ti']), $this->w['period'], $this->w['ukt'], 3_800_000, ['status' => InvoiceStatus::Cicilan]);
        $paidPart->forceFill(['paid_amount' => 1_000_000])->save();
        $lunas = $this->makeInvoice($this->makeStudent($this->w['ti']), $this->w['period'], $this->w['ukt'], 3_800_000, ['status' => InvoiceStatus::Lunas]);
        $cancelled = $this->makeInvoice($this->makeStudent($this->w['ti']), $this->w['period'], $this->w['ukt'], 3_800_000, ['status' => InvoiceStatus::Dibatalkan]);

        foreach ([$paidPart, $lunas, $cancelled] as $invoice) {
            $this->postJson("/api/v1/invoices/{$invoice->id}/cancel", ['reason' => 'Tidak jadi'])->assertStatus(409);
        }
        $this->assertSame(InvoiceStatus::Cicilan, $paidPart->refresh()->status);
        $this->assertSame(InvoiceStatus::Lunas, $lunas->refresh()->status);
    }

    public function test_pembatalan_ikut_membatalkan_va_aktif_dan_memberi_tahu_mahasiswa(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt']);
        $this->issueVa($student, $invoice);
        $this->assertSame(InvoiceStatus::MenungguPembayaran, $invoice->refresh()->status);

        $this->signInAs(Role::Keuangan);
        $this->postJson("/api/v1/invoices/{$invoice->id}/cancel", ['reason' => 'Salah generate'])->assertOk();

        $va = VirtualAccount::query()->firstOrFail();
        $this->assertSame(VaStatus::Dibatalkan, $va->status);
        $this->assertNull($va->active_invoice_id);
        $this->assertSame(1, Notification::query()->where('user_id', $student->user_id)->where('type', 'invoice.cancelled')->count());
    }

    public function test_tagihan_tidak_punya_rute_hapus(): void
    {
        $invoice = $this->makeInvoice($this->makeStudent($this->w['ti']), $this->w['period'], $this->w['ukt']);

        $this->signInAs(Role::SuperAdmin);
        $this->deleteJson("/api/v1/invoices/{$invoice->id}")->assertStatus(405);
        $this->assertDatabaseHas('invoices', ['id' => $invoice->id]);
    }

    public function test_hanya_keuangan_dan_super_admin_membuat_tambahan_dan_membatalkan(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt']);

        foreach ([Role::Mahasiswa, Role::Dosen, Role::Baak, Role::Kaprodi, Role::Pimpinan] as $role) {
            $this->signInAs($role);
            $this->postJson('/api/v1/invoices', $this->extraPayload([$student->id]))->assertForbidden();
            $this->postJson("/api/v1/invoices/{$invoice->id}/cancel", ['reason' => 'Tidak berhak'])->assertForbidden();
        }
        $this->assertSame(InvoiceStatus::BelumBayar, $invoice->refresh()->status);
        $this->assertSame(1, Invoice::query()->count());
    }
}
