<?php

namespace Tests\Feature\Support;

use App\Domain\Classes\Models\ClassMeeting;
use App\Domain\Classes\Models\CourseClass;
use App\Domain\Classes\Services\ScheduleConflictDetector;
use App\Domain\Finance\Enums\DispensationStage;
use App\Domain\Finance\Enums\DispensationStatus;
use App\Domain\Finance\Enums\InvoiceStatus;
use App\Domain\Finance\Enums\PaymentStatus;
use App\Domain\Finance\Models\Dispensation;
use App\Domain\Finance\Models\FeeRate;
use App\Domain\Finance\Models\FeeType;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Finance\Models\Payment;
use App\Domain\Finance\Services\FinanceReportService;
use App\Domain\Identity\Models\ActivityLog;
use App\Domain\People\Models\Student;
use Database\Seeders\DemoSeeder;
use Tests\TestCase;

/** Seeder demo Sesi 2: kelas berjadwal tanpa bentrok, tarif, tagihan satu angkatan, pembayaran simulasi, dispensasi. */
class DemoSeederFinanceTest extends TestCase
{
    private function seedDemo(): void
    {
        config(['demo.password' => 'sandi-demo-khusus-test-1']);
        $this->seed(DemoSeeder::class);
    }

    public function test_kelas_paralel_berjadwal_dan_tidak_ada_satu_pun_bentrok(): void
    {
        $this->seedDemo();

        $this->assertGreaterThan(40, CourseClass::query()->count());
        $this->assertSame(CourseClass::query()->count(), CourseClass::query()->whereHas('meetings')->count(), 'setiap kelas punya jadwal');
        $this->assertSame(CourseClass::query()->count(), CourseClass::query()->whereHas('lecturers')->count());
        // Kelas paralel A dan B pada semester awal.
        $this->assertGreaterThan(0, CourseClass::query()->where('section', 'B')->count());

        // Periksa ulang SEMUA pasangan pertemuan: ruang atau dosen sama + irisan waktu = bentrok.
        $meetings = ClassMeeting::query()->with('courseClass.lecturers:id')->get();
        $conflicts = 0;
        foreach ($meetings as $i => $a) {
            foreach ($meetings->slice($i + 1) as $b) {
                if ($a->day !== $b->day || $a->courseClass->academic_period_id !== $b->courseClass->academic_period_id) {
                    continue;
                }
                if (! ScheduleConflictDetector::overlaps($a->starts_at, $a->ends_at, $b->starts_at, $b->ends_at)) {
                    continue;
                }
                $sameRoom = $a->room_id === $b->room_id;
                $sameLecturer = $a->courseClass->lecturers->pluck('id')->intersect($b->courseClass->lecturers->pluck('id'))->isNotEmpty();
                $conflicts += ($sameRoom || $sameLecturer) ? 1 : 0;
            }
        }
        $this->assertSame(0, $conflicts);
    }

    public function test_tarif_dan_pemilihan_tarif_per_angkatan_dan_golongan(): void
    {
        $this->seedDemo();

        $this->assertSame(['PRAK', 'UKT'], FeeType::query()->orderBy('code')->pluck('code')->all());
        $this->assertSame(4, FeeRate::query()->count());
        $ukt = FeeType::query()->where('code', 'UKT')->firstOrFail();
        $amount = fn (Student $s) => Invoice::query()->where('student_id', $s->id)->where('fee_type_id', $ukt->id)->value('amount');

        $g2 = Student::query()->where('ukt_group', 'G2')->firstOrFail();
        $this->assertSame(2_900_000, $amount($g2));
        $ti2025 = Student::query()->where('cohort', 2025)->whereHas('studyProgram', fn ($q) => $q->where('code', 'TI'))->whereNull('ukt_group')->firstOrFail();
        $this->assertSame(4_200_000, $amount($ti2025));
        $si = Student::query()->whereHas('studyProgram', fn ($q) => $q->where('code', 'SI'))->firstOrFail();
        $this->assertSame(3_400_000, $amount($si));
    }

    public function test_tagihan_ukt_satu_angkatan_penuh_untuk_373_mahasiswa_dan_setiap_mahasiswa_tepat_satu(): void
    {
        $this->seedDemo();
        $ukt = FeeType::query()->where('code', 'UKT')->firstOrFail();

        $this->assertSame(373, Invoice::query()->where('fee_type_id', $ukt->id)->count());
        $this->assertSame(373, Invoice::query()->where('fee_type_id', $ukt->id)->distinct('student_id')->count('student_id'));
        $this->assertSame(0, Invoice::query()->whereColumn('paid_amount', '>', 'amount')->count());
        // Tambahan praktikum (sudah lewat jatuh tempo) untuk laporan tunggakan.
        $this->assertSame(12, Invoice::query()->where('fee_type_id', FeeType::query()->where('code', 'PRAK')->value('id'))->count());
    }

