<?php

declare(strict_types=1);

namespace App\Domain\Curriculum\Http\Requests;

use App\Domain\Curriculum\Models\Cpmk;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CpmkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', Cpmk::class);
    }

    public function rules(): array
    {
        $current = $this->route('cpmk');
        $course = $current instanceof Cpmk ? $current->course_id : $this->route('course')?->id;
        $req = $current instanceof Cpmk ? 'sometimes' : 'required';

        return [
            'code' => [$req, 'string', 'max:20', Rule::unique('cpmks', 'code')->where('course_id', $course)->ignore($current)],
            'description' => [$req, 'string', 'max:1000'],
        ];
    }

    public function attributes(): array
    {
        return ['code' => 'kode CPMK', 'description' => 'deskripsi'];
    }
}
