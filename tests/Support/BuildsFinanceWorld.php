<?php

namespace Tests\Support;

use App\Domain\Academic\Enums\PeriodStatus;
use App\Domain\Academic\Models\AcademicPeriod;
use App\Domain\Academic\Models\Faculty;
use App\Domain\Academic\Models\StudyProgram;
use App\Domain\Finance\Models\FeeRate;
use App\Domain\Finance\Models\FeeType;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Finance\Services\Providers\SimulatorProvider;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;
use App\Domain\People\Models\Student;
use Illuminate\Testing\TestResponse;

/** Fixture keuangan bersama: kampus, periode berjalan, jenis biaya UKT + tarif, mahasiswa berakun, tagihan, webhook bertanda tangan. */
trait BuildsFinanceWorld
{
    /**
     * @return array{faculty: Faculty, ti: StudyProgram, si: StudyProgram, period: AcademicPeriod, ukt: FeeType}
     */
    protected function financeWorld(int $tiRate = 3_800_000, int $siRate = 3_400_000): array
    {
        $campus = $this->makeCampus();
        $period = AcademicPeriod::factory()->status(PeriodStatus::Active)->create(['code' => '20261', 'name' => 'Ganjil 2026/2027', 'year' => 2026, 'term' => 1]);
        $ukt = FeeType::factory()->ukt()->create();
        FeeRate::create(['fee_type_id' => $ukt->id, 'study_program_id' => $campus['ti']->id, 'cohort' => 0, 'ukt_group' => '', 'amount' => $tiRate]);
        FeeRate::create(['fee_type_id' => $ukt->id, 'study_program_id' => $campus['si']->id, 'cohort' => 0, 'ukt_group' => '', 'amount' => $siRate]);

        return $campus + ['period' => $period, 'ukt' => $ukt];
    }

    protected function makeStudent(StudyProgram $program, array $attributes = []): Student
    {
        return Student::factory()->create(['study_program_id' => $program->id] + $attributes);
    }

    protected function makeInvoice(Student $student, AcademicPeriod $period, FeeType $type, int $amount = 3_800_000, array $attributes = []): Invoice
    {
        return Invoice::factory()->create([
            'student_id' => $student->id, 'academic_period_id' => $period->id, 'fee_type_id' => $type->id, 'amount' => $amount,
        ] + $attributes);
    }

    /** Kaprodi dengan lingkup prodi. */
    protected function makeKaprodi(StudyProgram ...$programs): User
    {
        $user = $this->makeUser(Role::Kaprodi);
        $user->studyPrograms()->sync(array_map(fn (StudyProgram $p) => $p->id, $programs));

        return $user;
    }

    /** Mahasiswa: masuk sebagai pemilik akun mahasiswa itu. */
    protected function signInAsStudent(Student $student): User
    {
        $user = $student->user;
        $this->useToken($user, Role::Mahasiswa);

        return $user;
    }

    /** Kirim webhook simulator. $payload diubah ke JSON mentah lalu ditandatangani (kecuali $signature diberikan). */
    protected function postWebhook(array|string $payload, ?string $signature = null, string $provider = 'simulator', bool $sign = true): TestResponse
    {
        $body = is_string($payload) ? $payload : json_encode($payload, JSON_THROW_ON_ERROR);
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if ($signature !== null) {
            $headers['HTTP_X_SIGNATURE'] = $signature;
        } elseif ($sign) {
            $headers['HTTP_X_SIGNATURE'] = (new SimulatorProvider)->sign($body);
        }

        return $this->call('POST', "/api/v1/webhooks/payments/{$provider}", [], [], [], $headers, $body);
    }

    protected function webhookPayload(string $vaNumber, int $amount, string $ref = 'REF-1', ?string $paidAt = null): array
    {
        return ['provider_ref' => $ref, 'va_number' => $vaNumber, 'amount' => $amount, 'paid_at' => $paidAt ?? now()->toIso8601String()];
    }

    /** Mahasiswa membuat VA lewat API; mengembalikan nomor VA. */
    protected function issueVa(Student $student, Invoice $invoice): string
    {
        $this->signInAsStudent($student);

        return (string) $this->postJson("/api/v1/invoices/{$invoice->id}/va")->assertSuccessful()->json('data.invoice.virtual_account.number');
    }
}
