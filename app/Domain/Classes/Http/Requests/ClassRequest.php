<?php

declare(strict_types=1);

namespace App\Domain\Classes\Http\Requests;

use App\Domain\Classes\Models\CourseClass;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST (buat) dan PUT (ubah sebagian). Periode dan mata kuliah tidak dapat dipindah setelah dibuat. */
class ClassRequest extends FormRequest
{
    public const TIME = '/^([01]\d|2[0-3]):[0-5]\d$/';

    public function authorize(): bool
    {
        return $this->user()->can('manage', CourseClass::class);
    }

    public function rules(): array
    {
        $class = $this->route('class');
        $update = $class instanceof CourseClass;
        $req = $update ? 'sometimes' : 'required';

        $rules = [
            'section' => [$req, 'string', 'regex:/^[A-Z0-9]{1,5}$/', Rule::unique('classes', 'section')
                ->where('academic_period_id', $update ? $class->academic_period_id : $this->input('academic_period_id'))
                ->where('course_id', $update ? $class->course_id : $this->input('course_id'))
                ->ignore($update ? $class->id : null)],
            'capacity' => [$req, 'integer', 'between:1,500'],
            'lecturer_ids' => [$req, 'array', 'min:1', 'max:6'],
            'lecturer_ids.*' => ['integer', 'distinct', Rule::exists('lecturers', 'id')->where('is_active', true)],
            'coordinator_id' => ['sometimes', 'nullable', 'integer'],
            'is_active' => ['sometimes', 'boolean'],
        ] + self::meetingRules($update ? 'sometimes' : 'sometimes');

        if (! $update) {
            $rules['academic_period_id'] = ['required', 'integer', Rule::exists('academic_periods', 'id')];
            $rules['course_id'] = ['required', 'integer', Rule::exists('courses', 'id')];
        } else {
            $rules['academic_period_id'] = ['prohibited'];
            $rules['course_id'] = ['prohibited'];
        }

        return $rules;
    }

    /** @return array<string, array<int, mixed>> */
    public static function meetingRules(string $presence = 'required'): array
    {
        return [
            'meetings' => [$presence, 'array', 'max:7'],
            'meetings.*.day' => ['required', 'integer', 'between:1,7'],
            'meetings.*.starts_at' => ['required', 'string', 'regex:'.self::TIME],
            'meetings.*.ends_at' => ['required', 'string', 'regex:'.self::TIME],
            'meetings.*.room_id' => ['required', 'integer', Rule::exists('rooms', 'id')->where('is_active', true)],
        ];
    }

    public function attributes(): array
    {
        return [
            'academic_period_id' => 'periode', 'course_id' => 'mata kuliah', 'section' => 'seksi', 'capacity' => 'kapasitas',
            'lecturer_ids' => 'dosen pengampu', 'lecturer_ids.*' => 'dosen pengampu', 'coordinator_id' => 'koordinator',
            'meetings' => 'pertemuan', 'meetings.*.day' => 'hari', 'meetings.*.starts_at' => 'jam mulai',
            'meetings.*.ends_at' => 'jam selesai', 'meetings.*.room_id' => 'ruang',
        ];
    }
}
