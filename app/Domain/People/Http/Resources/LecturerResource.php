<?php

declare(strict_types=1);

namespace App\Domain\People\Http\Resources;

use App\Domain\People\Models\Lecturer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Lecturer */
class LecturerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'nidn' => $this->nidn,
            'nip' => $this->nip,
            'name' => $this->name,
            'is_active' => $this->is_active,
            'study_program_id' => $this->study_program_id,
            'study_program' => $this->whenLoaded('studyProgram', fn () => ['id' => $this->studyProgram->id, 'code' => $this->studyProgram->code, 'name' => $this->studyProgram->name]),
            'phone' => $this->when($request->user()?->can('manage', Lecturer::class) ?? false, fn () => $this->phone),
        ];
    }
}
