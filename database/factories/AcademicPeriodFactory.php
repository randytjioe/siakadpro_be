<?php

namespace Database\Factories;

use App\Domain\Academic\Enums\PeriodStatus;
use App\Domain\Academic\Models\AcademicPeriod;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AcademicPeriod> */
class AcademicPeriodFactory extends Factory
{
    protected $model = AcademicPeriod::class;

    public function definition(): array
    {
        $year = fake()->unique()->numberBetween(2030, 2090);
        $term = fake()->numberBetween(1, 2);

        return [
            'code' => $year.$term,
            'name' => ($term === 1 ? 'Ganjil' : 'Genap').' '.$year.'/'.($year + 1),
            'year' => $year,
            'term' => $term,
            'status' => PeriodStatus::Draft,
        ];
    }

    public function status(PeriodStatus $status): static
    {
        return $this->state(['status' => $status]);
    }
}
