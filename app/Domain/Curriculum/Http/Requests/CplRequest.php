<?php

declare(strict_types=1);

namespace App\Domain\Curriculum\Http\Requests;

use App\Domain\Curriculum\Models\Cpl;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CplRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', Cpl::class);
    }

    public function rules(): array
    {
        $current = $this->route('cpl');
        $program = $current instanceof Cpl ? $current->study_program_id : $this->route('study_program')?->id;
        $req = $current instanceof Cpl ? 'sometimes' : 'required';

        return [
            'code' => [$req, 'string', 'max:20', Rule::unique('cpls', 'code')->where('study_program_id', $program)->ignore($current)],
            'description' => [$req, 'string', 'max:1000'],
        ];
    }

    public function attributes(): array
    {
        return ['code' => 'kode CPL', 'description' => 'deskripsi'];
    }
}
