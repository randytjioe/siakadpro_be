<?php

declare(strict_types=1);

namespace App\Domain\Finance\Http\Requests;

use App\Domain\Finance\Models\FeeType;
use Illuminate\Foundation\Http\FormRequest;

/** PUT /students/{id}/ukt-group (keuangan, Super Admin). null = tanpa golongan. */
class StudentGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', FeeType::class);
    }

    public function rules(): array
    {
        return ['ukt_group' => ['present', 'nullable', 'string', 'regex:/^[A-Za-z0-9]{1,10}$/']];
    }

    public function attributes(): array
    {
        return ['ukt_group' => 'golongan UKT'];
    }
}
