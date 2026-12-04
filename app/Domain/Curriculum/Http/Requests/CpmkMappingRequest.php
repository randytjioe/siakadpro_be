<?php

declare(strict_types=1);

namespace App\Domain\Curriculum\Http\Requests;

use App\Domain\Curriculum\Models\Cpmk;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CpmkMappingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', Cpmk::class);
    }

    public function rules(): array
    {
        return [
            'mappings' => ['present', 'array', 'max:20'],
            'mappings.*.cpl_id' => ['required', 'integer', Rule::exists('cpls', 'id')],
            'mappings.*.weight' => ['required', 'integer', 'between:1,100'],
        ];
    }

    public function attributes(): array
    {
        return ['mappings' => 'pemetaan', 'mappings.*.cpl_id' => 'CPL', 'mappings.*.weight' => 'bobot'];
    }
}
