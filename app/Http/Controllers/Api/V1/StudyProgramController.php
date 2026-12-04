<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Academic\Http\Requests\StudyProgramRequest;
use App\Domain\Academic\Http\Resources\MasterResource;
use App\Domain\Academic\Models\StudyProgram;
use App\Domain\Academic\Services\MasterDataService;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class StudyProgramController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly MasterDataService $master) {}

    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', StudyProgram::class);

        return $this->ok(MasterResource::collection(StudyProgram::query()->with('faculty')->orderBy('code')->get())->resolve());
    }

    public function show(StudyProgram $studyProgram): JsonResponse
    {
        Gate::authorize('view', $studyProgram);

        return $this->ok(new MasterResource($studyProgram->load('faculty')));
    }

    public function store(StudyProgramRequest $request): JsonResponse
    {
        return $this->created(new MasterResource($this->master->create(StudyProgram::class, $request->validated(), $request->user())->load('faculty')));
    }

    public function update(StudyProgramRequest $request, StudyProgram $studyProgram): JsonResponse
    {
        return $this->ok(new MasterResource($this->master->update($studyProgram, $request->validated(), $request->user())->load('faculty')));
    }
}
