<?php

namespace Database\Seeders\Demo;

use App\Domain\Academic\Models\AcademicPeriod;
use App\Domain\Academic\Models\Room;
use App\Domain\Academic\Models\StudyProgram;
use App\Domain\Classes\Services\ClassService;
use App\Domain\Curriculum\Models\Course;
use App\Domain\Finance\Enums\Decision;
use App\Domain\Finance\Enums\InvoiceStatus;
use App\Domain\Finance\Models\FeeType;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Finance\Services\DispensationService;
use App\Domain\Finance\Services\FeeService;
use App\Domain\Finance\Services\InstallmentService;
use App\Domain\Finance\Services\InvoiceGenerator;
use App\Domain\Finance\Services\InvoiceService;
use App\Domain\Finance\Services\PaymentIngestor;
use App\Domain\Finance\Services\Providers\ParsedPayment;
use App\Domain\Finance\Services\Providers\ProviderRegistry;
use App\Domain\Finance\Services\SimulatorPaymentService;
use App\Domain\Finance\Services\VirtualAccountService;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;
use App\Domain\People\Models\Lecturer;
use App\Domain\People\Models\Student;
use App\Support\Clock;
use App\Support\RuleViolation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Sesi 2: kelas paralel TI/SI berjadwal tanpa bentrok, jenis biaya + tarif, tagihan UKT satu angkatan penuh
 * (digenerate lewat service yang sama dengan API), sebagian lunas lewat jalur webhook simulator, sebagian menunggu,
 * cicilan, dispensasi bertingkat, dan satu pembayaran yang perlu rekonsiliasi. Semua angka CONTOH (verifikasi).
 * Dijalankan oleh DemoSeeder; tidak berjalan di produksi (DemoSeeder yang menjaga).
 */
class DemoClassesAndFinance
{
    private const SLOTS = [['07:30', '10:00'], ['10:00', '12:30'], ['13:00', '15:30'], ['15:30', '18:00']];

    private const TUITION_DUE = '2026-11-02';

    public function __construct(private readonly ?Command $command = null) {}

    public function run(): void
    {
        $period = AcademicPeriod::query()->where('code', '20261')->firstOrFail();
        $baak = User::query()->where('username', 'sri')->firstOrFail();
        $finance = User::query()->where('username', 'hendra')->firstOrFail();

        $classes = $this->classes($period, $baak);
        $this->fees($finance);
        $this->invoices($period, $finance);

        DB::table('personal_access_tokens')->where('name', 'seed-demo')->delete();
        $this->command?->info("Sesi 2 demo: {$classes} kelas paralel berjadwal, tarif UKT, tagihan UKT angkatan, pembayaran simulasi, dispensasi.");
    }

    private function classes(AcademicPeriod $period, User $actor): int
    {
        $service = app(ClassService::class);
        $rooms = Room::query()->where('is_active', true)->orderBy('id')->get();
        $count = 0;
        $n = 0;

        foreach (StudyProgram::query()->orderBy('code')->get() as $program) {
            $lecturers = Lecturer::query()->where('study_program_id', $program->id)->orderBy('id')->pluck('id')->all();
            $courses = Course::query()->whereHas('curriculum', fn ($q) => $q->where('study_program_id', $program->id)->where('is_active', true))
                ->where('is_active', true)->whereIn('semester', [1, 3, 5, 7])->orderBy('semester')->orderBy('code')->get();

            foreach ($courses as $course) {
                // Semester awal punya dua seksi paralel (A dan B).
                $sections = $course->semester <= 3 ? ['A', 'B'] : ['A'];
                foreach ($sections as $section) {
                    $lecturer = $lecturers[$n % count($lecturers)];
                    $placed = false;
                    for ($try = 0; $try < 400 && ! $placed; $try++) {
                        $day = 1 + (($n + intdiv($try, 4)) % 5);
                        [$start, $end] = self::SLOTS[($n + $try) % 4];
                        $room = $rooms[($n * 3 + intdiv($try, 5)) % $rooms->count()];
                        try {
                            $service->create([
                                'academic_period_id' => $period->id, 'course_id' => $course->id, 'section' => $section,
                                'capacity' => min(40, $room->capacity), 'lecturer_ids' => [$lecturer],
                                'meetings' => [['day' => $day, 'starts_at' => $start, 'ends_at' => $end, 'room_id' => $room->id]],
                            ], $actor);
                            $placed = true;
                            $count++;
                        } catch (RuleViolation) {
                            // bentrok: coba kombinasi hari/jam/ruang berikutnya
                        }
                    }
                    $n++;
                }
            }
        }

        return $count;
    }

    private function fees(User $finance): void
    {
        $fees = app(FeeService::class);
        $ukt = $fees->createType(['code' => 'UKT', 'name' => 'UKT'], $finance);
        $fees->createType(['code' => 'PRAK', 'name' => 'Biaya Praktikum'], $finance);

        $ti = StudyProgram::query()->where('code', 'TI')->firstOrFail();
        $si = StudyProgram::query()->where('code', 'SI')->firstOrFail();
        // Contoh tarif (bukan tarif kampus mana pun): umum per prodi, penyesuaian angkatan 2025, dan golongan G2.
        $fees->createRate(['fee_type_id' => $ukt->id, 'study_program_id' => $ti->id, 'amount' => 3_800_000], $finance);
        $fees->createRate(['fee_type_id' => $ukt->id, 'study_program_id' => $ti->id, 'cohort' => 2025, 'amount' => 4_200_000], $finance);
        $fees->createRate(['fee_type_id' => $ukt->id, 'study_program_id' => $ti->id, 'ukt_group' => 'G2', 'amount' => 2_900_000], $finance);
        $fees->createRate(['fee_type_id' => $ukt->id, 'study_program_id' => $si->id, 'amount' => 3_400_000], $finance);

        // Beberapa mahasiswa TI bergolongan G2 (tarif lebih rendah) agar pemilihan tarif terlihat.
        Student::query()->where('study_program_id', $ti->id)->orderBy('id')->get()
            ->filter(fn (Student $s, int $i) => $i % 25 === 0)
            ->each(fn (Student $s) => $fees->setStudentGroup($s, 'G2', $finance));
    }

