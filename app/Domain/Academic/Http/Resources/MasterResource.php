<?php

declare(strict_types=1);

namespace App\Domain\Academic\Http\Resources;

use App\Domain\Academic\Models\Faculty;
use App\Domain\Academic\Models\Room;
use App\Domain\Academic\Models\StudyProgram;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Satu bentuk untuk fakultas, prodi, dan ruang (semuanya master sederhana). @mixin Faculty|StudyProgram|Room */
class MasterResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $base = ['id' => $this->id, 'code' => $this->code, 'name' => $this->name, 'is_active' => $this->is_active];

        return match (true) {
            $this->resource instanceof StudyProgram => $base + [
                'faculty_id' => $this->faculty_id,
                'degree' => $this->degree,
                'faculty' => $this->whenLoaded('faculty', fn () => ['id' => $this->faculty->id, 'name' => $this->faculty->name]),
            ],
            $this->resource instanceof Room => $base + ['capacity' => $this->capacity, 'kind' => $this->kind],
            default => $base,
        };
    }
}
