<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Enums\InvoiceStatus;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Identity\Enums\Role;
use Tests\Support\BuildsFinanceWorld;
use Tests\TestCase;

/** Laporan keuangan (rules/07 §6, rules/17): penerimaan harian dan tunggakan per prodi; Σ ringkasan = Σ detail. */
class ReportTest extends TestCase
{
    use BuildsFinanceWorld;

    private array $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = $this->financeWorld();
    }

    /** Buat tagihan, VA, lalu bayar penuh pada waktu tertentu lewat webhook. */
    private function pay(string $paidAt, int $amount = 3_800_000, ?string $program = 'ti', ?string $ref = null): void
    {
        $student = $this->makeStudent($this->w[$program]);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt'], $amount);
        $va = $this->issueVa($student, $invoice);
        $this->flushHeaders();
        $this->postWebhook($this->webhookPayload($va, $amount, $ref ?? 'R-'.uniqid(), $paidAt))->assertOk()->assertJsonPath('data.status', 'accepted');
    }

    public function test_penerimaan_harian_dijumlah_per_tanggal_kampus_dan_penyedia(): void
    {
        $this->pay('2026-10-28T03:00:00Z', 3_800_000);
        $this->pay('2026-10-28T08:00:00Z', 3_400_000, 'si');
        $this->pay('2026-10-29T03:00:00Z', 3_800_000);
        // 18.00 UTC tanggal 29 = 01.00 WIB tanggal 30.
        $this->pay('2026-10-29T18:00:00Z', 3_800_000);

        $this->signInAs(Role::Keuangan);
        $res = $this->getJson('/api/v1/reports/payments/daily?from=2026-10-27&to=2026-10-31')->assertOk();

        $days = collect($res->json('data.days'))->keyBy('date');
        $this->assertSame(7_200_000, $days['2026-10-28']['total_rupiah']);
        $this->assertSame(2, $days['2026-10-28']['count']);
        $this->assertSame(3_800_000, $days['2026-10-29']['total_rupiah']);
        $this->assertSame(3_800_000, $days['2026-10-30']['total_rupiah']);
        $this->assertSame([['provider' => 'simulator', 'count' => 2, 'total_rupiah' => 7_200_000]], $days['2026-10-28']['by_provider']);
        $this->assertSame(14_800_000, $res->json('data.total_rupiah'));
        $this->assertSame(array_sum(array_column($res->json('data.days'), 'total_rupiah')), $res->json('data.total_rupiah'));
    }

    public function test_pembayaran_perlu_rekonsiliasi_tidak_dihitung_sebagai_penerimaan(): void
    {
        $this->pay('2026-10-28T03:00:00Z');
        $this->postWebhook($this->webhookPayload('999900000000000555', 2_000_000, 'UNK', '2026-10-28T04:00:00Z'))->assertOk();

        $this->signInAs(Role::Keuangan);
        $res = $this->getJson('/api/v1/reports/payments/daily?from=2026-10-28&to=2026-10-28')->assertOk();

        $this->assertSame(3_800_000, $res->json('data.total_rupiah'));
        $this->assertSame(['count' => 1, 'total_rupiah' => 2_000_000], $res->json('data.pending_reconciliation'));
    }

    public function test_rentang_tanggal_membatasi_hasil_dan_bawaan_adalah_empat_belas_hari(): void
    {
        $this->pay('2026-10-10T03:00:00Z');
        $this->pay('2026-10-29T03:00:00Z');

        $this->signInAs(Role::Keuangan);
        $this->getJson('/api/v1/reports/payments/daily?from=2026-10-25&to=2026-10-31')->assertOk()->assertJsonPath('data.total_rupiah', 3_800_000);
        // Bawaan: 14 hari sampai hari ini (30 Okt 2026) -> 17-30 Okt; pembayaran 10 Okt tidak ikut.
        $res = $this->getJson('/api/v1/reports/payments/daily')->assertOk();
        $this->assertSame('2026-10-17', $res->json('data.from'));
        $this->assertSame('2026-10-30', $res->json('data.to'));
        $this->assertSame(3_800_000, $res->json('data.total_rupiah'));
        $this->getJson('/api/v1/reports/payments/daily?from=2026/10/01')->assertUnprocessable();
    }

    private function overdue(string $program, int $amount, int $paid = 0, string $due = '2026-10-20', InvoiceStatus $status = InvoiceStatus::BelumBayar): Invoice
    {
        $invoice = $this->makeInvoice($this->makeStudent($this->w[$program]), $this->w['period'], $this->w['ukt'], $amount, ['due_date' => $due, 'status' => $status]);
        $invoice->forceFill(['paid_amount' => $paid])->save();

        return $invoice;
    }

    public function test_tunggakan_per_prodi_menjumlah_sisa_tagihan_jatuh_tempo(): void
    {
        $this->overdue('ti', 3_800_000);
        $this->overdue('ti', 3_800_000, 1_000_000, status: InvoiceStatus::Cicilan);
        $this->overdue('si', 3_400_000);
        // Tidak masuk: belum jatuh tempo, lunas, dibatalkan, jatuh tempo hari ini.
        $this->overdue('ti', 3_800_000, due: '2026-11-02');
        $this->overdue('ti', 3_800_000, 3_800_000, status: InvoiceStatus::Lunas);
        $this->overdue('ti', 3_800_000, status: InvoiceStatus::Dibatalkan);
        $this->overdue('si', 3_400_000, due: '2026-10-30');

        $this->signInAs(Role::Keuangan);
        $res = $this->getJson('/api/v1/reports/arrears')->assertOk();

        $programs = collect($res->json('data.programs'))->keyBy('code');
        $this->assertSame(3_800_000 + 2_800_000, $programs['TI']['outstanding_rupiah']);
        $this->assertSame(2, $programs['TI']['invoices']);
        $this->assertSame(3_400_000, $programs['SI']['outstanding_rupiah']);
        $this->assertSame(10_000_000, $res->json('data.total_rupiah'));
        $this->assertSame(3, $res->json('data.invoices'));
        $this->assertSame('2026-10-30', $res->json('data.as_of'));
    }

    public function test_jumlah_tunggakan_ringkasan_sama_dengan_jumlah_daftar_detail(): void
    {
        foreach ([[3_800_000, 0], [3_800_000, 1_266_666], [3_800_000, 2_533_332]] as [$amount, $paid]) {
            $this->overdue('ti', $amount, $paid, status: $paid > 0 ? InvoiceStatus::Cicilan : InvoiceStatus::BelumBayar);
        }
        $this->overdue('si', 3_400_000);
        $this->overdue('si', 3_400_000, 400_000, status: InvoiceStatus::Cicilan);

        $this->signInAs(Role::Pimpinan);
        $summary = $this->getJson('/api/v1/reports/arrears')->assertOk();

        $detailSum = 0;
        $detailCount = 0;
        foreach ($summary->json('data.programs') as $program) {
            $detail = $this->getJson('/api/v1/reports/arrears/details?per_page=100&study_program_id='.$program['study_program_id'])->assertOk();
            $sum = array_sum(array_column($detail->json('data'), 'remaining'));
            $this->assertSame($program['outstanding_rupiah'], $sum, "Σ detail prodi {$program['code']} = ringkasan");
            $this->assertSame($program['invoices'], $detail->json('meta.total'));
            $detailSum += $sum;
            $detailCount += $detail->json('meta.total');
        }
        $this->assertSame($summary->json('data.total_rupiah'), $detailSum);
        $this->assertSame($summary->json('data.invoices'), $detailCount);
        $all = $this->getJson('/api/v1/reports/arrears/details?per_page=100')->assertOk();
        $this->assertSame($detailSum, array_sum(array_column($all->json('data'), 'remaining')));
    }

    public function test_kaprodi_hanya_melihat_tunggakan_prodinya_di_ringkasan_dan_detail(): void
    {
        $this->overdue('ti', 3_800_000);
        $this->overdue('si', 3_400_000);
        $kaprodi = $this->makeKaprodi($this->w['ti']);

        $this->signInAs(Role::Kaprodi, $kaprodi);
        $res = $this->getJson('/api/v1/reports/arrears')->assertOk();
        $this->assertSame(['TI'], array_column($res->json('data.programs'), 'code'));
        $this->assertSame(3_800_000, $res->json('data.total_rupiah'));
        // Meminta prodi lain tidak membuka data prodi lain.
        $this->getJson('/api/v1/reports/arrears/details?study_program_id='.$this->w['si']->id)->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/reports/arrears/details')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_hak_akses_laporan(): void
    {
        foreach ([Role::Mahasiswa, Role::Dosen, Role::Baak] as $role) {
            $this->signInAs($role);
            $this->getJson('/api/v1/reports/arrears')->assertForbidden();
            $this->getJson('/api/v1/reports/arrears/details')->assertForbidden();
            $this->getJson('/api/v1/reports/payments/daily')->assertForbidden();
        }
        // Kaprodi membaca tunggakan prodinya tetapi bukan penerimaan harian.
        $this->signInAs(Role::Kaprodi);
        $this->getJson('/api/v1/reports/payments/daily')->assertForbidden();
        foreach ([Role::Keuangan, Role::Pimpinan, Role::SuperAdmin] as $role) {
            $this->signInAs($role);
            $this->getJson('/api/v1/reports/payments/daily')->assertOk();
            $this->getJson('/api/v1/reports/arrears')->assertOk();
        }
    }

    public function test_angka_laporan_selalu_integer(): void
    {
        $this->overdue('ti', 3_800_000);
        $this->pay('2026-10-28T03:00:00Z');

        $this->signInAs(Role::Keuangan);
        $arrears = $this->getJson('/api/v1/reports/arrears')->json('data');
        $daily = $this->getJson('/api/v1/reports/payments/daily?from=2026-10-28&to=2026-10-28')->json('data');
        $this->assertIsInt($arrears['total_rupiah']);
        $this->assertIsInt($arrears['programs'][0]['outstanding_rupiah']);
        $this->assertIsInt($daily['total_rupiah']);
        $this->assertIsInt($daily['days'][0]['total_rupiah']);
    }
}