    private function invoices(AcademicPeriod $period, User $finance): void
    {
        $ukt = FeeType::query()->where('code', 'UKT')->firstOrFail();
        $generator = app(InvoiceGenerator::class);
        $run = $generator->createRun(['academic_period_id' => $period->id, 'fee_type_id' => $ukt->id, 'due_date' => self::TUITION_DUE], $finance);
        $generator->process($run->id);

        // Tagihan tambahan yang SUDAH lewat jatuh tempo: bahan laporan tunggakan.
        $prak = FeeType::query()->where('code', 'PRAK')->firstOrFail();
        $late = Student::query()->where('cohort', 2023)->orderBy('id')->limit(12)->pluck('id')->all();
        app(InvoiceService::class)->createExtra([
            'student_ids' => $late, 'fee_type_id' => $prak->id, 'amount' => 450_000, 'due_date' => '2026-10-20',
            'reason' => 'Biaya praktikum semester berjalan', 'academic_period_id' => $period->id,
        ], $finance);

        $simulator = app(SimulatorPaymentService::class);
        if (! $simulator->enabled()) {
            $this->command?->warn('Penyedia pembayaran bukan simulator: pembayaran demo dilewati.');

            return;
        }

        $vas = app(VirtualAccountService::class);
        $plans = app(InstallmentService::class);
        $students = Student::query()->with('user')->orderBy('id')->get();
        $paid = 0;

        foreach ($students as $i => $student) {
            $invoice = Invoice::query()->where('student_id', $student->id)->where('fee_type_id', $ukt->id)->first();
            if ($invoice === null || $student->user === null) {
                continue;
            }
            $bucket = $i % 100;
            $isAndi = $student->nim === '2311102045';

            if ($isAndi || $bucket < 65) {            // lunas lewat VA + webhook simulator
                $vas->issue($invoice, $student->user);
                $simulator->pay($invoice, null, $finance);
                $paid++;
            } elseif ($bucket < 80) {                 // VA terbit, menunggu pembayaran
                $vas->issue($invoice, $student->user);
            } elseif ($bucket < 83) {                 // cicilan 3 termin, termin pertama sudah dibayar
                $plans->create($invoice, ['terms' => 3, 'first_due_date' => self::TUITION_DUE, 'interval_days' => 30], $finance);
                $vas->issue($invoice, $student->user);
                $first = (int) $invoice->refresh()->installmentPlan()->first()->installments()->value('amount');
                $simulator->pay($invoice, $first, $finance);
            }
        }

        $this->reconciliationSample();
        $this->dispensations($ukt, $students);
        $this->command?->info("Pembayaran simulasi: {$paid} tagihan UKT lunas.");
    }

    /** Satu pembayaran ke VA tak dikenal -> masuk antrean rekonsiliasi (tidak ditebak). */
    private function reconciliationSample(): void
    {
        app(PaymentIngestor::class)->ingest('simulator', new ParsedPayment(
            'SIM-DEMO-UNKNOWN-VA', '999900000000990', 1_000_000, Clock::now()->subHours(3),
            ['provider_ref' => 'SIM-DEMO-UNKNOWN-VA', 'amount' => 1_000_000],
        ));
    }

    /** Dispensasi: satu menunggu kaprodi, satu menunggu keuangan (kaprodi sudah setuju), satu ditolak. */
    private function dispensations(FeeType $ukt, $students): void
    {
        if (! app(ProviderRegistry::class)->isSimulator()) {
            return;
        }
        $open = $students->filter(fn (Student $s) => $s->user !== null && Invoice::query()
            ->where('student_id', $s->id)->where('fee_type_id', $ukt->id)->where('status', InvoiceStatus::BelumBayar->value)->exists())
            ->where('study_program_id', StudyProgram::query()->where('code', 'TI')->value('id'))
            ->take(3)->values();
        if ($open->count() < 3) {
            return;
        }

        $service = app(DispensationService::class);
        $agus = $this->acting(User::query()->where('username', 'agus')->firstOrFail(), Role::Kaprodi);

        $reasons = ['Orang tua terdampak PHK; mohon perpanjangan pembayaran UKT.', 'Menunggu pencairan beasiswa; mohon dispensasi pembayaran.', 'Kendala ekonomi keluarga; mohon keringanan waktu.'];
        $made = [];
        foreach ($open as $k => $student) {
            $invoice = Invoice::query()->where('student_id', $student->id)->where('fee_type_id', $ukt->id)->firstOrFail();
            $made[] = $service->submit($student->user, $invoice, $reasons[$k], '2026-11-30');
        }

        $service->decide($made[1], $agus, Decision::Setuju, 'Mahasiswa aktif, riwayat pembayaran baik.');
        $service->decide($made[2], $agus, Decision::Tolak, 'Dokumen pendukung belum lengkap.');
    }

    private function acting(User $user, Role $role): User
    {
        $token = $user->createToken('seed-demo');
        $token->accessToken->forceFill(['active_role' => $role->value])->save();

        return $user->withAccessToken($token->accessToken);
    }
}
