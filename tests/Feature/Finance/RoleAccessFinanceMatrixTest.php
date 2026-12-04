<?php

namespace Tests\Feature\Finance;

use App\Domain\Academic\Models\Room;
use App\Domain\Classes\Models\CourseClass;
use App\Domain\Curriculum\Models\Course;
use App\Domain\Curriculum\Models\Curriculum;
use App\Domain\Finance\Models\FeeRate;
use App\Domain\Finance\Models\FeeType;
use App\Domain\Finance\Models\InvoiceGenerationRun;
use App\Domain\Finance\Models\Payment;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\Notification;
use App\Domain\People\Models\Lecturer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFinanceWorld;
use Tests\TestCase;

/**
 * Area wajib #1 (rules/13) untuk endpoint Sesi 2: peran lain -> 403; peran berhak tidak 401/403.
 * Peran berhak boleh berakhir 404/409/422 (isi seadanya); yang diuji adalah gerbang peran. Endpoint yang dibatasi
 * LINGKUP (tagihan/dispensasi/kelas milik orang) dibuktikan di tes lingkup masing-masing.
 */
class RoleAccessFinanceMatrixTest extends TestCase
{
    use BuildsFinanceWorld;

    private array $fx = [];

    protected function setUp(): void
    {
        parent::setUp();
        $w = $this->financeWorld();
        $student = $this->makeStudent($w['ti']);
        $invoice = $this->makeInvoice($student, $w['period'], $w['ukt']);
        $this->postWebhook($this->webhookPayload('999900000000000888', 10_000, 'MATRIX-1'))->assertOk();

        $curriculum = Curriculum::factory()->create(['study_program_id' => $w['ti']->id]);
        $course = Course::factory()->create(['curriculum_id' => $curriculum->id]);
        $lecturer = Lecturer::factory()->create(['study_program_id' => $w['ti']->id]);
        $room = Room::factory()->create();
        $class = CourseClass::factory()->create(['academic_period_id' => $w['period']->id, 'course_id' => $course->id]);

        $this->signInAsStudent($student);
        $dispensationId = (int) $this->postJson('/api/v1/dispensations', ['invoice_id' => $invoice->id, 'reason' => 'Matriks akses, alasan cukup panjang'])->assertCreated()->json('data.id');
        $this->flushHeaders();

        $run = InvoiceGenerationRun::create([
            'academic_period_id' => $w['period']->id, 'fee_type_id' => $w['ukt']->id, 'due_date' => '2026-11-02',
            'status' => 'selesai', 'requested_by' => $this->makeUser(Role::Keuangan)->id,
        ]);
        $other = $this->makeUser(Role::Mahasiswa);
        Notification::create(['user_id' => $other->id, 'type' => 't', 'title' => 't', 'body' => 'b']);

        $this->fx = [
            'period' => $w['period']->id, 'fee_type' => $w['ukt']->id, 'program' => $w['ti']->id, 'student' => $student->id,
            'invoice' => $invoice->id, 'payment' => Payment::query()->value('id'), 'dispensation' => $dispensationId,
            'class' => $class->id, 'course' => $course->id, 'lecturer' => $lecturer->id, 'room' => $room->id,
            'rate' => FeeRate::query()->value('id'), 'run' => $run->id, 'notification' => Notification::query()->value('id'),
            'fee_type_row' => FeeType::query()->value('id'),
        ];
    }

