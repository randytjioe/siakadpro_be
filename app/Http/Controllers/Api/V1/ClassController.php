<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Academic\Models\AcademicPeriod;
use App\Domain\Classes\Http\Requests\ClassRequest;
use App\Domain\Classes\Http\Requests\MeetingsRequest;
use App\Domain\Classes\Http\Resources\ClassResource;
use App\Domain\Classes\Models\CourseClass;
use App\Domain\Classes\Services\ClassService;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ClassController extends Controller
{
    use ApiResponse;

    private const WITH = ['period:id,code,name', 'course:id,code,name,credits,semester', 'lecturers:id,name', 'meetings.room:id,code,name'];

    public function __construct(private readonly ClassService $classes) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', CourseClass::class);

        $periodId = $request->integer('academic_period_id') ?: AcademicPeriod::query()->where('status', 'active')->value('id');

        $page = CourseClass::query()->visibleTo($request->user())->with(self::WITH)
            ->when($periodId, fn ($q, $v) => $q->where('classes.academic_period_id', $v))
            ->when($request->integer('study_program_id'), fn ($q, $v) => $q->where('classes.study_program_id', $v))
            ->when($request->integer('course_id'), fn ($q, $v) => $q->where('classes.course_id', $v))
            ->when($request->integer('semester'), fn ($q, $v) => $q->whereHas('course', fn ($c) => $c->where('courses.semester', $v)))
            ->when($request->has('is_active'), fn ($q) => $q->where('classes.is_active', $request->boolean('is_active')))
            ->when($request->string('q')->trim()->toString(), function ($q, $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->whereHas('course', fn ($c) => $c->where('courses.code', 'like', $like)->orWhere('courses.name', 'like', $like));
            })
            ->orderBy('classes.study_program_id')->orderBy('classes.course_id')->orderBy('classes.section')
            ->paginate($this->perPage($request->integer('per_page') ?: null))
            ->withQueryString();

        return $this->paginated($page, ClassResource::class);
    }

    public function show(CourseClass $class): JsonResponse
    {
        Gate::authorize('view', $class);

        return $this->ok(new ClassResource($class->load(self::WITH)));
    }

    public function store(ClassRequest $request): JsonResponse
    {
        $class = $this->classes->create($request->validated(), $request->user());

        return $this->created(new ClassResource($class->load(self::WITH)));
    }

    public function update(ClassRequest $request, CourseClass $class): JsonResponse
    {
        $class = $this->classes->update($class, $request->validated(), $request->user());

        return $this->ok(new ClassResource($class->load(self::WITH)));
    }

    public function setMeetings(MeetingsRequest $request, CourseClass $class): JsonResponse
    {
        $class = $this->classes->setMeetings($class, $request->validated()['meetings'], $request->user());

        return $this->ok(new ClassResource($class->load(self::WITH)));
    }
}