    public function test_sebagian_lunas_sebagian_menunggu_dan_andi_lunas(): void
    {
        $this->seedDemo();

        $lunas = Invoice::query()->where('status', InvoiceStatus::Lunas->value)->count();
        $this->assertGreaterThan(200, $lunas);
        $this->assertLessThan(373, $lunas);
        $this->assertGreaterThan(0, Invoice::query()->where('status', InvoiceStatus::MenungguPembayaran->value)->count());
        $this->assertGreaterThan(0, Invoice::query()->where('status', InvoiceStatus::Cicilan->value)->count());
        $this->assertGreaterThan(0, Invoice::query()->where('status', InvoiceStatus::BelumBayar->value)->count());

        $andi = Student::query()->where('nim', '2311102045')->firstOrFail();
        $this->assertSame(InvoiceStatus::Lunas, Invoice::query()->where('student_id', $andi->id)->whereHas('feeType', fn ($q) => $q->where('code', 'UKT'))->firstOrFail()->status);
    }

    public function test_paid_amount_konsisten_dengan_pembayaran_teralokasi_untuk_seluruh_tagihan(): void
    {
        $this->seedDemo();

        $applied = Payment::query()->whereIn('status', [PaymentStatus::Diterima->value, PaymentStatus::Dicocokkan->value])
            ->selectRaw('invoice_id, SUM(amount) AS total')->groupBy('invoice_id')->pluck('total', 'invoice_id');
        foreach (Invoice::query()->get() as $invoice) {
            $this->assertSame((int) ($applied[$invoice->id] ?? 0), $invoice->paid_amount, "paid_amount tagihan {$invoice->id} = Σ pembayaran teralokasi");
            if ($invoice->status === InvoiceStatus::Lunas) {
                $this->assertSame($invoice->amount, $invoice->paid_amount);
            }
        }
    }

    public function test_satu_pembayaran_perlu_rekonsiliasi_dan_dispensasi_di_tiap_tahap(): void
    {
        $this->seedDemo();

        $pending = Payment::query()->where('status', PaymentStatus::PerluRekonsiliasi->value)->get();
        $this->assertCount(1, $pending);
        $this->assertNull($pending[0]->invoice_id);

        $this->assertSame(3, Dispensation::query()->count());
        $this->assertSame(1, Dispensation::query()->where('status', DispensationStatus::Diproses->value)->where('stage', DispensationStage::Kaprodi->value)->count());
        $this->assertSame(1, Dispensation::query()->where('status', DispensationStatus::Diproses->value)->where('stage', DispensationStage::Keuangan->value)->count());
        $this->assertSame(1, Dispensation::query()->where('status', DispensationStatus::Ditolak->value)->count());
    }

    public function test_laporan_tunggakan_demo_menjumlah_sama_dengan_detail(): void
    {
        $this->seedDemo();
        $reports = app(FinanceReportService::class);

        $summary = $reports->arrears();
        $detail = $reports->arrearsDetailQuery(null, null)->get()->sum(fn (Invoice $i) => $i->remaining());

        $this->assertGreaterThan(0, $summary['total_rupiah']);
        $this->assertSame($summary['total_rupiah'], $detail);
        $this->assertSame($summary['invoices'], $reports->arrearsDetailQuery(null, null)->count());
    }

    public function test_seeder_menulis_audit_dan_tidak_menyisakan_token_atau_nomor_va_di_audit(): void
    {
        $this->seedDemo();

        $this->assertSame(0, \DB::table('personal_access_tokens')->where('name', 'seed-demo')->count(), 'token seeder dibersihkan');
        $this->assertGreaterThan(0, ActivityLog::query()->where('action', 'classes.created')->count());
        $this->assertGreaterThan(0, ActivityLog::query()->where('action', 'payments.received')->count());
        $this->assertSame(1, ActivityLog::query()->where('action', 'invoices.generated')->count());
        $vas = \DB::table('virtual_accounts')->pluck('number')->take(25)->all();
        $audit = ActivityLog::query()->whereIn('action', ['va.created', 'payments.received', 'payments.simulated'])->get()->map(fn ($l) => json_encode($l->properties))->implode('|');
        foreach ($vas as $va) {
            $this->assertStringNotContainsString($va, $audit);
        }
    }
}
