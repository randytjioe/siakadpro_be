<?php

declare(strict_types=1);

namespace App\Domain\Curriculum\Http\Requests;

use App\Domain\Curriculum\Models\Curriculum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CurriculumRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', Curriculum::class);
    }

    public function rules(): array
    {
        $update = $this->route('curriculum') instanceof Curriculum;
        $req = $update ? 'sometimes' : 'required';

        return [
            'study_program_id' => $update ? ['prohibited'] : ['required', 'integer', Rule::exists('study_programs', 'id')],
            'code' => [$req, 'string', 'max:20', Rule::unique('curricula', 'code')->ignore($this->route('curriculum'))],
            'name' => [$req, 'string', 'max:150'],
            'effective_from_year' => [$req, 'integer', 'between:1990,2100'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return ['study_program_id' => 'prodi', 'code' => 'kode', 'name' => 'nama', 'effective_from_year' => 'berlaku untuk angkatan mulai', 'is_active' => 'status aktif'];
    }
}
