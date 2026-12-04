<?php

use App\Http\Controllers\Api\V1\ActivityLogController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ClassController;
use App\Http\Controllers\Api\V1\CourseController;
use App\Http\Controllers\Api\V1\CplController;
use App\Http\Controllers\Api\V1\CurriculumController;
use App\Http\Controllers\Api\V1\DispensationController;
use App\Http\Controllers\Api\V1\FacultyController;
use App\Http\Controllers\Api\V1\FeeController;
use App\Http\Controllers\Api\V1\FinanceReportController;
use App\Http\Controllers\Api\V1\ImportController;
use App\Http\Controllers\Api\V1\InvoiceController;
use App\Http\Controllers\Api\V1\LecturerController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\PeriodController;
use App\Http\Controllers\Api\V1\RoomController;
use App\Http\Controllers\Api\V1\ScheduleController;
use App\Http\Controllers\Api\V1\SettingController;
use App\Http\Controllers\Api\V1\SimulatorController;
use App\Http\Controllers\Api\V1\StudentController;
use App\Http\Controllers\Api\V1\StudyProgramController;
use App\Http\Controllers\Api\V1\UserAdminController;
use App\Http\Controllers\Api\V1\WebhookController;
use Illuminate\Support\Facades\Route;

// Awalan /api sudah diberikan framework; kontrak: /api/v1 (rules/15).
Route::prefix('v1')->group(function () {
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login');

    // Webhook penyedia pembayaran: tanpa token, diamankan tanda tangan HMAC + batas ukuran + throttle (rules/07, rules/12).
    Route::post('webhooks/payments/{provider}', [WebhookController::class, 'payment'])->middleware('throttle:webhook');

    Route::middleware(['auth:sanctum', 'active.role', 'throttle:api'])->group(function () {
        // Boleh walau kata sandi masih sementara.
        Route::get('me', [AuthController::class, 'me']);
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::post('auth/switch-role', [AuthController::class, 'switchRole']);
        Route::post('auth/change-password', [AuthController::class, 'changePassword']);

        Route::middleware('password.changed')->group(function () {
            // Periode & kalender
            Route::get('periods/current', [PeriodController::class, 'current']);
            Route::get('periods', [PeriodController::class, 'index']);
            Route::post('periods', [PeriodController::class, 'store']);
            Route::get('periods/{period}', [PeriodController::class, 'show']);
            Route::put('periods/{period}', [PeriodController::class, 'update']);
            Route::post('periods/{period}/activate', [PeriodController::class, 'activate']);
            Route::post('periods/{period}/close', [PeriodController::class, 'close']);
            Route::put('periods/{period}/dates', [PeriodController::class, 'setDates']);

            // Master data
            Route::apiResource('faculties', FacultyController::class)->parameters(['faculties' => 'faculty'])->except('destroy');
            Route::apiResource('study-programs', StudyProgramController::class)->except('destroy');
            Route::apiResource('rooms', RoomController::class)->except('destroy');

            // Kurikulum, MK, prasyarat, CPL/CPMK
            Route::get('curricula', [CurriculumController::class, 'index']);
            Route::post('curricula', [CurriculumController::class, 'store']);
            Route::get('curricula/{curriculum}', [CurriculumController::class, 'show']);
            Route::put('curricula/{curriculum}', [CurriculumController::class, 'update']);
            Route::get('curricula/{curriculum}/courses', [CurriculumController::class, 'courses']);
            Route::post('curricula/{curriculum}/courses', [CurriculumController::class, 'storeCourse']);
            Route::get('curricula/{curriculum}/cpl-matrix', [CurriculumController::class, 'matrix']);

            Route::get('courses/{course}', [CourseController::class, 'show']);
            Route::put('courses/{course}', [CourseController::class, 'update']);
            Route::put('courses/{course}/prerequisites', [CourseController::class, 'syncPrerequisites']);
            Route::get('courses/{course}/cpmks', [CourseController::class, 'cpmks']);
            Route::post('courses/{course}/cpmks', [CourseController::class, 'storeCpmk']);
            Route::put('cpmks/{cpmk}', [CourseController::class, 'updateCpmk']);
            Route::delete('cpmks/{cpmk}', [CourseController::class, 'destroyCpmk']);
            Route::put('cpmks/{cpmk}/cpl-mapping', [CourseController::class, 'mapCpmk']);

            Route::get('study-programs/{study_program}/cpls', [CplController::class, 'index']);
            Route::post('study-programs/{study_program}/cpls', [CplController::class, 'store']);
            Route::put('cpls/{cpl}', [CplController::class, 'update']);
            Route::delete('cpls/{cpl}', [CplController::class, 'destroy']);

            // Mahasiswa & dosen
            Route::get('students', [StudentController::class, 'index']);
            Route::post('students', [StudentController::class, 'store']);
            Route::get('students/{student}', [StudentController::class, 'show']);
            Route::put('students/{student}', [StudentController::class, 'update']);
            Route::post('students/{student}/deactivate', [StudentController::class, 'deactivate']);
            Route::post('students/{student}/activate', [StudentController::class, 'activate']);
            Route::put('students/{student}/advisor', [StudentController::class, 'setAdvisor']);

            Route::get('lecturers', [LecturerController::class, 'index']);
            Route::post('lecturers', [LecturerController::class, 'store']);
            Route::get('lecturers/{lecturer}', [LecturerController::class, 'show']);
            Route::put('lecturers/{lecturer}', [LecturerController::class, 'update']);
            Route::post('lecturers/{lecturer}/deactivate', [LecturerController::class, 'deactivate']);
            Route::post('lecturers/{lecturer}/activate', [LecturerController::class, 'activate']);

            // Kelas paralel & jadwal (BAAK/Super Admin menulis; baca sesuai lingkup)
            Route::get('classes', [ClassController::class, 'index']);
            Route::post('classes', [ClassController::class, 'store']);
            Route::get('classes/{class}', [ClassController::class, 'show']);
            Route::put('classes/{class}', [ClassController::class, 'update']);
            Route::put('classes/{class}/meetings', [ClassController::class, 'setMeetings']);
            Route::get('schedule', [ScheduleController::class, 'index']);

            // Keuangan: jenis biaya & tarif
            Route::get('fee-types', [FeeController::class, 'types']);
            Route::post('fee-types', [FeeController::class, 'storeType']);
            Route::put('fee-types/{fee_type}', [FeeController::class, 'updateType']);
            Route::get('fee-rates', [FeeController::class, 'rates']);
            Route::post('fee-rates', [FeeController::class, 'storeRate']);
            Route::put('fee-rates/{fee_rate}', [FeeController::class, 'updateRate']);
            Route::put('students/{student}/ukt-group', [FeeController::class, 'setStudentGroup']);

            // Tagihan (rute literal sebelum {invoice})
            Route::get('invoices/generate/preview', [InvoiceController::class, 'preview']);
            Route::post('invoices/generate', [InvoiceController::class, 'generate']);
            Route::get('invoice-generation-runs/{run}', [InvoiceController::class, 'run']);
            Route::get('invoices', [InvoiceController::class, 'index']);
            Route::post('invoices', [InvoiceController::class, 'store']);
            Route::get('invoices/{invoice}', [InvoiceController::class, 'show']);
            Route::post('invoices/{invoice}/cancel', [InvoiceController::class, 'cancel']);
            Route::post('invoices/{invoice}/va', [InvoiceController::class, 'virtualAccount'])->middleware('throttle:va');
            Route::post('invoices/{invoice}/installment-plan', [InvoiceController::class, 'installmentPlan']);

            // Pembayaran & rekonsiliasi; simulator hanya hidup saat FINANCE_PROVIDER=simulator
            Route::get('payments', [PaymentController::class, 'index']);
            Route::post('payments/{payment}/reconcile', [PaymentController::class, 'reconcile']);
            Route::post('simulator/invoices/{invoice}/pay', [SimulatorController::class, 'pay']);

            // Dispensasi bertingkat
            Route::get('dispensations', [DispensationController::class, 'index']);
            Route::post('dispensations', [DispensationController::class, 'store'])->middleware('throttle:dispensation');
            Route::get('dispensations/{dispensation}', [DispensationController::class, 'show']);
            Route::post('dispensations/{dispensation}/decide', [DispensationController::class, 'decide']);

            // Laporan keuangan
            Route::get('reports/payments/daily', [FinanceReportController::class, 'dailyPayments']);
            Route::get('reports/arrears', [FinanceReportController::class, 'arrears']);
            Route::get('reports/arrears/details', [FinanceReportController::class, 'arrearsDetails']);

            // Notifikasi (milik sendiri)
            Route::get('notifications', [NotificationController::class, 'index']);
            Route::post('notifications/{notification}/read', [NotificationController::class, 'markRead']);

            // Impor CSV dua langkah (BAAK, Super Admin)
            Route::middleware('active.role:baak,super_admin')->prefix('imports')->group(function () {
                Route::get('templates/{type}', [ImportController::class, 'template']);
                Route::post('preview', [ImportController::class, 'preview']);
                Route::get('{batch}', [ImportController::class, 'show']);
                Route::get('{batch}/rows', [ImportController::class, 'rows']);
                Route::get('{batch}/errors', [ImportController::class, 'errors']);
                Route::post('{batch}/apply', [ImportController::class, 'apply']);
            });

            // Super Admin: pengguna, peran, pengaturan, audit
            Route::middleware('active.role:super_admin')->group(function () {
                Route::get('users', [UserAdminController::class, 'index']);
                Route::post('users', [UserAdminController::class, 'store']);
                Route::get('users/{user}', [UserAdminController::class, 'show']);
                Route::put('users/{user}/roles', [UserAdminController::class, 'updateRoles']);
                Route::put('users/{user}/program-scopes', [UserAdminController::class, 'updateScopes']);
                Route::post('users/{user}/activate', [UserAdminController::class, 'activate']);
                Route::post('users/{user}/deactivate', [UserAdminController::class, 'deactivate']);
                Route::post('users/{user}/reset-password', [UserAdminController::class, 'resetPassword']);

                Route::get('settings', [SettingController::class, 'show']);
                Route::put('settings', [SettingController::class, 'update']);
                Route::get('activity-logs', [ActivityLogController::class, 'index']);
            });
        });
    });
});
