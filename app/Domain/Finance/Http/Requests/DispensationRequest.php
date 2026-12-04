<?php

declare(strict_types=1);

namespace App\Domain\Finance\Http\Requests;

use App\Domain\Finance\Models\Dispensation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /dispensations (mahasiswa). */
class DispensationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', Dispensation::class);
    }

    public function rules(): array
    {
        return [
            'invoice_id' => ['required', 'integer', Rule::exists('invoices', 'id')],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'requested_due_date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    public function attributes(): array
    {
        return ['invoice_id' => 'tagihan', 'reason' => 'alasan', 'requested_due_date' => 'jatuh tempo yang diminta'];
    }
}
