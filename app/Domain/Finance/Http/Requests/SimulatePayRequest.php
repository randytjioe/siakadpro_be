<?php

declare(strict_types=1);

namespace App\Domain\Finance\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST /simulator/invoices/{id}/pay. Otorisasi objek di controller (Policy simulatePay). */
class SimulatePayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['amount' => ['nullable', 'integer', 'min:1', 'max:9999999999']];
    }

    public function attributes(): array
    {
        return ['amount' => 'jumlah'];
    }
}
