<?php

declare(strict_types=1);

namespace App\Domain\People\Http\Resources;

use App\Domain\People\Models\ImportBatch;
use App\Support\Badge;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ImportBatch */
class ImportBatchResource extends JsonResource
{
    /** @param  array<string, int>|null  $counts */
    public function __construct($resource, private readonly ?array $counts = null)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'type' => Badge::of($this->type),
            'status' => Badge::of($this->status),
            'original_name' => $this->original_name,
            'total_rows' => $this->total_rows,
            'processed_rows' => $this->processed_rows,
            'counts' => $this->counts,
            'summary' => $this->summary,
            'created_at' => $this->created_at?->toIso8601String(),
            'applied_at' => $this->applied_at?->toIso8601String(),
        ];
    }
}
