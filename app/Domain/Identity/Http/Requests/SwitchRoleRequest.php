<?php

declare(strict_types=1);

namespace App\Domain\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SwitchRoleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** Nilai peran yang tidak dimiliki ditolak di Service (403), bukan di validasi (422). */
    public function rules(): array
    {
        return ['role' => ['required', 'string', 'max:30']];
    }

    public function attributes(): array
    {
        return ['role' => 'peran'];
    }
}
