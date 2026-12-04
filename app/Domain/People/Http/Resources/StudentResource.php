<?php

declare(strict_types=1);

namespace App\Domain\People\Http\Resources;

use App\Domain\People\Models\Student;
use App\Support\Badge;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Kolom per peran aktif (rules/12): NIK, nama ibu, tanggal lahir dan HP hanya untuk BAAK/Super Admin.
 *
 * @mixin Student
 */
class StudentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $full = $request->user()?->can('viewSensitive', Student::class) ?? false;

        return [
            'id' => $this->id,
            'nim' => $this->nim,
            'name' => $this->name,
            'cohort' => $this->cohort,
            'status' => Badge::of($this->status),
            'study_program_id' => $this->study_program_id,
            'study_program' => $this->whenLoaded('studyProgram', fn () => ['id' => $this->studyProgram->id, 'code' => $this->studyProgram->code, 'name' => $this->studyProgram->name]),
            'advisor' => $this->whenLoaded('currentAssignment', fn () => $this->currentAssignment?->lecturer_id === null ? null : [
                'lecturer_id' => $this->currentAssignment->lecturer_id,
                'name' => $this->currentAssignment->relationLoaded('lecturer') ? $this->currentAssignment->lecturer->name : null,
            ]),
            'nik' => $this->when($full, fn () => $this->nik),
            'mother_name' => $this->when($full, fn () => $this->mother_name),
            'birth_date' => $this->when($full, fn () => $this->birth_date?->toDateString()),
            'phone' => $this->when($full, fn () => $this->phone),
        ];
    }
}
