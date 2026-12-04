<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Http\Requests\CancelInvoiceRequest;
use App\Domain\Finance\Http\Requests\ExtraInvoiceRequest;
use App\Domain\Finance\Http\Requests\GenerateInvoicesRequest;
use App\Domain\Finance\Http\Requests\InstallmentPlanRequest;
use App\Domain\Finance\Http\Resources\GenerationRunResource;
use App\Domain\Finance\Http\Resources\InvoiceResource;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Finance\Models\InvoiceGenerationRun;
use App\Domain\Finance\Services\InstallmentService;
use App\Domain\Finance\Services\InvoiceGenerator;
use App\Domain\Finance\Services\InvoiceService;
use App\Domain\Finance\Services\VirtualAccountService;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use App\Jobs\GenerateInvoicesJob;
use App\Support\Clock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class InvoiceController extends Controller
{
    use ApiResponse;

    private const WITH = ['student:id,nim,name,study_program_id', 'period:id,code,name', 'feeType:id,code,name', 'activeVirtualAccount', 'installmentPlan.installments'];

    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly InvoiceGenerator $generator,
        private readonly VirtualAccountService $virtualAccounts,
        private readonly InstallmentService $installments,
    ) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Invoice::class);

        $page = Invoice::query()->visibleTo($request->user())->with(self::WITH)
            ->when($request->integer('academic_period_id'), fn ($q, $v) => $q->where('invoices.academic_period_id', $v))
            ->when($request->string('status')->toString(), fn ($q, $v) => $q->where('invoices.status', $v))
            ->when($request->integer('fee_type_id'), fn ($q, $v) => $q->where('invoices.fee_type_id', $v))
            ->when($request->integer('student_id'), fn ($q, $v) => $q->where('invoices.student_id', $v))
            ->when($request->integer('study_program_id'), fn ($q, $v) => $q->whereHas('student', fn ($s) => $s->where('students.study_program_id', $v)))
            ->when($request->boolean('overdue'), fn ($q) => $q->whereIn('invoices.status', ['belum_bayar', 'menunggu_pembayaran', 'cicilan'])->whereDate('invoices.due_date', '<', Clock::campusToday()->toDateString()))
            ->when($request->string('q')->trim()->toString(), function ($q, $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->whereHas('student', fn ($s) => $s->where('students.nim', 'like', $like)->orWhere('students.name', 'like', $like));
            })
            ->orderByDesc('invoices.id')
            ->paginate($this->perPage($request->integer('per_page') ?: null))
            ->withQueryString();

        return $this->paginated($page, InvoiceResource::class);
    }

    public function show(Invoice $invoice): JsonResponse
    {
        Gate::authorize('view', $invoice);

        return $this->ok(new InvoiceResource($invoice->load(self::WITH)));
    }

    /** Tagihan tambahan (satu atau kelompok mahasiswa). */
    public function store(ExtraInvoiceRequest $request): JsonResponse
    {
        $created = $this->invoices->createExtra($request->validated(), $request->user());
        $loaded = Invoice::query()->with(self::WITH)->whereIn('id', $created->pluck('id'))->orderBy('id')->get();

        return $this->created(InvoiceResource::collection($loaded)->resolve());
    }

    public function cancel(CancelInvoiceRequest $request, Invoice $invoice): JsonResponse
    {
        $invoice = $this->invoices->cancel($invoice, $request->validated()['reason'], $request->user());

        return $this->ok(new InvoiceResource($invoice->load(self::WITH)));
    }

    /** Pratinjau: dasar banner "N mahasiswa aktif belum punya tagihan". */
    public function preview(GenerateInvoicesRequest $request): JsonResponse
    {
        return $this->ok($this->generator->preview($request->validated()));
    }

    /** Antrekan pekerjaan generate massal (idempoten). 202: hasil akhir dibaca lewat /invoice-generation-runs/{id}. */
    public function generate(GenerateInvoicesRequest $request): JsonResponse
    {
        $run = $this->generator->createRun($request->validated(), $request->user());
        GenerateInvoicesJob::dispatch($run->id);

        return $this->ok(new GenerationRunResource($run->refresh()), [], 202);
    }

    public function run(InvoiceGenerationRun $run): JsonResponse
    {
        Gate::authorize('manage', Invoice::class);

        return $this->ok(new GenerationRunResource($run));
    }

    /** Mahasiswa membuat VA untuk tagihannya (idempoten: VA aktif yang sama dikembalikan). */
    public function virtualAccount(Request $request, Invoice $invoice): JsonResponse
    {
        Gate::authorize('createVirtualAccount', $invoice);

        [$va, $created] = $this->virtualAccounts->issue($invoice, $request->user());
        $invoice = Invoice::query()->with(self::WITH)->findOrFail($invoice->id);

        return $this->ok(['invoice' => (new InvoiceResource($invoice))->resolve(), 'created' => $created, 'virtual_account_id' => $va->id], [], $created ? 201 : 200);
    }

    public function installmentPlan(InstallmentPlanRequest $request, Invoice $invoice): JsonResponse
    {
        $this->installments->create($invoice, $request->validated(), $request->user());

        return $this->created(new InvoiceResource(Invoice::query()->with(self::WITH)->findOrFail($invoice->id)));
    }
}
