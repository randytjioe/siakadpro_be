<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Enums\InvoiceStatus;
use App\Domain\Finance\Enums\PaymentStatus;
use App\Domain\Finance\Enums\ReconcileReason;
use App\Domain\Finance\Enums\VaStatus;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Finance\Models\Payment;
use App\Domain\Finance\Models\VirtualAccount;
use App\Domain\Finance\Services\Providers\SimulatorProvider;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\ActivityLog;
use App\Domain\Identity\Models\Notification;
use App\Domain\People\Models\Student;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Tests\Support\BuildsFinanceWorld;
use Tests\TestCase;

/** Webhook pembayaran (rules/07 §4): tanda tangan, ukuran, idempoten, tidak menebak. */
class WebhookTest extends TestCase
{
    use BuildsFinanceWorld;

    private array $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = $this->financeWorld();
    }

    /** @return array{0: Student, 1: Invoice, 2: string} */
    private function openInvoice(int $amount = 3_800_000): array
    {
        $student = $this->makeStudent($this->w['ti']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt'], $amount);
        $va = $this->issueVa($student, $invoice);
        $this->flushHeaders();

        return [$student, $invoice->refresh(), $va];
    }

    public function test_pembayaran_pas_melunasi_tagihan_dan_menandai_va_dibayar(): void
    {
        [$student, $invoice, $va] = $this->openInvoice();

        $this->postWebhook($this->webhookPayload($va, 3_800_000))->assertOk()->assertJsonPath('data.status', 'accepted');

        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Lunas, $invoice->status);
        $this->assertSame(3_800_000, $invoice->paid_amount);
        $payment = Payment::query()->firstOrFail();
        $this->assertSame(PaymentStatus::Diterima, $payment->status);
        $this->assertSame($invoice->id, $payment->invoice_id);
        $this->assertSame(VaStatus::Dibayar, VirtualAccount::query()->firstOrFail()->status);
        $this->assertNull(VirtualAccount::query()->firstOrFail()->active_invoice_id);
    }

    public function test_webhook_tiga_kali_dengan_referensi_sama_menghasilkan_satu_pembayaran(): void
    {
        [, $invoice, $va] = $this->openInvoice();
        $payload = $this->webhookPayload($va, 3_800_000, 'DUP-1');

        $this->postWebhook($payload)->assertOk()->assertJsonPath('data.status', 'accepted');
        $this->postWebhook($payload)->assertOk()->assertJsonPath('data.status', 'duplicate');
        $this->postWebhook($payload)->assertOk()->assertJsonPath('data.status', 'duplicate');

        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(3_800_000, $invoice->refresh()->paid_amount, 'tidak dibayar dua kali');
        $this->assertSame(1, ActivityLog::query()->where('action', 'payments.received')->count());
        $this->assertSame(1, Notification::query()->where('type', 'payment.paid')->count());
    }

    public function test_ulang_dengan_referensi_sama_tetapi_jumlah_berbeda_tetap_duplikat_tanpa_efek(): void
    {
        [, $invoice, $va] = $this->openInvoice();
        $this->postWebhook($this->webhookPayload($va, 3_800_000, 'DUP-2'))->assertOk();

        $this->postWebhook($this->webhookPayload($va, 1, 'DUP-2'))->assertOk()->assertJsonPath('data.status', 'duplicate');

        $this->assertSame(3_800_000, $invoice->refresh()->paid_amount);
        $this->assertSame(3_800_000, Payment::query()->firstOrFail()->amount);
    }

    public function test_tanda_tangan_salah_atau_tidak_ada_ditolak_401_tanpa_efek(): void
    {
        [, $invoice, $va] = $this->openInvoice();
        $payload = $this->webhookPayload($va, 3_800_000);

        $this->postWebhook($payload, 'deadbeef')->assertStatus(401)->assertJsonPath('message', 'Tanda tangan tidak valid.');
        $this->postWebhook($payload, sign: false)->assertStatus(401);
        $this->postWebhook($payload, '')->assertStatus(401);
        // Tanda tangan sah untuk badan LAIN (badan dimodifikasi sesudah ditandatangani).
        $sig = (new SimulatorProvider)->sign(json_encode($payload));
        $this->postWebhook($this->webhookPayload($va, 1), $sig)->assertStatus(401);

        $this->assertSame(0, Payment::query()->count());
        $this->assertSame(0, $invoice->refresh()->paid_amount);
        $this->assertSame(InvoiceStatus::MenungguPembayaran, $invoice->status);
    }

    public function test_tanda_tangan_diperiksa_waktu_konstan_dan_huruf_besar_diterima_setara(): void
    {
        [, , $va] = $this->openInvoice();
        $body = json_encode($this->webhookPayload($va, 3_800_000));
        $sig = (new SimulatorProvider)->sign($body);

        $this->postWebhook($body, strtoupper($sig))->assertOk();
        $this->assertStringContainsString('hash_equals', file_get_contents(app_path('Domain/Finance/Services/Providers/SimulatorProvider.php')));
    }

    public function test_penolakan_tanda_tangan_tidak_menulis_badan_atau_nomor_va_ke_log(): void
    {
        [, , $va] = $this->openInvoice();
        $lines = [];
        Log::listen(function ($event) use (&$lines) {
            $lines[] = $event->message.' '.json_encode($event->context);
        });

        $this->postWebhook($this->webhookPayload($va, 3_800_000), 'salah')->assertStatus(401);

        $this->assertNotEmpty($lines);
        $this->assertStringNotContainsString($va, implode("\n", $lines));
    }

    public function test_jumlah_kurang_tanpa_cicilan_masuk_rekonsiliasi_dan_tidak_dialokasikan(): void
    {
        [, $invoice, $va] = $this->openInvoice();

        $this->postWebhook($this->webhookPayload($va, 1_000_000))->assertOk()->assertJsonPath('data.status', 'perlu_rekonsiliasi');

        $payment = Payment::query()->firstOrFail();
        $this->assertSame(PaymentStatus::PerluRekonsiliasi, $payment->status);
        $this->assertSame(ReconcileReason::JumlahKurang, $payment->reconcile_reason);
        $this->assertSame(0, $invoice->refresh()->paid_amount, 'jumlah salah tidak ditebak');
        $this->assertSame(InvoiceStatus::MenungguPembayaran, $invoice->status);
    }

    public function test_jumlah_lebih_masuk_rekonsiliasi(): void
    {
        [, $invoice, $va] = $this->openInvoice();

        $this->postWebhook($this->webhookPayload($va, 3_800_001))->assertOk()->assertJsonPath('data.status', 'perlu_rekonsiliasi');

        $this->assertSame(ReconcileReason::JumlahLebih, Payment::query()->firstOrFail()->reconcile_reason);
        $this->assertSame(0, $invoice->refresh()->paid_amount);
    }

    public function test_va_tidak_dikenal_dicatat_untuk_rekonsiliasi_tanpa_tagihan(): void
    {
        $this->postWebhook($this->webhookPayload('999900000000000123', 500_000, 'UNK-1'))->assertOk()->assertJsonPath('data.status', 'perlu_rekonsiliasi');

        $payment = Payment::query()->firstOrFail();
        $this->assertNull($payment->invoice_id);
        $this->assertSame(ReconcileReason::VaTidakDikenal, $payment->reconcile_reason);
        // Penyedia mengulang: tetap satu baris.
        $this->postWebhook($this->webhookPayload('999900000000000123', 500_000, 'UNK-1'))->assertJsonPath('data.status', 'duplicate');
        $this->assertSame(1, Payment::query()->count());
    }

    public function test_pembayaran_ke_va_kedaluwarsa_tetap_dicatat_dan_ditandai(): void
    {
        [, $invoice, $va] = $this->openInvoice();
        Carbon::setTestNow(now()->addHours(80));

        $this->postWebhook($this->webhookPayload($va, 3_800_000, 'LATE-1', now()->toIso8601String()))->assertOk()->assertJsonPath('data.status', 'perlu_rekonsiliasi');

        $payment = Payment::query()->firstOrFail();
        $this->assertSame(ReconcileReason::VaKedaluwarsa, $payment->reconcile_reason);
        $this->assertSame($invoice->id, $payment->invoice_id, 'tagihan diketahui, hanya VA yang kedaluwarsa');
        $this->assertSame(0, $invoice->refresh()->paid_amount);
    }

    public function test_pembayaran_ke_va_yang_sudah_ditandai_kedaluwarsa_oleh_penjadwal_juga_ditandai(): void
    {
        [, $invoice, $va] = $this->openInvoice();
        Carbon::setTestNow(now()->addHours(80));
        $this->artisan('finance:expire-virtual-accounts')->assertSuccessful();

        $this->postWebhook($this->webhookPayload($va, 3_800_000))->assertOk()->assertJsonPath('data.status', 'perlu_rekonsiliasi');

        $this->assertSame(ReconcileReason::VaKedaluwarsa, Payment::query()->firstOrFail()->reconcile_reason);
        $this->assertSame(0, $invoice->refresh()->paid_amount);
    }

    public function test_pembayaran_ke_tagihan_dibatalkan_dan_ke_tagihan_lunas_ditandai(): void
    {
        [, $cancel, $vaCancel] = $this->openInvoice();
        // Tagihan dibatalkan setelah VA terbit (VA dipaksa tetap tercatat aktif untuk mensimulasikan pembayaran yang telat).
        $cancel->forceFill(['status' => InvoiceStatus::Dibatalkan, 'cancelled_at' => now(), 'cancel_reason' => 'Salah tagih'])->save();
        $this->postWebhook($this->webhookPayload($vaCancel, 3_800_000, 'C-1'))->assertJsonPath('data.status', 'perlu_rekonsiliasi');
        $this->assertSame(ReconcileReason::TagihanDibatalkan, Payment::query()->where('provider_ref', 'C-1')->firstOrFail()->reconcile_reason);

        [, , $va] = $this->openInvoice();
        $this->postWebhook($this->webhookPayload($va, 3_800_000, 'P-1'))->assertJsonPath('data.status', 'accepted');
        // Pembayaran kedua dengan referensi BARU ke tagihan yang sudah lunas.
        $this->postWebhook($this->webhookPayload($va, 3_800_000, 'P-2'))->assertJsonPath('data.status', 'perlu_rekonsiliasi');
        $this->assertSame(ReconcileReason::TagihanSudahLunas, Payment::query()->where('provider_ref', 'P-2')->firstOrFail()->reconcile_reason);
        $this->assertSame(3_800_000, Invoice::query()->whereKey(Payment::query()->where('provider_ref', 'P-1')->value('invoice_id'))->value('paid_amount'));
    }

    public function test_muatan_tidak_valid_ditolak_tanpa_efek(): void
    {
        [, , $va] = $this->openInvoice();

        $this->postWebhook(array_merge($this->webhookPayload($va, 3_800_000), ['amount' => 3_800_000.5]))->assertStatus(422);
        $bad = fn (array $over) => $this->postWebhook(array_merge($this->webhookPayload($va, 3_800_000), $over))->assertStatus(422);
        $bad(['amount' => 0]);
        $bad(['amount' => -5]);
        $bad(['amount' => '3800000']);
        $bad(['provider_ref' => '']);
        $bad(['va_number' => 'ABC']);
        $bad(['paid_at' => 'kemarin sore']);
        // Literal desimal di JSON mentah ("3800000.0") tetap float setelah decode -> ditolak.
        $raw = '{"provider_ref":"RAW-1","va_number":"'.$va.'","amount":3800000.0,"paid_at":"2026-10-30T10:00:00+07:00"}';
        $this->postWebhook($raw)->assertStatus(422);
        $this->postWebhook('bukan json', (new SimulatorProvider)->sign('bukan json'))->assertStatus(422);
        $this->postWebhook('[1,2]', (new SimulatorProvider)->sign('[1,2]'))->assertStatus(422);

        $this->assertSame(0, Payment::query()->count());
    }

    public function test_badan_terlalu_besar_ditolak_413_sebelum_diproses(): void
    {
        $big = json_encode(['provider_ref' => str_repeat('x', 9000), 'va_number' => '999900000000000001', 'amount' => 1, 'paid_at' => now()->toIso8601String()]);

        $this->postWebhook($big)->assertStatus(413);
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_hanya_post_dan_penyedia_tidak_dikenal_atau_tidak_aktif_404(): void
    {
        $this->getJson('/api/v1/webhooks/payments/simulator')->assertStatus(405);
        $this->postWebhook(['x' => 1], provider: 'bank-xyz')->assertNotFound();

        config(['finance.provider' => null]);
        $this->postWebhook($this->webhookPayload('999900000000000001', 1))->assertNotFound();
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_webhook_tidak_memerlukan_token_dan_tidak_menyentuh_sesi(): void
    {
        [, , $va] = $this->openInvoice();
        $this->flushHeaders();

        $res = $this->postWebhook($this->webhookPayload($va, 3_800_000))->assertOk();

        $this->assertEmpty($res->headers->getCookies(), 'tanpa cookie');
    }

    public function test_audit_pembayaran_tidak_memuat_nomor_va_dan_ditulis_dengan_pelaku_kosong(): void
    {
        [, $invoice, $va] = $this->openInvoice();
        $this->postWebhook($this->webhookPayload($va, 3_800_000))->assertOk();

        $log = ActivityLog::query()->where('action', 'payments.received')->firstOrFail();
        $this->assertNull($log->user_id, 'webhook tidak punya pengguna');
        $this->assertSame($invoice->id, $log->properties['after']['invoice_id']);
        $this->assertSame(3_800_000, $log->properties['after']['amount']);
        $this->assertSame('diterima', $log->properties['after']['status']);
        $this->assertStringNotContainsString($va, json_encode($log->properties));
        $this->assertStringNotContainsString($va, json_encode(Payment::query()->firstOrFail()->raw), 'muatan mentah yang disimpan juga tanpa nomor VA');
    }

    public function test_tanggal_penerimaan_memakai_hari_kampus_bukan_utc(): void
    {
        [, , $va] = $this->openInvoice();

        // 18.00 UTC tanggal 30 = 01.00 WIB tanggal 31.
        $this->postWebhook($this->webhookPayload($va, 3_800_000, 'TZ-1', '2026-10-30T18:00:00Z'))->assertOk();

        $this->assertSame('2026-10-31', Payment::query()->firstOrFail()->paid_on->toDateString());
    }

    public function test_pembayaran_cicilan_dialokasikan_ke_termin_tertua_lalu_melunasi(): void
    {
        [, $invoice, $va] = $this->openInvoice(3_800_000);
        $this->signInAs(Role::Keuangan);
        $this->postJson("/api/v1/invoices/{$invoice->id}/installment-plan", ['terms' => 3, 'first_due_date' => '2026-11-02'])->assertCreated();

        $this->postWebhook($this->webhookPayload($va, 1_266_666, 'I-1'))->assertJsonPath('data.status', 'accepted');
        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Cicilan, $invoice->status);
        $this->assertSame(1_266_666, $invoice->paid_amount);
        $this->assertSame([1_266_666, 0, 0], $invoice->installmentPlan->installments->pluck('paid_amount')->all());
        $this->assertSame(VaStatus::Aktif, VirtualAccount::query()->firstOrFail()->status, 'VA tetap aktif sampai lunas');

        // Pembayaran 1,5 juta: melunasi termin 2 (1.266.666) dan 233.334 ke termin 3.
        $this->postWebhook($this->webhookPayload($va, 1_500_000, 'I-2'))->assertJsonPath('data.status', 'accepted');
        $this->assertSame([1_266_666, 1_266_666, 233_334], $invoice->refresh()->installmentPlan->installments->pluck('paid_amount')->all());

        // Lebih dari sisa (1.033.334 = 3.800.000 - 2.766.666): ditandai, tidak dialokasikan.
        $this->postWebhook($this->webhookPayload($va, 1_033_335, 'I-3'))->assertJsonPath('data.status', 'perlu_rekonsiliasi');
        $this->postWebhook($this->webhookPayload($va, 1_033_334, 'I-4'))->assertJsonPath('data.status', 'accepted');

        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Lunas, $invoice->status);
        $this->assertSame(3_800_000, $invoice->paid_amount);
        $this->assertSame(3_800_000, array_sum($invoice->installmentPlan->installments->pluck('paid_amount')->all()));
        $this->assertSame(VaStatus::Dibayar, VirtualAccount::query()->firstOrFail()->status);
    }

    public function test_konsistensi_paid_amount_sama_dengan_jumlah_pembayaran_teralokasi(): void
    {
        [, $invoice, $va] = $this->openInvoice(3_800_000);
        $this->signInAs(Role::Keuangan);
        $this->postJson("/api/v1/invoices/{$invoice->id}/installment-plan", ['terms' => 4, 'first_due_date' => '2026-11-02'])->assertCreated();

        foreach ([500_000, 700_000, 900_000, 800_000] as $i => $amount) {
            $this->postWebhook($this->webhookPayload($va, $amount, "K-$i"))->assertOk();
        }

        $applied = (int) Payment::query()->whereIn('status', ['diterima', 'dicocokkan'])->where('invoice_id', $invoice->id)->sum('amount');
        $this->assertSame($applied, $invoice->refresh()->paid_amount);
        $this->assertSame($invoice->paid_amount, (int) \DB::table('installments')->sum('paid_amount'));
    }

    public function test_notifikasi_pembayaran_hanya_untuk_mahasiswa_pemilik(): void
    {
        [$student, , $va] = $this->openInvoice();
        $other = $this->makeStudent($this->w['si']);

        $this->postWebhook($this->webhookPayload($va, 3_800_000))->assertOk();

        $this->assertSame(1, Notification::query()->where('user_id', $student->user_id)->where('type', 'payment.paid')->count());
        $this->assertSame(0, Notification::query()->where('user_id', $other->user_id)->count());
        $note = Notification::query()->where('user_id', $student->user_id)->where('type', 'payment.paid')->firstOrFail();
        $this->assertStringNotContainsString($va, $note->body.json_encode($note->data));
    }
}
