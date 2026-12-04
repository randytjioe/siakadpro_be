<?php

declare(strict_types=1);

namespace App\Domain\Academic\Http\Requests;

use App\Domain\Academic\Models\Setting;
use App\Domain\Academic\Services\AcademicRules;
use Illuminate\Foundation\Http\FormRequest;

class UpdateSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', Setting::class);
    }

    public function rules(): array
    {
        $rules = ['settings' => ['required', 'array', 'min:1']];
        foreach (AcademicRules::validationRules() as $key => $rule) {
            $rules['settings.'.$key] = $rule;
        }

        return $rules;
    }

    /** Kunci yang tidak dikenal ditolak, bukan diabaikan diam-diam. */
    public function after(): array
    {
        return [function ($validator) {
            $unknown = array_diff(array_keys((array) $this->input('settings', [])), AcademicRules::keys());
            foreach ($unknown as $key) {
                $validator->errors()->add('settings.'.$key, "Pengaturan '{$key}' tidak dikenal.");
            }
        }];
    }

    public function attributes(): array
    {
        return ['settings' => 'pengaturan'];
    }
}
