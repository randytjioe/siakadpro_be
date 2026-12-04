<?php

declare(strict_types=1);

namespace App\Domain\People\Http\Requests;

use App\Domain\People\Models\Lecturer;
use App\Domain\People\Services\PersonRules;
use Illuminate\Foundation\Http\FormRequest;

class LecturerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', Lecturer::class);
    }

    public function rules(): array
    {
        $current = $this->route('lecturer');

        return app(PersonRules::class)->lecturer(
            forImport: false,
            ignoreId: $current instanceof Lecturer ? $current->id : null,
            partial: $current instanceof Lecturer,
        );
    }

    public function attributes(): array
    {
        return PersonRules::attributes();
    }
}
