<?php

declare(strict_types=1);

namespace App\Domain\Curriculum\Http\Resources;

use App\Domain\Curriculum\Models\Cpl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Cpl */
class CplResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'study_program_id' => $this->study_program_id,
            'code' => $this->code,
            'description' => $this->description,
        ];
    }
}
