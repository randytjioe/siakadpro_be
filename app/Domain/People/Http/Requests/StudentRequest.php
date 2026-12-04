<?php

declare(strict_types=1);

namespace App\Domain\People\Http\Requests;

use App\Domain\People\Models\Student;
use App\Domain\People\Services\PersonRules;
use Illuminate\Foundation\Http\FormRequest;

/** POST (buat) dan PUT (ubah sebagian). NIM tidak dapat diubah. */
class StudentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', Student::class);
    }

    public function rules(): array
    {
        return app(PersonRules::class)->student(forImport: false, partial: $this->route('student') instanceof Student);
    }

    public function attributes(): array
    {
        return PersonRules::attributes();
    }
}
