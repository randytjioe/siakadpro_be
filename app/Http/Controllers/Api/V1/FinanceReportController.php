<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Http\Resources\InvoiceResource;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Finance\Models\Payment;
use App\Domain\Finance\Services\FinanceReportService;
use App\Domain\Identity\Enums\Role;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use App\Support\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class FinanceReportController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly FinanceReportService $reports) {}

    /** Penerimaan harian per penyedia. `from`/`to` (Y-m-d); bawaan 14 hari terakhir. */
    public function dailyPayments(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Payment::class);
        $data = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
        ]);
        $to = isset($data['to']) ? CarbonImmutable::parse($data['to']) : Clock::campusToday();
        $from = isset($data['from']) ? CarbonImmutable::parse($data['from']) : $to->subDays(13);

        return $this->ok($this->reports->dailyPayments($from, $to));
    }

    /** Tunggakan per prodi (kaprodi hanya prodinya). */
    public function arrears(Request $request): JsonResponse
    {
        Gate::authorize('viewArrears', Invoice::class);

        return $this->ok($this->reports->arrears($this->programScope($request)));
    }

    /** Daftar tagihan yang menyusun angka tunggakan (jumlahnya sama dengan ringkasan). */
    public function arrearsDetails(Request $request): JsonResponse
    {
        Gate::authorize('viewArrears', Invoice::class);

        $page = $this->reports->arrearsDetailQuery($this->programScope($request), $request->integer('study_program_id') ?: null)
            ->with(['student:id,nim,name,study_program_id', 'period:id,code,name', 'feeType:id,code,name'])
            ->orderBy('invoices.due_date')->orderBy('invoices.id')
            ->paginate($this->perPage($request->integer('per_page') ?: null))
            ->withQueryString();

        return $this->paginated($page, InvoiceResource::class);
    }

    /** @return list<int>|null null = semua prodi */
    private function programScope(Request $request): ?array
    {
        return $request->user()->activeRole() === Role::Kaprodi ? $request->user()->scopedProgramIds() : null;
    }
}
