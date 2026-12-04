<?php

declare(strict_types=1);

namespace App\Domain\Academic\Http\Requests;

use App\Domain\Academic\Models\Faculty;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Dipakai untuk POST (buat) dan PUT (ubah sebagian). */
class FacultyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', Faculty::class);
    }

    public function rules(): array
    {
        $update = $this->route('faculty') instanceof Faculty;
        $req = $update ? 'sometimes' : 'required';

        return [
            'code' => [$req, 'string', 'max:20', Rule::unique('faculties', 'code')->ignore($this->route('faculty'))],
            'name' => [$req, 'string', 'max:150'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return ['code' => 'kode', 'name' => 'nama', 'is_active' => 'status aktif'];
    }
}
