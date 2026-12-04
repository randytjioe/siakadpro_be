<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Enums\InvoiceStatus;
use App\Domain\Finance\Models\Installment;
use App\Domain\Finance\Models\InstallmentPlan;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\ActivityLog;
use Tests\Support\BuildsFinanceWorld;
use Tests\TestCase;

/** Rencana cicilan (rules/07 §5): Σ termin = jumlah tagihan, sisa pembulatan ke termin terakhir. */
class InstallmentTest extends TestCase
{
    use BuildsFinanceWorld;

    private array $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = $this->financeWorld();
        $this->signInAs(Role::Keuangan);
    }

    private function invoice(int $amount = 3_800_000, array $attrs = [])
    {
        return $this->makeInvoice($this->makeStudent($this->w['ti']), $this->w['period'], $this->w['ukt'], $amount, $attrs);
    }

    public function test_pembagian_otomatis_menjumlah_tepat_dengan_sisa_di_termin_terakhir(): void
    {
        $invoice = $this->invoice(3_800_000);

        $res = $this->postJson("/api/v1/invoices/{$invoice->id}/installment-plan", ['terms' => 3, 'first_due_date' => '2026-11-02'])->assertCreated();

        $amounts = array_column($res->json('data.installments'), 'amount');
        $this->assertSame([1_266_666, 1_266_666, 1_266_668], $amounts);
        $this->assertSame(3_800_000, array_sum($amounts));
        $this->assertSame(['2026-11-02', '2026-12-02', '2027-01-01'], array_column($res->json('data.installments'), 'due_date'));
        $this->assertSame([1, 2, 3], array_column($res->json('data.installments'), 'seq'));
    }

    public function test_jarak_hari_dapat_diatur(): void
    {
        $invoice = $this->invoice(1_000_000);

        $res = $this->postJson("/api/v1/invoices/{$invoice->id}/installment-plan", ['terms' => 2, 'first_due_date' => '2026-11-01', 'interval_days' => 14])->assertCreated();

        $this->assertSame(['2026-11-01', '2026-11-15'], array_column($res->json('data.installments'), 'due_date'));
    }

    public function test_mode_eksplisit_menjumlah_tepat_atau_ditolak(): void
    {
        $invoice = $this->invoice(3_000_000);
        $path = "/api/v1/invoices/{$invoice->id}/installment-plan";

        $this->postJson($path, ['installments' => [['amount' => 1_000_000, 'due_date' => '2026-11-02'], ['amount' => 1_000_000, 'due_date' => '2026-12-02']]])
            ->assertUnprocessable()->assertJsonPath('errors.installments.0', 'Jumlah seluruh termin (2000000) harus sama dengan jumlah tagihan (3000000).');
        $this->postJson($path, ['installments' => [['amount' => 2_000_000, 'due_date' => '2026-11-02'], ['amount' => 1_000_001, 'due_date' => '2026-12-02']]])->assertUnprocessable();
        $this->assertSame(0, InstallmentPlan::query()->count());

        $res = $this->postJson($path, ['installments' => [['amount' => 2_000_000, 'due_date' => '2026-11-02'], ['amount' => 1_000_000, 'due_date' => '2026-12-02']]])->assertCreated();
        $this->assertSame([2_000_000, 1_000_000], array_column($res->json('data.installments'), 'amount'));
    }

    public function test_mode_eksplisit_menolak_jatuh_tempo_tidak_berurutan_dan_termin_nol(): void
    {
        $invoice = $this->invoice(3_000_000);
        $path = "/api/v1/invoices/{$invoice->id}/installment-plan";

        $this->postJson($path, ['installments' => [['amount' => 1_500_000, 'due_date' => '2026-12-02'], ['amount' => 1_500_000, 'due_date' => '2026-11-02']]])->assertUnprocessable();
        $this->postJson($path, ['installments' => [['amount' => 3_000_000, 'due_date' => '2026-11-02'], ['amount' => 0, 'due_date' => '2026-12-02']]])->assertUnprocessable();
        $this->postJson($path, ['installments' => [['amount' => 3_000_000, 'due_date' => '2026-11-02']]])->assertUnprocessable();
    }

    public function test_jumlah_termin_dibatasi_dua_sampai_dua_belas_dan_wajib_diisi(): void
    {
        $invoice = $this->invoice();
        $path = "/api/v1/invoices/{$invoice->id}/installment-plan";

        $this->postJson($path, ['terms' => 1, 'first_due_date' => '2026-11-02'])->assertUnprocessable()->assertJsonValidationErrors('terms');
        $this->postJson($path, ['terms' => 13, 'first_due_date' => '2026-11-02'])->assertUnprocessable()->assertJsonValidationErrors('terms');
        $this->postJson($path, ['terms' => 3])->assertUnprocessable()->assertJsonValidationErrors('first_due_date');
        $this->postJson($path, [])->assertUnprocessable();
        $this->postJson($path, ['terms' => 12, 'first_due_date' => '2026-11-02'])->assertCreated()->assertJsonCount(12, 'data.installments');
    }

    public function test_satu_tagihan_satu_rencana_dan_hanya_untuk_tagihan_belum_dibayar(): void
    {
        $invoice = $this->invoice();
        $payload = ['terms' => 2, 'first_due_date' => '2026-11-02'];
        $this->postJson("/api/v1/invoices/{$invoice->id}/installment-plan", $payload)->assertCreated();
        $this->postJson("/api/v1/invoices/{$invoice->id}/installment-plan", $payload)->assertStatus(409);

        $partly = $this->invoice(3_800_000, ['status' => InvoiceStatus::Cicilan]);
        $partly->forceFill(['paid_amount' => 100])->save();
        $lunas = $this->invoice(3_800_000, ['status' => InvoiceStatus::Lunas]);
        $cancelled = $this->invoice(3_800_000, ['status' => InvoiceStatus::Dibatalkan]);
        foreach ([$partly, $lunas, $cancelled] as $other) {
            $this->postJson("/api/v1/invoices/{$other->id}/installment-plan", $payload)->assertStatus(409);
        }
        $this->assertSame(1, InstallmentPlan::query()->count());
    }

    public function test_cicilan_tercatat_di_audit_dengan_jumlah_per_termin(): void
    {
        $invoice = $this->invoice(3_800_000);
        $this->postJson("/api/v1/invoices/{$invoice->id}/installment-plan", ['terms' => 3, 'first_due_date' => '2026-11-02'])->assertCreated();

        $log = ActivityLog::query()->where('action', 'installments.created')->firstOrFail();
        $this->assertSame([1_266_666, 1_266_666, 1_266_668], $log->properties['after']['amounts']);
        $this->assertSame(3, $log->properties['after']['terms']);
        $this->assertSame(3_800_000, (int) Installment::query()->sum('amount'));
    }

    public function test_hanya_keuangan_dan_super_admin_membuat_rencana_cicilan(): void
    {
        $invoice = $this->invoice();
        foreach ([Role::Mahasiswa, Role::Dosen, Role::Baak, Role::Kaprodi, Role::Pimpinan] as $role) {
            $this->signInAs($role);
            $this->postJson("/api/v1/invoices/{$invoice->id}/installment-plan", ['terms' => 2, 'first_due_date' => '2026-11-02'])->assertForbidden();
        }
        $this->assertSame(0, InstallmentPlan::query()->count());
        $this->signInAs(Role::SuperAdmin);
        $this->postJson("/api/v1/invoices/{$invoice->id}/installment-plan", ['terms' => 2, 'first_due_date' => '2026-11-02'])->assertCreated();
    }
}
