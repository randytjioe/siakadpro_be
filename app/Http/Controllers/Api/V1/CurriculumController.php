<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Curriculum\Http\Requests\CourseRequest;
use App\Domain\Curriculum\Http\Requests\CurriculumRequest;
use App\Domain\Curriculum\Http\Resources\CourseResource;
use App\Domain\Curriculum\Http\Resources\CurriculumResource;
use App\Domain\Curriculum\Models\Curriculum;
use App\Domain\Curriculum\Services\CurriculumService;
use App\Domain\Curriculum\Services\OutcomeService;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class CurriculumController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly CurriculumService $curricula,
        private readonly OutcomeService $outcomes,
    ) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Curriculum::class);

        $list = Curriculum::query()
            ->withCount('courses')->withSum('courses', 'credits')
            ->when($request->integer('study_program_id'), fn ($q, $id) => $q->where('study_program_id', $id))
            ->orderBy('study_program_id')->orderByDesc('effective_from_year')->get();

        return $this->ok(CurriculumResource::collection($list)->resolve());
    }

    public function show(Curriculum $curriculum): JsonResponse
    {
        Gate::authorize('view', $curriculum);
        $curriculum->loadCount('courses')->loadSum('courses', 'credits');

        return $this->ok(new CurriculumResource($curriculum));
    }

    public function store(CurriculumRequest $request): JsonResponse
    {
        return $this->created(new CurriculumResource($this->curricula->create($request->validated(), $request->user())));
    }

    public function update(CurriculumRequest $request, Curriculum $curriculum): JsonResponse
    {
        return $this->ok(new CurriculumResource($this->curricula->update($curriculum, $request->validated(), $request->user())));
    }

    /** Daftar MK sebuah kurikulum beserta prasyarat dan CPMK-nya. */
    public function courses(Curriculum $curriculum): JsonResponse
    {
        Gate::authorize('view', $curriculum);

        $courses = $curriculum->courses()->with(['prerequisites.prerequisite', 'cpmks.cpls'])
            ->orderBy('semester')->orderBy('code')->get();

        return $this->ok(CourseResource::collection($courses)->resolve());
    }

    public function storeCourse(CourseRequest $request, Curriculum $curriculum): JsonResponse
    {
        $course = $this->curricula->createCourse($curriculum, $request->validated(), $request->user());

        return $this->created(new CourseResource($course));
    }

    public function matrix(Curriculum $curriculum): JsonResponse
    {
        Gate::authorize('view', $curriculum);

        return $this->ok($this->outcomes->matrix($curriculum));
    }
}
