<?php

declare(strict_types=1);

namespace App\Domain\Finance\Http\Requests;

use App\Domain\Finance\Models\Invoice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /invoices: tagihan tambahan satu mahasiswa atau kelompok. */
class ExtraInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', Invoice::class);
    }

    public function rules(): array
    {
        return [
            'student_ids' => ['required', 'array', 'min:1', 'max:500'],
            'student_ids.*' => ['integer', 'distinct', Rule::exists('students', 'id')],
            'fee_type_id' => ['required', 'integer', Rule::exists('fee_types', 'id')->where('is_active', true)],
            'amount' => ['required', 'integer', 'min:1', 'max:9999999999'],
            'due_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'description' => ['nullable', 'string', 'max:200'],
            'academic_period_id' => ['nullable', 'integer', Rule::exists('academic_periods', 'id')],
        ];
    }

    public function attributes(): array
    {
        return [
            'student_ids' => 'mahasiswa', 'student_ids.*' => 'mahasiswa', 'fee_type_id' => 'jenis biaya', 'amount' => 'jumlah',
            'due_date' => 'jatuh tempo', 'reason' => 'alasan', 'description' => 'keterangan', 'academic_period_id' => 'periode',
        ];
    }
}
