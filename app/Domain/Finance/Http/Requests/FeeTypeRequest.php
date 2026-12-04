<?php

declare(strict_types=1);

namespace App\Domain\Finance\Http\Requests;

use App\Domain\Finance\Models\FeeType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FeeTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', FeeType::class);
    }

    public function rules(): array
    {
        $update = $this->route('fee_type') instanceof FeeType;
        $req = $update ? 'sometimes' : 'required';

        return [
            'code' => $update ? ['prohibited'] : ['required', 'string', 'regex:/^[A-Z0-9_-]{2,20}$/', Rule::unique('fee_types', 'code')],
            'name' => [$req, 'string', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return ['code' => 'kode', 'name' => 'nama', 'is_active' => 'status aktif'];
    }
}
