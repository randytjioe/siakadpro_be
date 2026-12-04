<?php

declare(strict_types=1);

namespace App\Domain\People\Services\Import;

use App\Domain\Identity\Models\User;
use App\Domain\People\Enums\ImportRowStatus;
use App\Domain\People\Enums\ImportType;

/** Satu jenis impor: pemetaan kolom, evaluasi baris TANPA menulis, dan penerapan satu baris. */
interface ImportRowProcessor
{
    public function type(): ImportType;

    /** @return array<string, list<string>> nama kanonik => alias header (sudah ternormalisasi) */
    public function columns(): array;

    /** @return list<string> kolom kanonik yang harus ada di header */
    public function requiredColumns(): array;

    /**
     * Mengevaluasi satu baris (kunci kanonik). TIDAK boleh menulis ke tabel domain.
     *
     * @param  array<string, string>  $row
     * @param  array<string, int>  $seen  kunci => nomor baris pertama (diisi pemroses)
     * @return array{key: ?string, status: ImportRowStatus, errors: list<string>, data: array<string, mixed>}
     */
    public function evaluate(array $row, int $rowNo, array &$seen): array;

    /**
     * Menerapkan satu baris berstatus baru/ubah.
     *
     * @param  array<string, mixed>  $data
     * @return 'dibuat'|'diubah'|'dilewati'
     */
    public function apply(array $data, User $actor): string;
}