    /** @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: list<string>}> */
    public static function endpoints(): array
    {
        $all = ['mahasiswa', 'dosen', 'baak', 'keuangan', 'kaprodi', 'pimpinan', 'super_admin'];
        $fin = ['keuangan', 'super_admin'];
        $staffFee = ['baak', 'keuangan', 'kaprodi', 'pimpinan', 'super_admin'];
        $w = ['baak', 'super_admin'];

        return [
            'GET classes' => ['GET', '/classes', [], ['dosen', 'baak', 'kaprodi', 'pimpinan', 'super_admin']],
            'POST classes' => ['POST', '/classes', [], $w],
            'PUT classes/{id}' => ['PUT', '/classes/{class}', ['capacity' => 30], $w],
            'PUT classes/{id}/meetings' => ['PUT', '/classes/{class}/meetings', ['meetings' => []], $w],
            'GET schedule' => ['GET', '/schedule', [], $all],
            'GET fee-types' => ['GET', '/fee-types', [], $staffFee],
            'POST fee-types' => ['POST', '/fee-types', ['code' => 'ZZ', 'name' => 'x'], $fin],
            'PUT fee-types/{id}' => ['PUT', '/fee-types/{fee_type_row}', ['name' => 'y'], $fin],
            'GET fee-rates' => ['GET', '/fee-rates', [], $staffFee],
            'POST fee-rates' => ['POST', '/fee-rates', [], $fin],
            'PUT fee-rates/{id}' => ['PUT', '/fee-rates/{rate}', ['amount' => 1], $fin],
            'PUT students/{id}/ukt-group' => ['PUT', '/students/{student}/ukt-group', ['ukt_group' => 'G1'], $fin],
            'GET invoices/generate/preview' => ['GET', '/invoices/generate/preview?academic_period_id={period}&fee_type_id={fee_type}', [], $fin],
            'POST invoices/generate' => ['POST', '/invoices/generate', [], $fin],
            'GET invoice-generation-runs/{id}' => ['GET', '/invoice-generation-runs/{run}', [], $fin],
            'GET invoices' => ['GET', '/invoices', [], ['mahasiswa', 'keuangan', 'kaprodi', 'pimpinan', 'super_admin']],
            'POST invoices (tambahan)' => ['POST', '/invoices', [], $fin],
            'GET invoices/{id}' => ['GET', '/invoices/{invoice}', [], ['keuangan', 'pimpinan', 'super_admin']],
            'POST invoices/{id}/cancel' => ['POST', '/invoices/{invoice}/cancel', ['reason' => 'uji matriks'], $fin],
            'POST invoices/{id}/va' => ['POST', '/invoices/{invoice}/va', [], []],
            'POST invoices/{id}/installment-plan' => ['POST', '/invoices/{invoice}/installment-plan', [], $fin],
            'GET payments' => ['GET', '/payments', [], ['keuangan', 'pimpinan', 'super_admin']],
            'POST payments/{id}/reconcile' => ['POST', '/payments/{payment}/reconcile', ['action' => 'tolak', 'note' => 'uji matriks'], $fin],
            'POST simulator/invoices/{id}/pay' => ['POST', '/simulator/invoices/{invoice}/pay', [], $fin],
            'GET dispensations' => ['GET', '/dispensations', [], ['mahasiswa', 'kaprodi', 'keuangan', 'pimpinan', 'super_admin']],
            'POST dispensations' => ['POST', '/dispensations', [], ['mahasiswa']],
            'GET dispensations/{id}' => ['GET', '/dispensations/{dispensation}', [], ['keuangan', 'pimpinan', 'super_admin']],
            'POST dispensations/{id}/decide' => ['POST', '/dispensations/{dispensation}/decide', ['decision' => 'setuju'], ['keuangan', 'pimpinan']],
            'GET reports/payments/daily' => ['GET', '/reports/payments/daily', [], ['keuangan', 'pimpinan', 'super_admin']],
            'GET reports/arrears' => ['GET', '/reports/arrears', [], ['keuangan', 'kaprodi', 'pimpinan', 'super_admin']],
            'GET reports/arrears/details' => ['GET', '/reports/arrears/details', [], ['keuangan', 'kaprodi', 'pimpinan', 'super_admin']],
            'GET notifications' => ['GET', '/notifications', [], $all],
            'POST notifications/{id}/read' => ['POST', '/notifications/{notification}/read', [], $all],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_peran_lain_ditolak_403_dan_peran_berhak_tidak_ditolak(string $method, string $path, array $body, array $allowed): void
    {
        foreach ($this->fx as $key => $id) {
            $path = str_replace('{'.$key.'}', (string) $id, $path);
        }

        foreach (Role::cases() as $role) {
            $user = $this->makeUser($role);
            $this->signInAs($role, $user);
            $status = $this->json($method, '/api/v1'.$path, $body)->getStatusCode();

            if (in_array($role->value, $allowed, true)) {
                $this->assertNotContains($status, [401, 403], "{$method} {$path} sebagai {$role->value} seharusnya diizinkan, dapat {$status}");
            } else {
                $this->assertSame(403, $status, "{$method} {$path} sebagai {$role->value} seharusnya 403, dapat {$status}");
            }
        }
    }

    public function test_semua_rute_sesi_dua_berada_di_balik_autentikasi_kecuali_webhook(): void
    {
        $open = [];
        foreach (app('router')->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/')) {
                continue;
            }
            $middleware = $route->gatherMiddleware();
            if (! in_array('auth:sanctum', $middleware, true)) {
                $open[] = $route->uri();
            }
        }
        sort($open);

        $this->assertSame(['api/v1/auth/login', 'api/v1/webhooks/payments/{provider}'], $open);
    }
}
