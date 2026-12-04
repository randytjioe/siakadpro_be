<?php

declare(strict_types=1);

namespace App\Domain\Finance\Http\Requests;

use App\Domain\Finance\Models\Invoice;
use App\Support\Clock;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /invoices/generate (+ pratinjau lewat GET: `due_date` tidak wajib). */
class GenerateInvoicesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', Invoice::class);
    }

    public function rules(): array
    {
        $preview = $this->isMethod('GET');

        return [
            'academic_period_id' => ['required', 'integer', Rule::exists('academic_periods', 'id')],
            'fee_type_id' => ['required', 'integer', Rule::exists('fee_types', 'id')->where('is_active', true)],
            'study_program_id' => ['nullable', 'integer', Rule::exists('study_programs', 'id')],
            'cohort' => ['nullable', 'integer', 'between:1990,'.(Clock::campusToday()->year + 1)],
            'due_date' => [$preview ? 'sometimes' : 'required', 'date_format:Y-m-d'],
        ];
    }

    public function attributes(): array
    {
        return ['academic_period_id' => 'periode', 'fee_type_id' => 'jenis biaya', 'study_program_id' => 'prodi', 'cohort' => 'angkatan', 'due_date' => 'jatuh tempo'];
    }
}
