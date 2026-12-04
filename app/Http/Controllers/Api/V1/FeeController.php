<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Http\Requests\FeeRateRequest;
use App\Domain\Finance\Http\Requests\FeeTypeRequest;
use App\Domain\Finance\Http\Requests\StudentGroupRequest;
use App\Domain\Finance\Http\Resources\FeeResource;
use App\Domain\Finance\Models\FeeRate;
use App\Domain\Finance\Models\FeeType;
use App\Domain\Finance\Services\FeeService;
use App\Domain\People\Models\Student;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class FeeController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly FeeService $fees) {}

    public function types(): JsonResponse
    {
        Gate::authorize('viewAny', FeeType::class);

        return $this->ok(FeeResource::collection(FeeType::query()->orderBy('code')->get())->resolve());
    }

    public function storeType(FeeTypeRequest $request): JsonResponse
    {
        return $this->created(new FeeResource($this->fees->createType($request->validated(), $request->user())));
    }

    public function updateType(FeeTypeRequest $request, FeeType $feeType): JsonResponse
    {
        return $this->ok(new FeeResource($this->fees->updateType($feeType, $request->validated(), $request->user())));
    }

    public function rates(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', FeeType::class);

        $rates = FeeRate::query()
            ->when($request->integer('fee_type_id'), fn ($q, $v) => $q->where('fee_type_id', $v))
            ->when($request->integer('study_program_id'), fn ($q, $v) => $q->where('study_program_id', $v))
            ->orderBy('fee_type_id')->orderBy('study_program_id')->orderBy('cohort')->orderBy('ukt_group')
            ->get();

        return $this->ok(FeeResource::collection($rates)->resolve());
    }

    public function storeRate(FeeRateRequest $request): JsonResponse
    {
        return $this->created(new FeeResource($this->fees->createRate($request->validated(), $request->user())));
    }

    public function updateRate(FeeRateRequest $request, FeeRate $feeRate): JsonResponse
    {
        return $this->ok(new FeeResource($this->fees->updateRate($feeRate, (int) $request->validated()['amount'], $request->user())));
    }

    public function setStudentGroup(StudentGroupRequest $request, Student $student): JsonResponse
    {
        $student = $this->fees->setStudentGroup($student, $request->validated()['ukt_group'], $request->user());

        return $this->ok(['id' => $student->id, 'nim' => $student->nim, 'ukt_group' => $student->ukt_group]);
    }
}
