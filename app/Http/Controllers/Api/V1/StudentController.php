<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\People\Enums\StudentStatus;
use App\Domain\People\Http\Requests\StudentAdvisorRequest;
use App\Domain\People\Http\Requests\StudentRequest;
use App\Domain\People\Http\Resources\StudentResource;
use App\Domain\People\Models\Lecturer;
use App\Domain\People\Models\Student;
use App\Domain\People\Services\StudentService;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class StudentController extends Controller
{
    use ApiResponse;

    private const WITH = ['studyProgram:id,code,name', 'currentAssignment.lecturer:id,name'];

    public function __construct(private readonly StudentService $students) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Student::class);

        $page = Student::query()->visibleTo($request->user())->with(self::WITH)
            ->when($request->integer('study_program_id'), fn ($q, $v) => $q->where('students.study_program_id', $v))
            ->when($request->integer('cohort'), fn ($q, $v) => $q->where('students.cohort', $v))
            ->when($request->string('status')->toString(), fn ($q, $v) => $q->where('students.status', $v))
            ->when($request->string('q')->trim()->toString(), function ($q, $term) {
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(fn ($w) => $w->where('students.nim', 'like', $like)->orWhere('students.name', 'like', $like));
            })
            ->orderBy('students.nim')
            ->paginate($this->perPage($request->integer('per_page') ?: null))
            ->withQueryString();

        return $this->paginated($page, StudentResource::class);
    }

    public function show(Student $student): JsonResponse
    {
        Gate::authorize('view', $student);

        return $this->ok(new StudentResource($student->load(self::WITH)));
    }

    public function store(StudentRequest $request): JsonResponse
    {
        $student = $this->students->create($request->validated(), $request->user());

        return $this->created(new StudentResource($student->load(self::WITH)));
    }

    public function update(StudentRequest $request, Student $student): JsonResponse
    {
        $result = $this->students->update($student, $request->validated(), $request->user());

        return $this->ok(new StudentResource($result['student']->load(self::WITH)));
    }

    public function deactivate(Request $request, Student $student): JsonResponse
    {
        Gate::authorize('manage', Student::class);

        return $this->ok(new StudentResource($this->students->setStatus($student, StudentStatus::Nonaktif, $request->user())->load(self::WITH)));
    }

    public function activate(Request $request, Student $student): JsonResponse
    {
        Gate::authorize('manage', Student::class);

        return $this->ok(new StudentResource($this->students->setStatus($student, StudentStatus::Aktif, $request->user())->load(self::WITH)));
    }

    public function setAdvisor(StudentAdvisorRequest $request, Student $student): JsonResponse
    {
        $lecturer = Lecturer::query()->findOrFail($request->integer('lecturer_id'));
        $this->students->setAdvisor($student, $lecturer, $request->user());

        return $this->ok(new StudentResource($student->load(self::WITH)));
    }
}
