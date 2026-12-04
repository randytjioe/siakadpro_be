<?php

declare(strict_types=1);

namespace App\Domain\Academic\Http\Requests;

use App\Domain\Academic\Enums\PeriodDateType;
use App\Domain\Academic\Models\AcademicPeriod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SetPeriodDatesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', AcademicPeriod::class);
    }

    public function rules(): array
    {
        return [
            'study_program_id' => ['required', 'integer', Rule::exists('study_programs', 'id')],
            'dates' => ['required', 'array', 'min:1'],
            'dates.*.type' => ['required', 'string', Rule::in(PeriodDateType::values())],
            'dates.*.starts_on' => ['required', 'date_format:Y-m-d'],
            'dates.*.ends_on' => ['required', 'date_format:Y-m-d'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function attributes(): array
    {
        return [
            'study_program_id' => 'prodi', 'dates' => 'tanggal', 'dates.*.type' => 'jenis tanggal',
            'dates.*.starts_on' => 'tanggal mulai', 'dates.*.ends_on' => 'tanggal selesai', 'reason' => 'alasan',
        ];
    }
}
