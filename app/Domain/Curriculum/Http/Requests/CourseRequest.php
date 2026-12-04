<?php

declare(strict_types=1);

namespace App\Domain\Curriculum\Http\Requests;

use App\Domain\Curriculum\Enums\CourseKind;
use App\Domain\Curriculum\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CourseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', Course::class);
    }

    public function rules(): array
    {
        $update = $this->route('course') instanceof Course;
        $req = $update ? 'sometimes' : 'required';

        return [
            'code' => [$req, 'string', 'max:20', Rule::unique('courses', 'code')->ignore($this->route('course'))],
            'name' => [$req, 'string', 'max:150'],
            'credits' => [$req, 'integer', 'between:1,12'],
            'semester' => [$req, 'integer', 'between:1,14'],
            'kind' => ['sometimes', Rule::enum(CourseKind::class)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return ['code' => 'kode', 'name' => 'nama', 'credits' => 'SKS', 'semester' => 'semester', 'kind' => 'jenis', 'is_active' => 'status aktif'];
    }
}
