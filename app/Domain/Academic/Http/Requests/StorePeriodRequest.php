<?php

declare(strict_types=1);

namespace App\Domain\Academic\Http\Requests;

use App\Domain\Academic\Models\AcademicPeriod;
use Illuminate\Foundation\Http\FormRequest;

class StorePeriodRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', AcademicPeriod::class);
    }

    public function rules(): array
    {
        return [
            'year' => ['required', 'integer', 'between:2000,2100'],
            'term' => ['required', 'integer', 'in:1,2'],
        ];
    }

    public function attributes(): array
    {
        return ['year' => 'tahun', 'term' => 'semester'];
    }
}
