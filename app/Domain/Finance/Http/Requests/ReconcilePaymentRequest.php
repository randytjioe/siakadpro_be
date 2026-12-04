<?php

declare(strict_types=1);

namespace App\Domain\Finance\Http\Requests;

use App\Domain\Finance\Models\Payment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** POST /payments/{id}/reconcile: `cocokkan` (butuh invoice_id) atau `tolak` (butuh catatan ≥ 5 karakter). */
class ReconcilePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('reconcile', Payment::class);
    }

    public function rules(): array
    {
        return [
            'action' => ['required', 'string', 'in:cocokkan,tolak'],
            'invoice_id' => ['nullable', 'integer', Rule::exists('invoices', 'id')],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $v) {
            $action = $this->input('action');
            if ($action === 'cocokkan' && ! $this->filled('invoice_id')) {
                $v->errors()->add('invoice_id', 'Tagihan tujuan wajib diisi untuk mencocokkan.');
            }
            if ($action === 'tolak' && mb_strlen(trim((string) $this->input('note'))) < 5) {
                $v->errors()->add('note', 'Catatan penolakan minimal 5 karakter.');
            }
        }];
    }

    public function attributes(): array
    {
        return ['action' => 'tindakan', 'invoice_id' => 'tagihan', 'note' => 'catatan'];
    }
}
