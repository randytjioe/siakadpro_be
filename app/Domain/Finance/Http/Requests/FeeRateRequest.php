<?php

declare(strict_types=1);

namespace App\Domain\Finance\Http\Requests;

use App\Domain\Finance\Models\FeeRate;
use App\Domain\Finance\Models\FeeType;
use App\Support\Clock;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Tarif: rupiah integer ≥ 0. Mengubah tarif hanya mengubah `amount` (kombinasi lingkup tidak dapat dipindah). */
class FeeRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', FeeType::class);
    }

    public function rules(): array
    {
        $update = $this->route('fee_rate') instanceof FeeRate;

        return [
            'fee_type_id' => $update ? ['prohibited'] : ['required', 'integer', Rule::exists('fee_types', 'id')->where('is_active', true)],
            'study_program_id' => $update ? ['prohibited'] : ['required', 'integer', Rule::exists('study_programs', 'id')->where('is_active', true)],
            'cohort' => $update ? ['prohibited'] : ['nullable', 'integer', 'between:1990,'.(Clock::campusToday()->year + 1)],
            'ukt_group' => $update ? ['prohibited'] : ['nullable', 'string', 'regex:/^[A-Za-z0-9]{1,10}$/'],
            'amount' => ['required', 'integer', 'min:0', 'max:9999999999'],
        ];
    }

    public function attributes(): array
    {
        return ['fee_type_id' => 'jenis biaya', 'study_program_id' => 'prodi', 'cohort' => 'angkatan', 'ukt_group' => 'golongan UKT', 'amount' => 'jumlah'];
    }
}
