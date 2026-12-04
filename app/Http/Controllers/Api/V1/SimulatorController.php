<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Http\Requests\SimulatePayRequest;
use App\Domain\Finance\Http\Resources\InvoiceResource;
use App\Domain\Finance\Models\Invoice;
use App\Domain\Finance\Services\SimulatorPaymentService;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/** "Bayar" VA pada mode simulasi. 404 bila penyedia aktif bukan simulator (otomatis di produksi). */
class SimulatorController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly SimulatorPaymentService $simulator) {}

    public function pay(SimulatePayRequest $request, Invoice $invoice): JsonResponse
    {
        if (! $this->simulator->enabled()) {
            return $this->fail('Data tidak ditemukan.', 404);
        }
        Gate::authorize('simulatePay', $invoice);

        $result = $this->simulator->pay($invoice, $request->validated()['amount'] ?? null, $request->user());
        $invoice = Invoice::query()->with(['student:id,nim,name,study_program_id', 'activeVirtualAccount', 'installmentPlan.installments'])->findOrFail($invoice->id);

        return $this->ok(['status' => $result['outcome'], 'invoice' => (new InvoiceResource($invoice))->resolve()]);
    }
}
