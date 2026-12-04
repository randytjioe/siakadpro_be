<?php

declare(strict_types=1);

namespace App\Domain\Finance\Http\Requests;

use App\Domain\Finance\Models\Invoice;
use Illuminate\Foundation\Http\FormRequest;

/** Mode otomatis (`terms` + `first_due_date`) atau mode eksplisit (`installments`). */
class InstallmentPlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', Invoice::class);
    }

    public function rules(): array
    {
        return [
            'terms' => ['required_without:installments', 'integer', 'between:2,12'],
            'first_due_date' => ['required_without:installments', 'date_format:Y-m-d'],
            'interval_days' => ['sometimes', 'integer', 'between:1,120'],
            'installments' => ['required_without:terms', 'array', 'min:2', 'max:12'],
            'installments.*.amount' => ['required', 'integer', 'min:1'],
            'installments.*.due_date' => ['required', 'date_format:Y-m-d'],
        ];
    }

    public function attributes(): array
    {
        return ['terms' => 'jumlah termin', 'first_due_date' => 'jatuh tempo pertama', 'interval_days' => 'jarak hari', 'installments' => 'termin', 'installments.*.amount' => 'jumlah termin', 'installments.*.due_date' => 'jatuh tempo termin'];
    }
}
