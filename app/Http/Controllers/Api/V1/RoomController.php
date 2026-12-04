<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Academic\Http\Requests\RoomRequest;
use App\Domain\Academic\Http\Resources\MasterResource;
use App\Domain\Academic\Models\Room;
use App\Domain\Academic\Services\MasterDataService;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class RoomController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly MasterDataService $master) {}

    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', Room::class);

        return $this->ok(MasterResource::collection(Room::query()->orderBy('code')->get())->resolve());
    }

    public function show(Room $room): JsonResponse
    {
        Gate::authorize('view', $room);

        return $this->ok(new MasterResource($room));
    }

    public function store(RoomRequest $request): JsonResponse
    {
        return $this->created(new MasterResource($this->master->create(Room::class, $request->validated(), $request->user())));
    }

    public function update(RoomRequest $request, Room $room): JsonResponse
    {
        return $this->ok(new MasterResource($this->master->update($room, $request->validated(), $request->user())));
    }
}
