<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Academic\Models\StudyProgram;
use App\Domain\Curriculum\Http\Requests\CplRequest;
use App\Domain\Curriculum\Http\Resources\CplResource;
use App\Domain\Curriculum\Models\Cpl;
use App\Domain\Curriculum\Services\OutcomeService;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class CplController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly OutcomeService $outcomes) {}

    public function index(StudyProgram $studyProgram): JsonResponse
    {
        Gate::authorize('viewAny', Cpl::class);

        return $this->ok(CplResource::collection(Cpl::query()->where('study_program_id', $studyProgram->id)->orderBy('code')->get())->resolve());
    }

    public function store(CplRequest $request, StudyProgram $studyProgram): JsonResponse
    {
        return $this->created(new CplResource($this->outcomes->createCpl($studyProgram, $request->validated(), $request->user())));
    }

    public function update(CplRequest $request, Cpl $cpl): JsonResponse
    {
        return $this->ok(new CplResource($this->outcomes->updateCpl($cpl, $request->validated(), $request->user())));
    }

    public function destroy(Request $request, Cpl $cpl): JsonResponse
    {
        Gate::authorize('manage', Cpl::class);
        $this->outcomes->deleteCpl($cpl, $request->user());

        return $this->ok(['message' => 'CPL dihapus.']);
    }
}
