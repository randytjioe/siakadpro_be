<?php

namespace Database\Factories;

use App\Domain\Academic\Models\AcademicPeriod;
use App\Domain\Finance\Enums\InvoiceStatus;
use App\Domain\Finance\Models\FeeType;
use App\Domain\Finance\Models\Invoice;
use App\Domain\People\Models\Student;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Invoice> */
class InvoiceFactory extends Factory
{
    protected $model = Invoice::class;

    public function definition(): array
    {
        return [
            'student_id' => Student::factory(),
            'academic_period_id' => AcademicPeriod::factory(),
            'fee_type_id' => FeeType::factory(),
            'description' => 'UKT Ganjil 2026/2027',
            'amount' => 3_800_000,
            'due_date' => '2026-11-30',
            'status' => InvoiceStatus::BelumBayar,
        ];
    }

    public function status(InvoiceStatus $status): static
    {
        return $this->state(['status' => $status]);
    }
}
