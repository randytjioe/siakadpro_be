<?php

namespace App\Providers;

use App\Domain\Academic\Models\AcademicPeriod;
use App\Domain\Academic\Models\Faculty;
use App\Domain\Academic\Models\Room;
use App\Domain\Academic\Models\Setting;
use App\Domain\Academic\Models\StudyProgram;
use App\Domain\Academic\Policies\AcademicPeriodPolicy;
use App\Domain\Academic\Policies\MasterDataPolicy;
use App\Domain\Academic\Policies\SettingPolicy;
use App\Domain\Academic\Services\AcademicRules;
use App\Domain\Classes\Models\CourseClass;
use App\Domain\Classes\Policies\ClassPolicy;
use App\Domain\Curriculum\Models\Course;
use App\Domain\Curriculum\Models\Cpl;
use App\Domain\Curriculum\Models\Cpmk;
use App\Domain\Curriculum\Models\Curriculum;
use App\Domain\Curriculum\Policies\CurriculumPolicy;
use App\Domain\Finance\Events\PaymentRegistered;
use App\Domain\Finance\Listeners\NotifyPaymentRegistered;
use App\Domain\Finance\Models\Dispensation;
use App\Domain\Finance\Models\FeeType;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Finance\Models\Payment;
use App\Domain\Finance\Policies\DispensationPolicy;
use App\Domain\Finance\Policies\FeePolicy;
use App\Domain\Finance\Policies\InvoicePolicy;
use App\Domain\Finance\Policies\PaymentPolicy;
use App\Domain\Finance\Services\FinanceConfigGuard;
use App\Domain\Finance\Services\Providers\ProviderRegistry;
use App\Domain\Finance\Services\Providers\SimulatorProvider;
use App\Domain\Identity\Models\ActivityLog;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Policies\ActivityLogPolicy;
use App\Domain\Identity\Policies\UserPolicy;
use App\Domain\People\Models\ImportBatch;
use App\Domain\People\Models\Lecturer;
use App\Domain\People\Models\Student;
use App\Domain\People\Policies\ImportBatchPolicy;
use App\Domain\People\Policies\LecturerPolicy;
use App\Domain\People\Policies\StudentPolicy;
use App\Support\RequestContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped: dibuat ulang per permintaan/job sehingga tidak bocor antar test atau antar job.
        $this->app->scoped(AcademicRules::class);
        $this->app->scoped(RequestContext::class);
        // Penyedia pembayaran: hanya yang dikonfigurasi (`finance.provider`) yang dapat dipakai; nyata menyusul (Q1).
        $this->app->singleton(ProviderRegistry::class, fn () => new ProviderRegistry([SimulatorProvider::NAME => new SimulatorProvider]));
    }

    public function boot(): void
    {
        // N+1 dicegah di non-produksi (rules/03).
        Model::preventLazyLoading(! $this->app->isProduction());

        // Simulator pembayaran tidak boleh hidup di produksi (rules/12): aplikasi menolak jalan.
        FinanceConfigGuard::assertSafe($this->app->isProduction(), config('finance.provider'));

        $this->registerPolicies();
        $this->registerRateLimiters();
        Event::listen(PaymentRegistered::class, NotifyPaymentRegistered::class);
    }

    private function registerPolicies(): void
    {
        $policies = [
            User::class => UserPolicy::class,
            ActivityLog::class => ActivityLogPolicy::class,
            AcademicPeriod::class => AcademicPeriodPolicy::class,
            Setting::class => SettingPolicy::class,
            Faculty::class => MasterDataPolicy::class,
            StudyProgram::class => MasterDataPolicy::class,
            Room::class => MasterDataPolicy::class,
            Curriculum::class => CurriculumPolicy::class,
            Course::class => CurriculumPolicy::class,
            Cpl::class => CurriculumPolicy::class,
            Cpmk::class => CurriculumPolicy::class,
            Student::class => StudentPolicy::class,
            Lecturer::class => LecturerPolicy::class,
            ImportBatch::class => ImportBatchPolicy::class,
            CourseClass::class => ClassPolicy::class,
            FeeType::class => FeePolicy::class,
            Invoice::class => InvoicePolicy::class,
            Payment::class => PaymentPolicy::class,
            Dispensation::class => DispensationPolicy::class,
        ];
        foreach ($policies as $model => $policy) {
            Gate::policy($model, $policy);
        }
    }

    private function registerRateLimiters(): void
    {
        // Login: 5/menit per IP + akun (rules/05, rules/12).
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)->by(
            $request->ip().'|'.strtolower((string) $request->input('username')),
        ));

        // Webhook penyedia: per IP (rules/12).
        RateLimiter::for('webhook', fn (Request $request) => Limit::perMinute(120)->by($request->ip()));

        // Membuat VA dan mengajukan dispensasi: per pengguna (rules/12).
        RateLimiter::for('va', fn (Request $request) => Limit::perMinute(10)->by($request->user()?->getAuthIdentifier() ?: $request->ip()));
        RateLimiter::for('dispensation', fn (Request $request) => Limit::perMinute(5)->by($request->user()?->getAuthIdentifier() ?: $request->ip()));

        // API umum terautentikasi.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(240)->by(
            $request->user()?->getAuthIdentifier() ?: $request->ip(),
        ));
    }
}
