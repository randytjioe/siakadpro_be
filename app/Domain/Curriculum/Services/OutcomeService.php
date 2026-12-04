<?php

declare(strict_types=1);

namespace App\Domain\Curriculum\Services;

use App\Domain\Academic\Models\StudyProgram;
use App\Domain\Curriculum\Models\Course;
use App\Domain\Curriculum\Models\Cpl;
use App\Domain\Curriculum\Models\Cpmk;
use App\Domain\Curriculum\Models\Curriculum;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\ActivityLogger;
use App\Support\Conflict;
use App\Support\RuleViolation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** CPL per prodi, CPMK per MK, pemetaan CPMK->CPL berbobot, dan matriks CPL x MK (rules/06 §2). */
final class OutcomeService
{
    public function __construct(private readonly ActivityLogger $audit) {}

    public function createCpl(StudyProgram $program, array $data, User $actor): Cpl
    {
        $cpl = Cpl::create($data + ['study_program_id' => $program->id]);
        $this->audit->record('cpls.created', $actor, $cpl, ['after' => $data]);

        return $cpl;
    }

    public function updateCpl(Cpl $cpl, array $data, User $actor): Cpl
    {
        $before = $cpl->only(array_keys($data));
        $cpl->update($data);
        $this->audit->record('cpls.updated', $actor, $cpl, ['before' => $before, 'after' => $data]);

        return $cpl;
    }

    public function deleteCpl(Cpl $cpl, User $actor): void
    {
        if ($cpl->cpmks()->exists()) {
            throw new Conflict('CPL masih dipetakan oleh CPMK. Lepas pemetaan terlebih dahulu.');
        }
        $this->audit->record('cpls.deleted', $actor, $cpl, ['code' => $cpl->code]);
        $cpl->delete();
    }

    public function createCpmk(Course $course, array $data, User $actor): Cpmk
    {
        $cpmk = $course->cpmks()->create($data);
        $this->audit->record('cpmks.created', $actor, $cpmk, ['after' => $data]);

        return $cpmk;
    }

    public function updateCpmk(Cpmk $cpmk, array $data, User $actor): Cpmk
    {
        $before = $cpmk->only(array_keys($data));
        $cpmk->update($data);
        $this->audit->record('cpmks.updated', $actor, $cpmk, ['before' => $before, 'after' => $data]);

        return $cpmk;
    }

    /** CPMK yang sudah dipakai komponen nilai tidak boleh dihapus (rules/06 §2). */
    public function deleteCpmk(Cpmk $cpmk, User $actor): void
    {
        if ($this->usedByGradeComponent($cpmk)) {
            throw new Conflict('CPMK sudah dipakai komponen nilai dan tidak dapat dihapus.');
        }
        DB::transaction(function () use ($cpmk, $actor) {
            $this->audit->record('cpmks.deleted', $actor, $cpmk, ['code' => $cpmk->code]);
            $cpmk->cpls()->detach();
            $cpmk->delete();
        });
    }

    /**
     * Mengganti pemetaan CPMK -> CPL. Bobot tiap pemetaan 1..100 dan jumlah per CPMK tidak melebihi 100.
     *
     * @param  list<array{cpl_id: int, weight: int}>  $mappings
     */
    public function mapCpmk(Cpmk $cpmk, array $mappings, User $actor): Cpmk
    {
        $program = Curriculum::query()->findOrFail($cpmk->course()->value('curriculum_id'))->study_program_id;

        $ids = array_map(fn ($m) => (int) $m['cpl_id'], $mappings);
        if (count($ids) !== count(array_unique($ids))) {
            throw new RuleViolation('Data tidak valid.', ['mappings' => ['CPL duplikat.']]);
        }
        $cpls = Cpl::query()->whereIn('id', $ids)->get()->keyBy('id');
        foreach ($mappings as $i => $m) {
            $cpl = $cpls->get((int) $m['cpl_id']);
            if ($cpl === null || $cpl->study_program_id !== $program) {
                throw new RuleViolation('Data tidak valid.', ["mappings.$i.cpl_id" => ['CPL harus milik prodi yang sama dengan mata kuliah.']]);
            }
        }
        if (array_sum(array_map(fn ($m) => (int) $m['weight'], $mappings)) > 100) {
            throw new RuleViolation('Data tidak valid.', ['mappings' => ['Jumlah bobot pemetaan satu CPMK tidak boleh melebihi 100.']]);
        }

        $before = $this->mapping($cpmk);
        $cpmk->cpls()->sync(collect($mappings)->mapWithKeys(
            fn ($m) => [(int) $m['cpl_id'] => ['weight' => (int) $m['weight']]],
        )->all());
        $this->audit->record('cpmks.mapped', $actor, $cpmk, ['before' => $before, 'after' => $this->mapping($cpmk)]);

        return $cpmk->load('cpls');
    }

    /**
     * Matriks CPL x MK dihitung dari pemetaan: sel = jumlah CPMK MK itu yang dipetakan ke CPL dan total bobotnya.
     *
     * @return array{cpls: list<array<string, mixed>>, courses: list<array<string, mixed>>}
     */
    public function matrix(Curriculum $curriculum): array
    {
        $cpls = Cpl::query()->where('study_program_id', $curriculum->study_program_id)->orderBy('code')->get();
        $courses = Course::query()->where('curriculum_id', $curriculum->id)->orderBy('semester')->orderBy('code')->get();

        $rows = DB::table('cpmk_cpl')
            ->join('cpmks', 'cpmks.id', '=', 'cpmk_cpl.cpmk_id')
            ->join('courses', 'courses.id', '=', 'cpmks.course_id')
            ->where('courses.curriculum_id', $curriculum->id)
            ->groupBy('cpmks.course_id', 'cpmk_cpl.cpl_id')
            ->selectRaw('cpmks.course_id as course_id, cpmk_cpl.cpl_id as cpl_id, COUNT(*) as cpmk_count, SUM(cpmk_cpl.weight) as total_weight')
            ->get()->groupBy('course_id');

        return [
            'cpls' => $cpls->map(fn (Cpl $c) => ['id' => $c->id, 'code' => $c->code, 'description' => $c->description])->all(),
            'courses' => $courses->map(function (Course $course) use ($cpls, $rows) {
                $cells = ($rows->get($course->id) ?? collect())->keyBy('cpl_id');

                return [
                    'id' => $course->id,
                    'code' => $course->code,
                    'name' => $course->name,
                    'semester' => $course->semester,
                    'credits' => $course->credits,
                    'cells' => $cpls->mapWithKeys(fn (Cpl $cpl) => [$cpl->code => $cells->has($cpl->id) ? [
                        'cpmk_count' => (int) $cells[$cpl->id]->cpmk_count,
                        'total_weight' => (int) $cells[$cpl->id]->total_weight,
                    ] : null])->all(),
                ];
            })->all(),
        ];
    }

    private function usedByGradeComponent(Cpmk $cpmk): bool
    {
        // Tabel komponen nilai baru ada di sesi 4; sebelum itu tidak mungkin terpakai.
        return Schema::hasTable('grade_components')
            && DB::table('grade_components')->where('cpmk_id', $cpmk->id)->exists();
    }

    /** @return list<array{cpl_id: int, weight: int}> */
    private function mapping(Cpmk $cpmk): array
    {
        return $cpmk->cpls()->orderBy('cpls.id')->get()
            ->map(fn (Cpl $c) => ['cpl_id' => $c->id, 'weight' => (int) $c->pivot->weight])->all();
    }
}
