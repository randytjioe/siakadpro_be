<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Curriculum\Http\Requests\CourseRequest;
use App\Domain\Curriculum\Http\Requests\CpmkMappingRequest;
use App\Domain\Curriculum\Http\Requests\CpmkRequest;
use App\Domain\Curriculum\Http\Requests\PrerequisitesRequest;
use App\Domain\Curriculum\Http\Resources\CourseResource;
use App\Domain\Curriculum\Http\Resources\CpmkResource;
use App\Domain\Curriculum\Models\Course;
use App\Domain\Curriculum\Models\Cpmk;
use App\Domain\Curriculum\Services\CurriculumService;
use App\Domain\Curriculum\Services\OutcomeService;
use App\Domain\Curriculum\Services\PrerequisiteService;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Mata kuliah, prasyarat, CPMK, dan pemetaan CPMK->CPL. */
class CourseController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly CurriculumService $curricula,
        private readonly PrerequisiteService $prerequisites,
        private readonly OutcomeService $outcomes,
    ) {}

    public function show(Course $course): JsonResponse
    {
        Gate::authorize('view', $course);

        return $this->ok(new CourseResource($course->load(['prerequisites.prerequisite', 'cpmks.cpls'])));
    }

    public function update(CourseRequest $request, Course $course): JsonResponse
    {
        return $this->ok(new CourseResource($this->curricula->updateCourse($course, $request->validated(), $request->user())));
    }

    public function syncPrerequisites(PrerequisitesRequest $request, Course $course): JsonResponse
    {
        $this->prerequisites->sync($course, $request->validated('prerequisites'), $request->user());

        return $this->ok(new CourseResource($course->load('prerequisites.prerequisite')));
    }

    public function cpmks(Course $course): JsonResponse
    {
        Gate::authorize('view', $course);

        return $this->ok(CpmkResource::collection($course->cpmks()->with('cpls')->orderBy('code')->get())->resolve());
    }

    public function storeCpmk(CpmkRequest $request, Course $course): JsonResponse
    {
        return $this->created(new CpmkResource($this->outcomes->createCpmk($course, $request->validated(), $request->user())));
    }

    public function updateCpmk(CpmkRequest $request, Cpmk $cpmk): JsonResponse
    {
        return $this->ok(new CpmkResource($this->outcomes->updateCpmk($cpmk, $request->validated(), $request->user())->load('cpls')));
    }

    public function destroyCpmk(Request $request, Cpmk $cpmk): JsonResponse
    {
        Gate::authorize('manage', Cpmk::class);
        $this->outcomes->deleteCpmk($cpmk, $request->user());

        return $this->ok(['message' => 'CPMK dihapus.']);
    }

    public function mapCpmk(CpmkMappingRequest $request, Cpmk $cpmk): JsonResponse
    {
        return $this->ok(new CpmkResource($this->outcomes->mapCpmk($cpmk, $request->validated('mappings'), $request->user())));
    }
}
