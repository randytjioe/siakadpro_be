<?php

declare(strict_types=1);

namespace App\Domain\Curriculum\Http\Requests;

use App\Domain\Curriculum\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PrerequisitesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', Course::class);
    }

    public function rules(): array
    {
        return [
            'prerequisites' => ['present', 'array', 'max:20'],
            'prerequisites.*.prerequisite_id' => ['required', 'integer', Rule::exists('courses', 'id')],
            'prerequisites.*.min_grade' => ['sometimes', 'string', 'max:3'],
            'prerequisites.*.allow_concurrent' => ['sometimes', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return [
            'prerequisites' => 'prasyarat', 'prerequisites.*.prerequisite_id' => 'mata kuliah prasyarat',
            'prerequisites.*.min_grade' => 'nilai minimum', 'prerequisites.*.allow_concurrent' => 'boleh bersamaan',
        ];
    }
}
