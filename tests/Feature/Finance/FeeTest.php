<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Models\FeeRate;
use App\Domain\Finance\Models\FeeType;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\ActivityLog;
use Tests\Support\BuildsFinanceWorld;
use Tests\TestCase;

/** Jenis biaya dan tarif (rules/07 §1): rupiah integer, snapshot, hak akses. */
class FeeTest extends TestCase
{
    use BuildsFinanceWorld;

    public function test_keuangan_membuat_dan_mengubah_jenis_biaya(): void
    {
        $this->signInAs(Role::Keuangan);

        $id = $this->postJson('/api/v1/fee-types', ['code' => 'PRAK', 'name' => 'Biaya Praktikum'])
            ->assertCreated()->assertJsonPath('data.code', 'PRAK')->assertJsonPath('data.is_active', true)->json('data.id');
        $this->putJson("/api/v1/fee-types/{$id}", ['name' => 'Praktikum Lab', 'is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
        $this->postJson('/api/v1/fee-types', ['code' => 'PRAK', 'name' => 'Lain'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->putJson("/api/v1/fee-types/{$id}", ['code' => 'LAIN'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->postJson('/api/v1/fee-types', ['code' => 'bad code', 'name' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->getJson('/api/v1/fee-types')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_tarif_dibuat_per_prodi_angkatan_dan_golongan_dan_kembar_ditolak(): void
    {
        $w = $this->financeWorld();
        $this->signInAs(Role::Keuangan);

        $base = ['fee_type_id' => $w['ukt']->id, 'study_program_id' => $w['ti']->id];
        $this->postJson('/api/v1/fee-rates', $base + ['cohort' => 2025, 'amount' => 4_200_000])->assertCreated()
            ->assertJsonPath('data.cohort', 2025)->assertJsonPath('data.ukt_group', null)->assertJsonPath('data.amount', 4_200_000);
        $this->postJson('/api/v1/fee-rates', $base + ['ukt_group' => 'G2', 'amount' => 2_900_000])->assertCreated()->assertJsonPath('data.ukt_group', 'G2');
        // Kombinasi sama (umum prodi sudah dibuat financeWorld).
        $this->postJson('/api/v1/fee-rates', $base + ['amount' => 1])->assertUnprocessable()->assertJsonValidationErrors('study_program_id');
        $this->postJson('/api/v1/fee-rates', $base + ['cohort' => 2025, 'amount' => 1])->assertUnprocessable();
    }

    public function test_tarif_harus_integer_rupiah_tanpa_desimal_dan_tidak_negatif(): void
    {
        $w = $this->financeWorld();
        $this->signInAs(Role::Keuangan);
        $base = ['fee_type_id' => $w['ukt']->id, 'study_program_id' => $w['ti']->id, 'cohort' => 2024];

        $this->postJson('/api/v1/fee-rates', $base + ['amount' => 1500.5])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->postJson('/api/v1/fee-rates', $base + ['amount' => '1.500.000'])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->postJson('/api/v1/fee-rates', $base + ['amount' => -1])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->postJson('/api/v1/fee-rates', $base + ['amount' => 0])->assertCreated()->assertJsonPath('data.amount', 0);
        $this->assertDatabaseCount('fee_rates', 3);
    }

    public function test_mengubah_tarif_tidak_mengubah_tagihan_yang_sudah_digenerate(): void
    {
        $w = $this->financeWorld();
        $student = $this->makeStudent($w['ti']);
        $this->signInAs(Role::Keuangan);

        $this->postJson('/api/v1/invoices/generate', ['academic_period_id' => $w['period']->id, 'fee_type_id' => $w['ukt']->id, 'due_date' => '2026-11-02'])->assertStatus(202);
        $invoice = Invoice::query()->where('student_id', $student->id)->firstOrFail();
        $this->assertSame(3_800_000, $invoice->amount);

        $rate = FeeRate::query()->where('study_program_id', $w['ti']->id)->firstOrFail();
        $this->putJson("/api/v1/fee-rates/{$rate->id}", ['amount' => 9_000_000])->assertOk()->assertJsonPath('data.amount', 9_000_000);

        $this->assertSame(3_800_000, $invoice->refresh()->amount, 'tagihan memakai snapshot, bukan tarif terbaru');
        $log = ActivityLog::query()->where('action', 'fees.rate_updated')->firstOrFail();
        $this->assertSame(3_800_000, $log->properties['before']['amount']);
        $this->assertSame(9_000_000, $log->properties['after']['amount']);
    }

    public function test_hanya_keuangan_dan_super_admin_mengubah_tarif_dan_jenis_biaya(): void
    {
        $w = $this->financeWorld();
        $rate = FeeRate::query()->firstOrFail();

        foreach ([Role::Mahasiswa, Role::Dosen, Role::Baak, Role::Kaprodi, Role::Pimpinan] as $role) {
            $this->signInAs($role);
            $this->postJson('/api/v1/fee-types', ['code' => 'XX', 'name' => 'x'])->assertForbidden();
            $this->putJson("/api/v1/fee-types/{$w['ukt']->id}", ['name' => 'x'])->assertForbidden();
            $this->postJson('/api/v1/fee-rates', ['fee_type_id' => $w['ukt']->id, 'study_program_id' => $w['ti']->id, 'cohort' => 2024, 'amount' => 1])->assertForbidden();
            $this->putJson("/api/v1/fee-rates/{$rate->id}", ['amount' => 1])->assertForbidden();
        }
        $this->assertSame(3_800_000, $rate->refresh()->amount);
        $this->signInAs(Role::SuperAdmin);
        $this->putJson("/api/v1/fee-rates/{$rate->id}", ['amount' => 3_900_000])->assertOk();
    }

    public function test_membaca_tarif_dibatasi_ke_staf_dan_mahasiswa_ditolak(): void
    {
        $this->financeWorld();
        foreach ([Role::Keuangan, Role::Baak, Role::Kaprodi, Role::Pimpinan, Role::SuperAdmin] as $role) {
            $this->signInAs($role);
            $this->getJson('/api/v1/fee-types')->assertOk();
            $this->getJson('/api/v1/fee-rates')->assertOk();
        }
        foreach ([Role::Mahasiswa, Role::Dosen] as $role) {
            $this->signInAs($role);
            $this->getJson('/api/v1/fee-types')->assertForbidden();
            $this->getJson('/api/v1/fee-rates')->assertForbidden();
        }
    }

    public function test_golongan_ukt_mahasiswa_diatur_keuangan_dan_dicatat(): void
    {
        $w = $this->financeWorld();
        $student = $this->makeStudent($w['ti']);

        $this->signInAs(Role::Keuangan);
        $this->putJson("/api/v1/students/{$student->id}/ukt-group", ['ukt_group' => 'G2'])->assertOk()->assertJsonPath('data.ukt_group', 'G2');
        $this->putJson("/api/v1/students/{$student->id}/ukt-group", ['ukt_group' => null])->assertOk()->assertJsonPath('data.ukt_group', null);
        $this->putJson("/api/v1/students/{$student->id}/ukt-group", ['ukt_group' => 'tidak boleh spasi'])->assertUnprocessable();
        $this->assertSame(2, ActivityLog::query()->where('action', 'fees.student_group_set')->count());

        $this->signInAs(Role::Baak);
        $this->putJson("/api/v1/students/{$student->id}/ukt-group", ['ukt_group' => 'G1'])->assertForbidden();
        $this->signInAs(Role::Mahasiswa);
        $this->putJson("/api/v1/students/{$student->id}/ukt-group", ['ukt_group' => 'G1'])->assertForbidden();
    }

    public function test_jenis_biaya_dan_tarif_tidak_punya_rute_hapus(): void
    {
        $w = $this->financeWorld();
        $this->signInAs(Role::SuperAdmin);

        $this->deleteJson("/api/v1/fee-types/{$w['ukt']->id}")->assertStatus(405);
        $this->deleteJson('/api/v1/fee-rates/'.FeeRate::query()->value('id'))->assertStatus(405);
        $this->assertSame(1, FeeType::query()->count());
    }
}
