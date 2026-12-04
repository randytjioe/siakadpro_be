<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Finance\Models\FeeRate;
use App\Domain\Finance\Models\FeeType;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\ActivityLogger;
use App\Domain\People\Models\Student;
use App\Support\RuleViolation;

/**
 * Jenis biaya dan tarif (rules/07 §1). Mengubah tarif TIDAK mengubah tagihan lama: tagihan menyimpan snapshot `amount`.
 */
final class FeeService
{
    public function __construct(private readonly ActivityLogger $audit) {}

    /** @param  array{code: string, name: string, is_active?: bool}  $data */
    public function createType(array $data, User $actor): FeeType
    {
        $type = FeeType::create($data)->refresh();
        $this->audit->record('fees.type_created', $actor, $type, ['after' => $type->only(['code', 'name', 'is_active'])]);

        return $type;
    }

    /** @param  array<string, mixed>  $data */
    public function updateType(FeeType $type, array $data, User $actor): FeeType
    {
        $before = $type->only(array_keys($data));
        $type->update($data);
        $this->audit->record('fees.type_updated', $actor, $type, ['before' => $before, 'after' => $type->only(array_keys($data))]);

        return $type;
    }

    /** @param  array{fee_type_id: int, study_program_id: int, cohort?: int, ukt_group?: string|null, amount: int}  $data */
    public function createRate(array $data, User $actor): FeeRate
    {
        $data['cohort'] = (int) ($data['cohort'] ?? 0);
        $data['ukt_group'] = (string) ($data['ukt_group'] ?? '');
        $this->assertScopeFree($data, null);

        $rate = FeeRate::create($data)->refresh();
        $this->audit->record('fees.rate_created', $actor, $rate, ['after' => $rate->only(['fee_type_id', 'study_program_id', 'cohort', 'ukt_group', 'amount'])]);

        return $rate;
    }

    public function updateRate(FeeRate $rate, int $amount, User $actor): FeeRate
    {
        $before = ['amount' => $rate->amount];
        $rate->update(['amount' => $amount]);
        // Tagihan yang sudah ada tidak disentuh sama sekali (snapshot).
        $this->audit->record('fees.rate_updated', $actor, $rate, ['before' => $before, 'after' => ['amount' => $rate->amount]]);

        return $rate;
    }

    /** Golongan UKT mahasiswa (null/'' = tanpa golongan). Hanya memengaruhi tagihan yang digenerate sesudahnya. */
    public function setStudentGroup(Student $student, ?string $group, User $actor): Student
    {
        $before = ['ukt_group' => $student->ukt_group];
        $student->forceFill(['ukt_group' => $group === '' ? null : $group])->save();
        $this->audit->record('fees.student_group_set', $actor, $student, ['before' => $before, 'after' => ['ukt_group' => $student->ukt_group]]);

        return $student;
    }

    /** @param  array{fee_type_id: int, study_program_id: int, cohort: int, ukt_group: string}  $data */
    private function assertScopeFree(array $data, ?int $ignoreId): void
    {
        $exists = FeeRate::query()
            ->where('fee_type_id', $data['fee_type_id'])->where('study_program_id', $data['study_program_id'])
            ->where('cohort', $data['cohort'])->where('ukt_group', $data['ukt_group'])
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();
        if ($exists) {
            throw new RuleViolation('Data tidak valid.', ['study_program_id' => ['Tarif untuk kombinasi jenis biaya, prodi, angkatan, dan golongan ini sudah ada.']]);
        }
    }
}
