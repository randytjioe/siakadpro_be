<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Enums\Decision;
use App\Domain\Finance\Enums\DispensationStage;
use App\Domain\Finance\Enums\DispensationStatus;
use App\Domain\Finance\Http\Requests\DispensationDecisionRequest;
use App\Domain\Finance\Http\Requests\DispensationRequest;
use App\Domain\Finance\Http\Resources\DispensationResource;
use App\Domain\Finance\Models\Dispensation;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Finance\Services\DispensationService;
use App\Domain\Identity\Enums\Role;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class DispensationController extends Controller
{
    use ApiResponse;

    private const WITH = ['invoice:id,description,amount,paid_amount,due_date', 'student:id,nim,name,study_program_id', 'decisions.decider:id,name'];

    public function __construct(private readonly DispensationService $dispensations) {}

    /**
     * Mahasiswa: miliknya. Kaprodi/keuangan/pimpinan: antrean di tahap perannya (`scope=queue`, bawaan) atau semua (`scope=all`).
     */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Dispensation::class);

        $user = $request->user();
        $stage = $user->activeRole() === null ? null : DispensationStage::forRole($user->activeRole());
        $queue = $stage !== null && $request->string('scope', 'queue')->toString() !== 'all';

        $page = Dispensation::query()->visibleTo($user)->with(self::WITH)
            ->when($queue, fn ($q) => $q->where('dispensations.status', DispensationStatus::Diproses->value)->where('dispensations.stage', $stage->value))
            ->when($request->string('status')->toString(), fn ($q, $v) => $q->where('dispensations.status', $v))
            ->orderByDesc('dispensations.id')
            ->paginate($this->perPage($request->integer('per_page') ?: null))
            ->withQueryString();

        return $this->paginated($page, DispensationResource::class);
    }

    public function show(Dispensation $dispensation): JsonResponse
    {
        Gate::authorize('view', $dispensation);

        return $this->ok(new DispensationResource($dispensation->load(self::WITH)));
    }

    public function store(DispensationRequest $request): JsonResponse
    {
        $data = $request->validated();
        $invoice = Invoice::query()->findOrFail($data['invoice_id']);
        // Tagihan orang lain diperlakukan seperti tidak ada (404), bukan bocor lewat 403/422.
        abort_unless(Invoice::query()->visibleTo($request->user())->whereKey($invoice->id)->exists(), 404);

        $d = $this->dispensations->submit($request->user(), $invoice, $data['reason'], $data['requested_due_date'] ?? null);

        return $this->created(new DispensationResource($d->load(self::WITH)));
    }

    public function decide(DispensationDecisionRequest $request, Dispensation $dispensation): JsonResponse
    {
        Gate::authorize('decide', $dispensation);
        // Kaprodi di luar lingkup tidak boleh tahu pengajuan itu ada.
        if ($request->user()->activeRole() === Role::Kaprodi) {
            abort_unless(Dispensation::query()->visibleTo($request->user())->whereKey($dispensation->id)->exists(), 403);
        }

        $data = $request->validated();
        $d = $this->dispensations->decide($dispensation, $request->user(), Decision::from($data['decision']), $data['note'] ?? null);

        return $this->ok(new DispensationResource($d->load(self::WITH)));
    }
}
