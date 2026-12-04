<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Enums\InvoiceStatus;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\RoleAssignment;
use Tests\Support\BuildsFinanceWorld;
use Tests\TestCase;

/** Lingkup data tagihan di query (IDOR, rules/12): mahasiswa lain tidak melihat tagihan orang. */
class InvoiceAccessTest extends TestCase
{
    use BuildsFinanceWorld;

    private array $w;

    protected function setUp(): void
    {
        parent::setUp();
        $this->w = $this->financeWorld();
    }

    public function test_mahasiswa_hanya_melihat_tagihannya_sendiri_dan_tagihan_orang_lain_403(): void
    {
        $me = $this->makeStudent($this->w['ti']);
        $mine = $this->makeInvoice($me, $this->w['period'], $this->w['ukt']);
        $theirs = $this->makeInvoice($this->makeStudent($this->w['ti']), $this->w['period'], $this->w['ukt']);

        $this->signInAsStudent($me);
        $list = $this->getJson('/api/v1/invoices')->assertOk();
        $this->assertSame([$mine->id], array_column($list->json('data'), 'id'));
        $this->assertSame(1, $list->json('meta.total'));
        $this->getJson("/api/v1/invoices/{$mine->id}")->assertOk()->assertJsonPath('data.id', $mine->id);
        $this->getJson("/api/v1/invoices/{$theirs->id}")->assertForbidden();
        // Menyaring ke mahasiswa lain tidak membuka datanya.
        $this->getJson("/api/v1/invoices?student_id={$theirs->student_id}")->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_keuangan_pimpinan_dan_super_admin_melihat_semua_dan_dapat_menyaring(): void
    {
        $a = $this->makeInvoice($this->makeStudent($this->w['ti'], ['nim' => '2311102001', 'name' => 'Andi Pratama']), $this->w['period'], $this->w['ukt']);
        $b = $this->makeInvoice($this->makeStudent($this->w['si'], ['nim' => '2311101002', 'name' => 'Budi Santoso']), $this->w['period'], $this->w['ukt'], 3_400_000, ['status' => InvoiceStatus::Lunas]);

        foreach ([Role::Keuangan, Role::Pimpinan, Role::SuperAdmin] as $role) {
            $this->signInAs($role);
            $this->getJson('/api/v1/invoices')->assertOk()->assertJsonPath('meta.total', 2);
        }
        $this->signInAs(Role::Keuangan);
        $this->getJson('/api/v1/invoices?q=Andi')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $a->id);
        $this->getJson('/api/v1/invoices?q=2311101')->assertOk()->assertJsonPath('data.0.id', $b->id);
        $this->getJson('/api/v1/invoices?status=lunas')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson("/api/v1/invoices?study_program_id={$this->w['ti']->id}")->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/invoices?per_page=1')->assertOk()->assertJsonPath('meta.per_page', 1)->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/invoices?per_page=500')->assertOk()->assertJsonPath('meta.per_page', 100);
    }

    public function test_tampilan_tagihan_memuat_status_turunan_lewat_jatuh_tempo_dan_sisa(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt'], 3_800_000, ['due_date' => '2026-10-20', 'status' => InvoiceStatus::Cicilan]);
        $invoice->forceFill(['paid_amount' => 1_000_000])->save();

        $this->signInAs(Role::Keuangan);
        $this->getJson("/api/v1/invoices/{$invoice->id}")->assertOk()
            ->assertJsonPath('data.is_overdue', true)->assertJsonPath('data.remaining', 2_800_000)->assertJsonPath('data.status.label', 'Cicilan')
            ->assertJsonPath('data.status.color', 'amber')->assertJsonPath('data.paid_amount', 1_000_000);
        $this->getJson('/api/v1/invoices?overdue=1')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_kaprodi_hanya_melihat_tagihan_mahasiswa_prodinya(): void
    {
        $ti = $this->makeInvoice($this->makeStudent($this->w['ti']), $this->w['period'], $this->w['ukt']);
        $si = $this->makeInvoice($this->makeStudent($this->w['si']), $this->w['period'], $this->w['ukt']);
        $kaprodi = $this->makeKaprodi($this->w['ti']);

        $this->signInAs(Role::Kaprodi, $kaprodi);
        $this->getJson('/api/v1/invoices')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $ti->id);
        $this->getJson("/api/v1/invoices/{$ti->id}")->assertOk();
        $this->getJson("/api/v1/invoices/{$si->id}")->assertForbidden();
    }

    public function test_baak_dan_dosen_tidak_membaca_tagihan_sama_sekali(): void
    {
        $invoice = $this->makeInvoice($this->makeStudent($this->w['ti']), $this->w['period'], $this->w['ukt']);

        foreach ([Role::Baak, Role::Dosen] as $role) {
            $this->signInAs($role);
            $this->getJson('/api/v1/invoices')->assertForbidden();
            $this->getJson("/api/v1/invoices/{$invoice->id}")->assertForbidden();
        }
    }

    public function test_peran_aktif_menentukan_akses_pada_akun_multi_peran(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $mine = $this->makeInvoice($student, $this->w['period'], $this->w['ukt']);
        $theirs = $this->makeInvoice($this->makeStudent($this->w['ti']), $this->w['period'], $this->w['ukt']);
        $user = $student->user;
        RoleAssignment::create(['user_id' => $user->id, 'role' => Role::Keuangan->value]);

        $this->useToken($user, Role::Keuangan);
        $this->getJson('/api/v1/invoices')->assertOk()->assertJsonPath('meta.total', 2);
        // Ganti ke peran mahasiswa: hak keuangan tidak ikut terbawa.
        $this->useToken($user, Role::Mahasiswa);
        $this->getJson('/api/v1/invoices')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $mine->id);
        $this->getJson("/api/v1/invoices/{$theirs->id}")->assertForbidden();
        $this->postJson('/api/v1/invoices/generate', ['academic_period_id' => $this->w['period']->id, 'fee_type_id' => $this->w['ukt']->id, 'due_date' => '2026-11-02'])->assertForbidden();
    }

    public function test_tagihan_memuat_va_aktif_dan_rencana_cicilan_untuk_pemilik(): void
    {
        $student = $this->makeStudent($this->w['ti']);
        $invoice = $this->makeInvoice($student, $this->w['period'], $this->w['ukt']);
        $number = $this->issueVa($student, $invoice);
        $this->signInAs(Role::Keuangan);
        $this->postJson("/api/v1/invoices/{$invoice->id}/installment-plan", ['terms' => 2, 'first_due_date' => '2026-11-02'])->assertCreated();

        $this->signInAsStudent($student);
        $res = $this->getJson("/api/v1/invoices/{$invoice->id}")->assertOk();
        $this->assertSame($number, $res->json('data.virtual_account.number'));
        $this->assertCount(2, $res->json('data.installments'));
    }

    public function test_tanpa_token_ditolak_401(): void
    {
        $this->getJson('/api/v1/invoices')->assertUnauthorized();
        $this->postJson('/api/v1/invoices/generate', [])->assertUnauthorized();
        $this->getJson('/api/v1/reports/arrears')->assertUnauthorized();
        $this->getJson('/api/v1/notifications')->assertUnauthorized();
    }
}
