<?php

declare(strict_types=1);

namespace App\Domain\Classes\Http\Requests;

use App\Domain\Classes\Models\CourseClass;
use Illuminate\Foundation\Http\FormRequest;

/** PUT /classes/{id}/meetings: mengganti seluruh jadwal mingguan satu kelas. */
class MeetingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', CourseClass::class);
    }

    public function rules(): array
    {
        return ClassRequest::meetingRules('present');
    }

    public function attributes(): array
    {
        return (new ClassRequest)->attributes();
    }
}
