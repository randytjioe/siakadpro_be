<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\People\Http\Requests\LecturerRequest;
use App\Domain\People\Http\Resources\LecturerResource;
use App\Domain\People\Models\Lecturer;
use App\Domain\People\Services\LecturerService;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class LecturerController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly LecturerService $lecturers) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Lecturer::class);

        $page = Lecturer::query()->visibleTo($request->user())->with('studyProgram:id,code,name')
            ->when($request->integer('study_program_id'), fn ($q, $v) => $q->where('lecturers.study_program_id', $v))
            ->when($request->string('q')->trim()->toString(), function ($q, $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(fn ($w) => $w->where('lecturers.name', 'like', $like)->orWhere('lecturers.nidn', 'like', $like)->orWhere('lecturers.nip', 'like', $like));
            })
            ->orderBy('lecturers.name')
            ->paginate($this->perPage($request->integer('per_page') ?: null))
            ->withQueryString();

        return $this->paginated($page, LecturerResource::class);
    }

    public function show(Lecturer $lecturer): JsonResponse
    {
        Gate::authorize('view', $lecturer);

        return $this->ok(new LecturerResource($lecturer->load('studyProgram:id,code,name')));
    }

    public function store(LecturerRequest $request): JsonResponse
    {
        $lecturer = $this->lecturers->create($request->validated(), $request->user());

        return $this->created(new LecturerResource($lecturer->load('studyProgram:id,code,name')));
    }

    public function update(LecturerRequest $request, Lecturer $lecturer): JsonResponse
    {
        $result = $this->lecturers->update($lecturer, $request->validated(), $request->user());

        return $this->ok(new LecturerResource($result['lecturer']->load('studyProgram:id,code,name')));
    }

    public function deactivate(Request $request, Lecturer $lecturer): JsonResponse
    {
        Gate::authorize('manage', Lecturer::class);

        return $this->ok(new LecturerResource($this->lecturers->setActive($lecturer, false, $request->user())->load('studyProgram:id,code,name')));
    }

    public function activate(Request $request, Lecturer $lecturer): JsonResponse
    {
        Gate::authorize('manage', Lecturer::class);

        return $this->ok(new LecturerResource($this->lecturers->setActive($lecturer, true, $request->user())->load('studyProgram:id,code,name')));
    }
}
