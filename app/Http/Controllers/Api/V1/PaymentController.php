<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Http\Requests\ReconcilePaymentRequest;
use App\Domain\Finance\Http\Resources\PaymentResource;
use App\Domain\Finance\Models\Payment;
use App\Domain\Finance\Services\PaymentReconciler;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PaymentController extends Controller
{
    use ApiResponse;

    private const WITH = ['invoice.student:id,nim,name'];

    public function __construct(private readonly PaymentReconciler $reconciler) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Payment::class);

        $page = Payment::query()->with(self::WITH)
            ->when($request->string('status')->toString(), fn ($q, $v) => $q->where('payments.status', $v))
            ->when($request->integer('invoice_id'), fn ($q, $v) => $q->where('payments.invoice_id', $v))
            ->when($request->string('from')->toString(), fn ($q, $v) => $q->whereDate('payments.paid_on', '>=', $v))
            ->when($request->string('to')->toString(), fn ($q, $v) => $q->whereDate('payments.paid_on', '<=', $v))
            ->orderByDesc('payments.id')
            ->paginate($this->perPage($request->integer('per_page') ?: null))
            ->withQueryString();

        return $this->paginated($page, PaymentResource::class);
    }

    public function reconcile(ReconcilePaymentRequest $request, Payment $payment): JsonResponse
    {
        $data = $request->validated();
        $result = $data['action'] === 'cocokkan'
            ? $this->reconciler->match($payment, (int) $data['invoice_id'], $data['note'] ?? null, $request->user())
            : $this->reconciler->reject($payment, trim((string) $data['note']), $request->user());

        return $this->ok(new PaymentResource($result->load(self::WITH)));
    }
}
