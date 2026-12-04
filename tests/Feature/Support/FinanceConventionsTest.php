<?php

namespace Tests\Feature\Support;

use App\Domain\Finance\Enums\InvoiceStatus;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Finance\Services\InvoiceStateMachine;
use App\Support\Conflict;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Konvensi integritas Sesi 2 (rules/04, rules/07): uang integer, UNIQUE di DB, tanpa cascade, status lewat state machine. */
class FinanceConventionsTest extends TestCase
{
    public function test_semua_kolom_uang_bertipe_integer(): void
    {
        $money = [
            'fee_rates' => ['amount'], 'invoices' => ['amount', 'paid_amount'], 'installments' => ['amount', 'paid_amount'], 'payments' => ['amount'],
        ];
        foreach ($money as $table => $columns) {
            $types = collect(Schema::getColumns($table))->pluck('type_name', 'name');
            foreach ($columns as $column) {
                $this->assertContains($types[$column], ['integer', 'bigint', 'int'], "{$table}.{$column} harus integer, bukan {$types[$column]}");
            }
        }
    }

    public function test_tidak_ada_float_round_atau_floatval_untuk_uang_di_kode_keuangan(): void
    {
        foreach (File::allFiles(app_path('Domain/Finance')) as $file) {
            $code = file_get_contents($file->getPathname());
            $this->assertDoesNotMatchRegularExpression('/\(float\)|floatval\(|\bround\(|\bnumber_format\(/', $code, $file->getFilename().' memakai float/pembulatan untuk uang');
        }
    }

    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function uniqueIndexes(): array
    {
        return [
            'tagihan satu per mahasiswa-periode-jenis' => ['invoices', ['student_id', 'academic_period_id', 'fee_type_id']],
            'pembayaran satu per referensi penyedia' => ['payments', ['provider', 'provider_ref']],
            'nomor VA unik global' => ['virtual_accounts', ['number']],
            'satu VA aktif per tagihan' => ['virtual_accounts', ['active_invoice_id']],
            'tarif unik per lingkup' => ['fee_rates', ['fee_type_id', 'study_program_id', 'cohort', 'ukt_group']],
            'satu rencana cicilan per tagihan' => ['installment_plans', ['invoice_id']],
            'urutan termin unik' => ['installments', ['installment_plan_id', 'seq']],
            'satu keputusan per tahap dispensasi' => ['dispensation_decisions', ['dispensation_id', 'stage']],
            'kelas paralel unik' => ['classes', ['academic_period_id', 'course_id', 'section']],
            'dosen satu kali per kelas' => ['class_lecturers', ['class_id', 'lecturer_id']],
            'kode jenis biaya unik' => ['fee_types', ['code']],
        ];
    }

    /** @param  list<string>  $columns */
    #[DataProvider('uniqueIndexes')]
    public function test_batas_keunikan_ditegakkan_database(string $table, array $columns): void
    {
        $found = false;
        foreach (DB::select("PRAGMA index_list('{$table}')") as $index) {
            if (! $index->unique) {
                continue;
            }
            $cols = collect(DB::select("PRAGMA index_info('{$index->name}')"))->pluck('name')->all();
            if ($cols === $columns) {
                $found = true;
            }
        }
        $this->assertTrue($found, "{$table}(".implode(', ', $columns).') harus UNIQUE di database');
    }

    public function test_tabel_keuangan_dan_kelas_tidak_memakai_hapus_beruntun(): void
    {
        $tables = ['classes', 'class_lecturers', 'class_meetings', 'fee_types', 'fee_rates', 'invoices', 'virtual_accounts', 'payments',
            'installment_plans', 'installments', 'dispensations', 'dispensation_decisions', 'invoice_generation_runs', 'notifications'];
        foreach ($tables as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
            foreach (DB::select("PRAGMA foreign_key_list('{$table}')") as $fk) {
                $this->assertNotSame('CASCADE', $fk->on_delete, "{$table}.{$fk->from} memakai ON DELETE CASCADE");
            }
        }
    }

    public function test_indeks_wajib_rules_04_ada(): void
    {
        $has = function (string $table, array $columns): bool {
            foreach (DB::select("PRAGMA index_list('{$table}')") as $index) {
                if (collect(DB::select("PRAGMA index_info('{$index->name}')"))->pluck('name')->all() === $columns) {
                    return true;
                }
            }

            return false;
        };
        $this->assertTrue($has('invoices', ['academic_period_id', 'status']));
        $this->assertTrue($has('payments', ['invoice_id']));
        $this->assertTrue($has('virtual_accounts', ['number']));
        $this->assertTrue($has('classes', ['academic_period_id', 'study_program_id']));
        $this->assertTrue($has('class_meetings', ['room_id', 'day', 'starts_at']));
        $this->assertTrue($has('notifications', ['user_id', 'read_at']));
    }

    /** @return array<string, array{0: string, 1: string, 2: bool}> */
    public static function transitions(): array
    {
        return [
            'belum -> menunggu (VA terbit)' => ['belum_bayar', 'menunggu_pembayaran', true],
            'belum -> dibatalkan' => ['belum_bayar', 'dibatalkan', true],
            'menunggu -> lunas' => ['menunggu_pembayaran', 'lunas', true],
            'menunggu -> cicilan' => ['menunggu_pembayaran', 'cicilan', true],
            'menunggu -> belum (VA kedaluwarsa)' => ['menunggu_pembayaran', 'belum_bayar', true],
            'menunggu -> dibatalkan' => ['menunggu_pembayaran', 'dibatalkan', true],
            'cicilan -> lunas' => ['cicilan', 'lunas', true],
            'cicilan -> dibatalkan' => ['cicilan', 'dibatalkan', false],
            'cicilan -> belum' => ['cicilan', 'belum_bayar', false],
            'lunas -> apa pun' => ['lunas', 'belum_bayar', false],
            'lunas -> dibatalkan' => ['lunas', 'dibatalkan', false],
            'lunas -> menunggu' => ['lunas', 'menunggu_pembayaran', false],
            'dibatalkan -> belum' => ['dibatalkan', 'belum_bayar', false],
            'dibatalkan -> lunas' => ['dibatalkan', 'lunas', false],
            'status sama = tanpa perubahan' => ['lunas', 'lunas', true],
        ];
    }

    #[DataProvider('transitions')]
    public function test_transisi_status_tagihan(string $from, string $to, bool $allowed): void
    {
        $this->assertSame($allowed, InvoiceStateMachine::can(InvoiceStatus::from($from), InvoiceStatus::from($to)));

        $invoice = new Invoice(['status' => InvoiceStatus::from($from)]);
        if (! $allowed) {
            $this->expectException(Conflict::class);
        }
        (new InvoiceStateMachine)->apply($invoice, InvoiceStatus::from($to));
        $this->assertSame($to, $invoice->status->value);
    }

    public function test_kode_keuangan_tidak_menetapkan_status_tagihan_langsung_selain_state_machine(): void
    {
        foreach (File::allFiles(app_path('Domain/Finance')) as $file) {
            if ($file->getFilename() === 'InvoiceStateMachine.php') {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression('/->status\s*=\s*InvoiceStatus::/', file_get_contents($file->getPathname()), $file->getFilename().' mengubah status tagihan tanpa InvoiceStateMachine');
        }
    }
}
