<?php

declare(strict_types=1);

namespace App\Domain\Finance\Http\Resources;

use App\Domain\Finance\Models\FeeRate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Jenis biaya ATAU tarif (dibedakan oleh modelnya). */
class FeeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        if ($this->resource instanceof FeeRate) {
            return [
                'id' => $this->id,
                'fee_type_id' => $this->fee_type_id,
                'study_program_id' => $this->study_program_id,
                'cohort' => $this->cohort === 0 ? null : $this->cohort,
                'ukt_group' => $this->ukt_group === '' ? null : $this->ukt_group,
                'amount' => $this->amount,
            ];
        }

        return ['id' => $this->id, 'code' => $this->code, 'name' => $this->name, 'is_active' => $this->is_active];
    }
}
