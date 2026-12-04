<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Finance\Models\FeeRate;
use App\Domain\People\Models\Student;
use Illuminate\Support\Collection;

/**
 * Memilih tarif untuk satu mahasiswa. Kecocokan paling spesifik menang: angkatan + golongan > angkatan > golongan > umum prodi.
 * Tidak ada tarif cocok = null (dilaporkan, bukan dilewati diam-diam).
 */
final class FeeRateResolver
{
    /** @return Collection<int, FeeRate> semua tarif satu jenis biaya (dimuat sekali untuk generate massal) */
    public function ratesFor(int $feeTypeId): Collection
    {
        return FeeRate::query()->where('fee_type_id', $feeTypeId)->get();
    }

    /** @param  Collection<int, FeeRate>  $rates */
    public function resolve(Collection $rates, Student $student): ?FeeRate
    {
        $group = (string) ($student->ukt_group ?? '');
        $best = null;
        $bestScore = -1;

        foreach ($rates as $rate) {
            if ($rate->study_program_id !== $student->study_program_id) {
                continue;
            }
            $cohortMatch = $rate->cohort === $student->cohort;
            $groupMatch = $group !== '' && $rate->ukt_group === $group;
            if (($rate->cohort !== 0 && ! $cohortMatch) || ($rate->ukt_group !== '' && ! $groupMatch)) {
                continue;
            }
            $score = ($cohortMatch ? 2 : 0) + ($groupMatch ? 1 : 0);
            if ($score > $bestScore) {
                $best = $rate;
                $bestScore = $score;
            }
        }

        return $best;
    }
}
