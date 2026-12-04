<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Enums\InvoiceStatus;
use App\Domain\Finance\Enums\PaymentStatus;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Finance\Models\Payment;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\ActivityLog;
use App\Domain\Identity\Models\Notification;
use Tests\Support\BuildsFinanceWorld;
use Tests\TestCase;

/** Rekonsiliasi manual oleh keuangan (rules/07 §6): mencocokkan atau menolak, selalu tercatat. */
class ReconciliationTest extends TestCase
{
    use BuildsFinanceWorld;

    private array $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = $this->financeWorld();
    }

    private function pendingPayment(int $amount = 3_800_000, string $va = '999900000000000321', string $ref = 'REC-1'): Payment
    {
        $this->postWebhook($this->webhookPayload($va, $amount, $ref))->assertOk()->assertJsonPath('data.status', 'perlu_rekonsiliasi');

        return Payment::query()->where('provider_ref', $ref)->firstOrFail();
    }

    public function test_keuangan_melihat_antrean_rekonsiliasi(): void
    {
        $this->pendingPayment();
        $student = $this->makeStudent($this->w['ti']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt']);
        $va = $this->issueVa($student, $invoice);
        $this->postWebhook($this->webhookPayload($va, 3_800_000, 'OK-1'))->assertOk();

        $this->signInAs(Role::Keuangan);
        $res = $this->getJson('/api/v1/payments?status=perlu_rekonsiliasi')->assertOk()->assertJsonPath('meta.total', 1);
        $res->assertJsonPath('data.0.status.value', 'perlu_rekonsiliasi')->assertJsonPath('data.0.reconcile_reason.value', 'va_tidak_dikenal')
            ->assertJsonPath('data.0.invoice', null)->assertJsonPath('data.0.amount', 3_800_000);
        $this->getJson('/api/v1/payments')->assertOk()->assertJsonPath('meta.total', 2);
    }

    public function test_nomor_va_pada_daftar_pembayaran_disamarkan(): void
    {
        $this->pendingPayment(va: '999900000000000321');

        $this->signInAs(Role::Keuangan);
        $res = $this->getJson('/api/v1/payments')->assertOk();

        $this->assertSame('••••••••••••••0321', $res->json('data.0.va_number_masked'));
        $this->assertStringNotContainsString('999900000000000321', $res->getContent());
    }

    public function test_mencocokkan_ke_tagihan_dengan_jumlah_pas_melunasi_dan_tercatat(): void
    {
        $payment = $this->pendingPayment();
        $student = $this->makeStudent($this->w['ti']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt']);

        $actor = $this->signInAs(Role::Keuangan);
        $res = $this->postJson("/api/v1/payments/{$payment->id}/reconcile", ['action' => 'cocokkan', 'invoice_id' => $invoice->id, 'note' => 'Transfer manual, bukti dicek'])->assertOk();

        $res->assertJsonPath('data.status.value', 'dicocokkan')->assertJsonPath('data.invoice.id', $invoice->id);
        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Lunas, $invoice->status);
        $this->assertSame(3_800_000, $invoice->paid_amount);
        $payment->refresh();
        $this->assertSame(PaymentStatus::Dicocokkan, $payment->status);
        $this->assertSame($actor->id, $payment->reconciled_by);
        $this->assertNotNull($payment->reconciled_at);
        $log = ActivityLog::query()->where('action', 'payments.reconciled')->firstOrFail();
        $this->assertSame($actor->id, $log->user_id);
        $this->assertSame('perlu_rekonsiliasi', $log->properties['before']['status']);
        $this->assertSame('dicocokkan', $log->properties['after']['status']);
        $this->assertSame('Transfer manual, bukti dicek', $log->properties['note']);
        $this->assertSame(1, Notification::query()->where('user_id', $student->user_id)->where('type', 'payment.paid')->count());
    }

    public function test_pencocokan_menolak_jumlah_tidak_sesuai_tagihan_batal_dan_lunas(): void
    {
        $payment = $this->pendingPayment(1_000_000);
        $student = $this->makeStudent($this->w['ti']);
        $open = $this->makeInvoice($student, $this->w['period'], $this->w['ukt']);
        $cancelled = $this->makeInvoice($this->makeStudent($this->w['ti']), $this->w['period'], $this->w['ukt'], 3_800_000, ['status' => InvoiceStatus::Dibatalkan]);
        $lunas = $this->makeInvoice($this->makeStudent($this->w['ti']), $this->w['period'], $this->w['ukt'], 1_000_000, ['status' => InvoiceStatus::Lunas]);
        $lunas->forceFill(['paid_amount' => 1_000_000])->save();

        $this->signInAs(Role::Keuangan);
        foreach ([$open, $cancelled, $lunas] as $invoice) {
            $this->postJson("/api/v1/payments/{$payment->id}/reconcile", ['action' => 'cocokkan', 'invoice_id' => $invoice->id])->assertUnprocessable()->assertJsonPath('code', 'reconcile_rejected');
        }
        $this->assertSame(PaymentStatus::PerluRekonsiliasi, $payment->refresh()->status);
        $this->assertSame(0, $open->refresh()->paid_amount);
    }

    public function test_pencocokan_wajib_menyebut_tagihan_dan_penolakan_wajib_catatan(): void
    {
        $payment = $this->pendingPayment();
        $this->signInAs(Role::Keuangan);

        $this->postJson("/api/v1/payments/{$payment->id}/reconcile", ['action' => 'cocokkan'])->assertUnprocessable()->assertJsonValidationErrors('invoice_id');
        $this->postJson("/api/v1/payments/{$payment->id}/reconcile", ['action' => 'tolak'])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->postJson("/api/v1/payments/{$payment->id}/reconcile", ['action' => 'tolak', 'note' => 'abc'])->assertUnprocessable();
        $this->postJson("/api/v1/payments/{$payment->id}/reconcile", ['action' => 'selesai'])->assertUnprocessable()->assertJsonValidationErrors('action');
        $this->postJson("/api/v1/payments/{$payment->id}/reconcile", ['action' => 'cocokkan', 'invoice_id' => 99999])->assertUnprocessable();
    }

    public function test_menolak_pembayaran_mengubah_status_tanpa_menyentuh_tagihan(): void
    {
        $payment = $this->pendingPayment();

        $this->signInAs(Role::Keuangan);
        $this->postJson("/api/v1/payments/{$payment->id}/reconcile", ['action' => 'tolak', 'note' => 'Bukan pembayaran milik kampus'])->assertOk()->assertJsonPath('data.status.value', 'ditolak');

        $this->assertSame(PaymentStatus::Ditolak, $payment->refresh()->status);
        $this->assertSame('Bukan pembayaran milik kampus', $payment->note);
        $this->assertSame(1, ActivityLog::query()->where('action', 'payments.reconcile_rejected')->count());
        $this->assertDatabaseHas('payments', ['id' => $payment->id]); // pembayaran tidak pernah dihapus
    }

    public function test_pembayaran_yang_sudah_diputuskan_tidak_dapat_diputuskan_lagi(): void
    {
        $payment = $this->pendingPayment();
        $invoice = $this->makeInvoice($this->makeStudent($this->w['ti']), $this->w['period'], $this->w['ukt']);
        $this->signInAs(Role::Keuangan);
        $this->postJson("/api/v1/payments/{$payment->id}/reconcile", ['action' => 'cocokkan', 'invoice_id' => $invoice->id])->assertOk();

        $this->postJson("/api/v1/payments/{$payment->id}/reconcile", ['action' => 'tolak', 'note' => 'Terlambat menolak'])->assertStatus(409);
        $other = $this->makeInvoice($this->makeStudent($this->w['ti']), $this->w['period'], $this->w['ukt']);
        $this->postJson("/api/v1/payments/{$payment->id}/reconcile", ['action' => 'cocokkan', 'invoice_id' => $other->id])->assertStatus(409);
        $this->assertSame(0, $other->refresh()->paid_amount, 'tidak dialokasikan dua kali');
    }

    public function test_pembayaran_diterima_otomatis_tidak_dapat_direkonsiliasi(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt']);
        $va = $this->issueVa($student, $invoice);
        $this->postWebhook($this->webhookPayload($va, 3_800_000, 'AUTO-1'))->assertOk();
        $payment = Payment::query()->firstOrFail();

        $this->signInAs(Role::Keuangan);
        $this->postJson("/api/v1/payments/{$payment->id}/reconcile", ['action' => 'tolak', 'note' => 'Mencoba membatalkan lunas'])->assertStatus(409);
        $this->assertSame(InvoiceStatus::Lunas, $invoice->refresh()->status);
    }

    public function test_hanya_keuangan_dan_super_admin_merekonsiliasi_dan_membaca_dibatasi(): void
    {
        $payment = $this->pendingPayment();
        $invoice = $this->makeInvoice($this->makeStudent($this->w['ti']), $this->w['period'], $this->w['ukt']);

        foreach ([Role::Mahasiswa, Role::Dosen, Role::Baak, Role::Kaprodi, Role::Pimpinan] as $role) {
            $this->signInAs($role);
            $this->postJson("/api/v1/payments/{$payment->id}/reconcile", ['action' => 'cocokkan', 'invoice_id' => $invoice->id])->assertForbidden();
        }
        foreach ([Role::Mahasiswa, Role::Dosen, Role::Baak, Role::Kaprodi] as $role) {
            $this->signInAs($role);
            $this->getJson('/api/v1/payments')->assertForbidden();
        }
        foreach ([Role::Pimpinan, Role::SuperAdmin] as $role) {
            $this->signInAs($role);
            $this->getJson('/api/v1/payments')->assertOk();
        }
        $this->assertSame(PaymentStatus::PerluRekonsiliasi, $payment->refresh()->status);
        $this->assertSame(0, Invoice::query()->sum('paid_amount'));
    }

    public function test_pembayaran_tidak_punya_rute_hapus(): void
    {
        $payment = $this->pendingPayment();
        $this->signInAs(Role::SuperAdmin);

        // Tidak ada rute hapus sama sekali (404 karena path tidak ada; 405 bila path ada tetapi metode tidak).
        $this->assertContains($this->deleteJson("/api/v1/payments/{$payment->id}")->getStatusCode(), [404, 405]);
        $this->assertDatabaseHas('payments', ['id' => $payment->id]);
    }
}
