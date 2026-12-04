<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Academic\Services\AcademicRules;
use App\Domain\People\Models\ImportBatch;
use App\Support\Clock;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Menghapus baris impor (memuat data pribadi) yang lewat masa simpan (rules/16: mis. 24 jam). */
#[Signature('imports:purge')]
#[Description('Hapus batch impor CSV yang melewati masa simpan')]
class PurgeImportsCommand extends Command
{
    public function handle(AcademicRules $rules): int
    {
        $cutoff = Clock::now()->subHours($rules->int('import_retention_hours'));
        $count = ImportBatch::query()->where('created_at', '<', $cutoff)->delete();
        $this->info("Batch impor dihapus: {$count}");

        return self::SUCCESS;
    }
}
