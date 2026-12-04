<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domain\Academic\Http\Requests\SetPeriodDatesRequest;
use App\Domain\Academic\Http\Requests\StorePeriodRequest;
use App\Domain\Academic\Http\Requests\UpdatePeriodRequest;
use App\Domain\Academic\Http\Resources\MasterResource;
use App\Domain\Academic\Http\Resources\PeriodResource;
use App\Domain\Academic\Models\AcademicPeriod;
use App\Domain\Academic\Models\StudyProgram;
use App\Domain\Academic\Services\PeriodService;
use App\Http\Concerns\ApiResponse;
use App\Http\Controllers\Controller;
use App\Support\Badge;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PeriodController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly PeriodService $periods) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', AcademicPeriod::class);

        return $this->ok(PeriodResource::collection(AcademicPeriod::query()->orderByDesc('code')->get())->resolve());
    }

    /** Periode berjalan + fase per prodi (semua peran). */
    public function current(): JsonResponse
    {
        Gate::authorize('viewAny', AcademicPeriod::class);
        $overview = $this->periods->overview();

        return $this->ok([
            'period' => $overview['period'] ? (new PeriodResource($overview['period']))->resolve() : null,
            'programs' => array_map(fn (array $row) => [
                'study_program' => (new MasterResource($row['program']))->resolve(),
                'phases' => array_map(fn ($p) => Badge::of($p), $row['phases']),
                'dates' => $row['dates']->map(fn ($d) => [
                    'type' => Badge::of($d->type),
                    'starts_on' => $d->starts_on->toDateString(),
                    'ends_on' => $d->ends_on->toDateString(),
                ])->all(),
            ], $overview['programs']),
        ]);
    }

    public function show(AcademicPeriod $period): JsonResponse
    {
        Gate::authorize('view', $period);

        return $this->ok(new PeriodResource($period->load('dates')));
    }

    public function store(StorePeriodRequest $request): JsonResponse
    {
        $period = $this->periods->create($request->validated(), $request->user());

        return $this->created(new PeriodResource($period));
    }

    public function update(UpdatePeriodRequest $request, AcademicPeriod $period): JsonResponse
    {
        $period = $this->periods->update($period, $request->validated(), $request->user(), $request->input('reason'));

        return $this->ok(new PeriodResource($period));
    }

    public function activate(Request $request, AcademicPeriod $period): JsonResponse
    {
        Gate::authorize('manage', AcademicPeriod::class);

        return $this->ok(new PeriodResource($this->periods->activate($period, $request->user())));
    }

    public function close(Request $request, AcademicPeriod $period): JsonResponse
    {
        Gate::authorize('manage', AcademicPeriod::class);

        return $this->ok(new PeriodResource($this->periods->close($period, $request->user())));
    }

    public function setDates(SetPeriodDatesRequest $request, AcademicPeriod $period): JsonResponse
    {
        $program = StudyProgram::query()->findOrFail($request->integer('study_program_id'));
        $this->periods->setDates($period, $program, $request->validated('dates'), $request->user(), $request->input('reason'));

        return $this->ok(new PeriodResource($period->load('dates')));
    }
}
