<?php

declare(strict_types=1);

namespace App\Domain\Identity\Http\Requests;

use App\Domain\Identity\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserScopesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', User::class);
    }

    public function rules(): array
    {
        return [
            'study_program_ids' => ['present', 'array'],
            'study_program_ids.*' => ['integer', 'distinct', Rule::exists('study_programs', 'id')],
        ];
    }

    public function attributes(): array
    {
        return ['study_program_ids' => 'prodi', 'study_program_ids.*' => 'prodi'];
    }
}
