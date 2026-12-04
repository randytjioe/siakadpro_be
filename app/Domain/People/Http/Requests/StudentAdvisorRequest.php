<?php

declare(strict_types=1);

namespace App\Domain\People\Http\Requests;

use App\Domain\People\Models\Student;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StudentAdvisorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', Student::class);
    }

    public function rules(): array
    {
        return ['lecturer_id' => ['required', 'integer', Rule::exists('lecturers', 'id')]];
    }

    public function attributes(): array
    {
        return ['lecturer_id' => 'dosen wali'];
    }
}
