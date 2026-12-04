<?php

declare(strict_types=1);

namespace App\Domain\Academic\Http\Requests;

use App\Domain\Academic\Models\StudyProgram;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StudyProgramRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', StudyProgram::class);
    }

    public function rules(): array
    {
        $update = $this->route('study_program') instanceof StudyProgram;
        $req = $update ? 'sometimes' : 'required';

        return [
            'faculty_id' => [$req, 'integer', Rule::exists('faculties', 'id')],
            'code' => [$req, 'string', 'max:20', Rule::unique('study_programs', 'code')->ignore($this->route('study_program'))],
            'name' => [$req, 'string', 'max:150'],
            'degree' => ['sometimes', 'string', 'max:10'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return ['faculty_id' => 'fakultas', 'code' => 'kode', 'name' => 'nama', 'degree' => 'jenjang', 'is_active' => 'status aktif'];
    }
}
