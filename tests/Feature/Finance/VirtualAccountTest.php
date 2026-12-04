<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Enums\InvoiceStatus;
use App\Domain\Finance\Enums\VaStatus;
use App\Domain\Finance\Models\VirtualAccount;
use App\Domain\Finance\Services\VirtualAccountService;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\ActivityLog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\BuildsFinanceWorld;
use Tests\TestCase;

/** Virtual Account (rules/07 §3): satu VA aktif per tagihan, idempoten, kedaluwarsa, penyedia dikonfigurasi. */
class VirtualAccountTest extends TestCase
{
    use BuildsFinanceWorld;

    private array $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = $this->financeWorld();
    }

    public function test_mahasiswa_membuat_va_dan_tagihan_menunggu_pembayaran(): void
    {
        $student = $this->makeStudent($this->w['ti'], ['nim' => '2311102045']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt']);
        $this->signInAsStudent($student);

        $res = $this->postJson("/api/v1/invoices/{$invoice->id}/va")->assertCreated();

        $res->assertJsonPath('data.created', true)->assertJsonPath('data.invoice.status.value', 'menunggu_pembayaran')
            ->assertJsonPath('data.invoice.virtual_account.status.value', 'aktif')->assertJsonPath('data.invoice.virtual_account.provider', 'simulator');
        $number = $res->json('data.invoice.virtual_account.number');
        $this->assertMatchesRegularExpression('/^9999002311102045\d{2}$/', $number, 'awalan + NIM 12 digit + urutan');
        $this->assertSame(InvoiceStatus::MenungguPembayaran, $invoice->refresh()->status);
    }

    public function test_permintaan_berulang_mengembalikan_va_yang_sama(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt']);
        $this->signInAsStudent($student);

        $first = $this->postJson("/api/v1/invoices/{$invoice->id}/va")->assertCreated();
        $again = $this->postJson("/api/v1/invoices/{$invoice->id}/va")->assertOk();
        $third = $this->postJson("/api/v1/invoices/{$invoice->id}/va")->assertOk();

        $this->assertFalse($again->json('data.created'));
        $this->assertSame($first->json('data.invoice.virtual_account.number'), $again->json('data.invoice.virtual_account.number'));
        $this->assertSame($first->json('data.virtual_account_id'), $third->json('data.virtual_account_id'));
        $this->assertSame(1, VirtualAccount::query()->count());
    }

    public function test_database_menjamin_satu_va_aktif_per_tagihan(): void
    {
        $invoice = $this->makeInvoice($this->makeStudent($this->w['ti']), $this->w['period'], $this->w['ukt']);
        VirtualAccount::create(['invoice_id' => $invoice->id, 'number' => '999900000000000001', 'provider' => 'simulator', 'status' => VaStatus::Aktif, 'active_invoice_id' => $invoice->id, 'expires_at' => now()->addDay()]);

        $this->expectException(UniqueConstraintViolationException::class);
        VirtualAccount::create(['invoice_id' => $invoice->id, 'number' => '999900000000000002', 'provider' => 'simulator', 'status' => VaStatus::Aktif, 'active_invoice_id' => $invoice->id, 'expires_at' => now()->addDay()]);
    }

    public function test_nomor_va_unik_global(): void
    {
        $a = $this->makeInvoice($this->makeStudent($this->w['ti']), $this->w['period'], $this->w['ukt']);
        $b = $this->makeInvoice($this->makeStudent($this->w['ti']), $this->w['period'], $this->w['ukt']);
        VirtualAccount::create(['invoice_id' => $a->id, 'number' => '999900000000000009', 'provider' => 'simulator', 'status' => VaStatus::Dibayar, 'expires_at' => now()->addDay()]);

        $this->expectException(UniqueConstraintViolationException::class);
        VirtualAccount::create(['invoice_id' => $b->id, 'number' => '999900000000000009', 'provider' => 'simulator', 'status' => VaStatus::Aktif, 'active_invoice_id' => $b->id, 'expires_at' => now()->addDay()]);
    }

    public function test_va_kedaluwarsa_diganti_va_baru_dengan_nomor_berbeda(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt']);
        $this->signInAsStudent($student);
        $first = $this->postJson("/api/v1/invoices/{$invoice->id}/va")->assertCreated()->json('data.invoice.virtual_account.number');

        // Masa berlaku bawaan 72 jam (settings.va_expiry_hours).
        Carbon::setTestNow(now()->addHours(73));
        $second = $this->postJson("/api/v1/invoices/{$invoice->id}/va")->assertCreated();

        $this->assertNotSame($first, $second->json('data.invoice.virtual_account.number'));
        $this->assertSame(VaStatus::Kedaluwarsa, VirtualAccount::query()->where('number', $first)->firstOrFail()->status);
        $this->assertSame(1, VirtualAccount::query()->where('status', VaStatus::Aktif->value)->count());
    }

    public function test_masa_berlaku_mengikuti_pengaturan(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt']);
        $this->signInAs(Role::SuperAdmin);
        $this->putJson('/api/v1/settings', ['settings' => ['va_expiry_hours' => 24]])->assertOk();

        $this->signInAsStudent($student);
        $res = $this->postJson("/api/v1/invoices/{$invoice->id}/va")->assertCreated();

        $this->assertSame(now()->addHours(24)->toIso8601String(), $res->json('data.invoice.virtual_account.expires_at'));
    }

    public function test_tagihan_lunas_atau_dibatalkan_tidak_dapat_dibuatkan_va(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $lunas = $this->makeInvoice($student, $this->w['period'], $this->w['ukt'], 3_800_000, ['status' => InvoiceStatus::Lunas]);
        $other = $this->makeStudent($this->w['ti']);
        $cancelled = $this->makeInvoice($other, $this->w['period'], $this->w['ukt'], 3_800_000, ['status' => InvoiceStatus::Dibatalkan]);

        $this->signInAsStudent($student);
        $this->postJson("/api/v1/invoices/{$lunas->id}/va")->assertStatus(409);
        $this->signInAsStudent($other);
        $this->postJson("/api/v1/invoices/{$cancelled->id}/va")->assertStatus(409);
        $this->assertSame(0, VirtualAccount::query()->count());
    }

    public function test_mahasiswa_tidak_dapat_membuat_va_untuk_tagihan_orang_lain_dan_staf_tidak_bisa(): void
    {
        $mine = $this->makeStudent($this->w['ti']);
        $theirs = $this->makeInvoice($this->makeStudent($this->w['ti']), $this->w['period'], $this->w['ukt']);

        $this->signInAsStudent($mine);
        $this->postJson("/api/v1/invoices/{$theirs->id}/va")->assertForbidden();
        foreach ([Role::Keuangan, Role::Baak, Role::Kaprodi, Role::Pimpinan, Role::SuperAdmin, Role::Dosen] as $role) {
            $this->signInAs($role);
            $this->postJson("/api/v1/invoices/{$theirs->id}/va")->assertForbidden();
        }
        $this->assertSame(0, VirtualAccount::query()->count());
        $this->assertSame(InvoiceStatus::BelumBayar, $theirs->refresh()->status);
    }

    public function test_penyedia_belum_dikonfigurasi_menghasilkan_503_dan_tanpa_efek(): void
    {
        config(['finance.provider' => null]);
        $student = $this->makeStudent($this->w['ti']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt']);
        $this->signInAsStudent($student);

        $this->postJson("/api/v1/invoices/{$invoice->id}/va")->assertStatus(503)->assertJsonPath('message', 'Penyedia pembayaran belum dikonfigurasi. Hubungi keuangan kampus.');
        $this->assertSame(InvoiceStatus::BelumBayar, $invoice->refresh()->status);
        $this->assertSame(0, VirtualAccount::query()->count());
    }

    public function test_pembuatan_va_tercatat_tanpa_nomor_penuh(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt']);
        $number = $this->issueVa($student, $invoice);

        $log = ActivityLog::query()->where('action', 'va.created')->firstOrFail();
        $this->assertSame(substr($number, -4), $log->properties['after']['va_last4']);
        $this->assertStringNotContainsString($number, json_encode($log->properties));
    }

    public function test_pembuatan_va_dibatasi_laju(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt']);
        $this->signInAsStudent($student);
        RateLimiter::clear('va');

        for ($i = 0; $i < 10; $i++) {
            $this->postJson("/api/v1/invoices/{$invoice->id}/va")->assertSuccessful();
        }
        $this->postJson("/api/v1/invoices/{$invoice->id}/va")->assertStatus(429);
    }

    public function test_tugas_terjadwal_menandai_va_kedaluwarsa_dan_mengembalikan_tagihan(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt']);
        $this->issueVa($student, $invoice);

        $this->assertSame(0, app(VirtualAccountService::class)->expireDue(), 'belum kedaluwarsa');

        Carbon::setTestNow(now()->addHours(73));
        $this->artisan('finance:expire-virtual-accounts')->expectsOutput('1 VA ditandai kedaluwarsa.')->assertSuccessful();

        $va = VirtualAccount::query()->firstOrFail();
        $this->assertSame(VaStatus::Kedaluwarsa, $va->status);
        $this->assertNull($va->active_invoice_id);
        $this->assertSame(InvoiceStatus::BelumBayar, $invoice->refresh()->status);
        $this->assertSame(0, app(VirtualAccountService::class)->expireDue(), 'idempoten');
    }

    public function test_tagihan_cicilan_tetap_cicilan_ketika_va_kedaluwarsa(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt'], 3_800_000, ['status' => InvoiceStatus::Cicilan]);
        $invoice->forceFill(['paid_amount' => 1_266_666])->save();
        VirtualAccount::create(['invoice_id' => $invoice->id, 'number' => '999900000000000077', 'provider' => 'simulator', 'status' => VaStatus::Aktif, 'active_invoice_id' => $invoice->id, 'expires_at' => now()->subMinute()]);

        app(VirtualAccountService::class)->expireDue();

        $this->assertSame(InvoiceStatus::Cicilan, $invoice->refresh()->status);
        $this->assertSame(VaStatus::Kedaluwarsa, VirtualAccount::query()->firstOrFail()->status);
    }
}
