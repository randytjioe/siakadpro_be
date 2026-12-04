<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Enums\InvoiceStatus;
use App\Domain\Finance\Models\Payment;
use App\Domain\Finance\Services\FinanceConfigGuard;
use App\Domain\Finance\Services\Providers\SimulatorProvider;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\ActivityLog;
use RuntimeException;
use Tests\Support\BuildsFinanceWorld;
use Tests\TestCase;

/** Simulator pembayaran (rules/07 §3, rules/12): jalur webhook yang sama, mati di produksi. */
class SimulatorTest extends TestCase
{
    use BuildsFinanceWorld;

    private array $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = $this->financeWorld();
    }

    public function test_mahasiswa_membayar_va_sendiri_lewat_simulator_dan_tagihan_lunas(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt']);
        $this->issueVa($student, $invoice);

        $res = $this->postJson("/api/v1/simulator/invoices/{$invoice->id}/pay")->assertOk();

        $res->assertJsonPath('data.status', 'accepted')->assertJsonPath('data.invoice.status.value', 'lunas')->assertJsonPath('data.invoice.paid_amount', 3_800_000);
        $payment = Payment::query()->firstOrFail();
        $this->assertSame('simulator', $payment->provider);
        $this->assertStringStartsWith('SIM-', $payment->provider_ref, 'melewati jalur webhook, bukan jalan pintas');
        $this->assertSame(1, ActivityLog::query()->where('action', 'payments.received')->count());
        $this->assertSame(1, ActivityLog::query()->where('action', 'payments.simulated')->count());
    }

    public function test_dua_kali_bayar_simulator_tidak_menggandakan(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt']);
        $this->issueVa($student, $invoice);

        $this->postJson("/api/v1/simulator/invoices/{$invoice->id}/pay")->assertOk()->assertJsonPath('data.status', 'accepted');
        // Setelah lunas VA tidak lagi aktif.
        $this->postJson("/api/v1/simulator/invoices/{$invoice->id}/pay")->assertUnprocessable();
        $this->assertSame(1, Payment::query()->count());
    }

    public function test_jumlah_sebagian_tanpa_cicilan_masuk_rekonsiliasi(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt']);
        $this->issueVa($student, $invoice);

        $this->postJson("/api/v1/simulator/invoices/{$invoice->id}/pay", ['amount' => 500_000])->assertOk()->assertJsonPath('data.status', 'perlu_rekonsiliasi');
        $this->assertSame(0, $invoice->refresh()->paid_amount);
        $this->assertSame(InvoiceStatus::MenungguPembayaran, $invoice->status);
    }

    public function test_tanpa_va_aktif_ditolak(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt']);

        $this->signInAsStudent($student);
        $this->postJson("/api/v1/simulator/invoices/{$invoice->id}/pay")->assertUnprocessable()->assertJsonValidationErrors('invoice_id');
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_keuangan_boleh_tetapi_mahasiswa_lain_dan_peran_lain_tidak(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt']);
        $this->issueVa($student, $invoice);

        $this->signInAsStudent($this->makeStudent($this->w['ti']));
        $this->postJson("/api/v1/simulator/invoices/{$invoice->id}/pay")->assertForbidden();
        foreach ([Role::Dosen, Role::Baak, Role::Kaprodi, Role::Pimpinan] as $role) {
            $this->signInAs($role);
            $this->postJson("/api/v1/simulator/invoices/{$invoice->id}/pay")->assertForbidden();
        }
        $this->assertSame(0, Payment::query()->count());

        $this->signInAs(Role::Keuangan);
        $this->postJson("/api/v1/simulator/invoices/{$invoice->id}/pay")->assertOk()->assertJsonPath('data.status', 'accepted');
    }

    public function test_simulator_mati_bila_penyedia_bukan_simulator(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt']);
        $this->issueVa($student, $invoice);

        config(['finance.provider' => null]);
        $this->signInAs(Role::Keuangan);
        $this->postJson("/api/v1/simulator/invoices/{$invoice->id}/pay")->assertNotFound();
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_aplikasi_menolak_jalan_di_produksi_dengan_simulator_aktif(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('simulator');
        FinanceConfigGuard::assertSafe(true, 'simulator');
    }

    public function test_produksi_tanpa_simulator_dan_non_produksi_dengan_simulator_diperbolehkan(): void
    {
        FinanceConfigGuard::assertSafe(true, null);
        FinanceConfigGuard::assertSafe(true, 'bank-nyata');
        FinanceConfigGuard::assertSafe(false, 'simulator');
        $this->assertTrue(true);
    }

    public function test_bawaan_penyedia_di_produksi_adalah_kosong(): void
    {
        $source = file_get_contents(config_path('finance.php'));
        $this->assertStringContainsString("env('APP_ENV') === 'production' ? null : 'simulator'", $source);
    }

    public function test_rahasia_webhook_tidak_ditulis_di_repo_dan_berasal_dari_env_atau_app_key(): void
    {
        $this->assertStringNotContainsString('secret-demo', file_get_contents(config_path('finance.php')));

        config(['finance.simulator.webhook_secret' => null]);
        $derived = (new SimulatorProvider)->sign('x');
        config(['finance.simulator.webhook_secret' => 'rahasia-uji-env']);
        $fromEnv = (new SimulatorProvider)->sign('x');

        $this->assertNotSame($derived, $fromEnv);
        $this->assertSame(64, strlen($derived));
        $this->assertSame($fromEnv, hash_hmac('sha256', 'x', 'rahasia-uji-env'));
    }
}
