<?php

declare(strict_types=1);

namespace App\Domain\People\Http\Resources;

use App\Domain\People\Models\ImportRow;
use App\Support\Badge;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ImportRow */
class ImportRowResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $data = $this->data;
        if (! empty($data['nik'])) {
            $data['nik'] = str_repeat('*', 12).substr((string) $data['nik'], -4);
        }
        unset($data['mother_name']);

        return [
            'row_no' => $this->row_no,
            'key' => $this->key,
            'status' => Badge::of($this->status),
            'errors' => $this->errors ?? [],
            'result' => $this->result,
            'data' => $data,
        ];
    }
}
