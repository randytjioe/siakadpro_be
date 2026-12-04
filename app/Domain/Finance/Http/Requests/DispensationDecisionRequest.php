<?php

declare(strict_types=1);

namespace App\Domain\Finance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /dispensations/{id}/decide. Hak per tahap dan lingkup dipaksa di DispensationService. */
class DispensationDecisionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'decision' => ['required', 'string', 'in:setuju,tolak'],
            'note' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function attributes(): array
    {
        return ['decision' => 'keputusan', 'note' => 'catatan'];
    }
}
