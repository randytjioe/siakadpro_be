<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Academic\Http\Requests\FacultyRequest;
use App\Domain\Academic\Http\Resources\MasterResource;
use App\Domain\Academic\Models\Faculty;
use App\Domain\Academic\Services\MasterDataService;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class FacultyController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly MasterDataService $master) {}

    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', Faculty::class);

        return $this->ok(MasterResource::collection(Faculty::query()->orderBy('code')->get())->resolve());
    }

    public function show(Faculty $faculty): JsonResponse
    {
        Gate::authorize('view', $faculty);

        return $this->ok(new MasterResource($faculty));
    }

    public function store(FacultyRequest $request): JsonResponse
    {
        return $this->created(new MasterResource($this->master->create(Faculty::class, $request->validated(), $request->user())));
    }

    public function update(FacultyRequest $request, Faculty $faculty): JsonResponse
    {
        return $this->ok(new MasterResource($this->master->update($faculty, $request->validated(), $request->user())));
    }
}
