<?php

declare(strict_types=1);

namespace App\Domain\Finance\Enums;

/** Status pekerjaan generate tagihan massal: antre -> berjalan -> selesai | gagal. */
enum GenerationRunStatus: string
{
    case Antre = 'antre';
    case Berjalan = 'berjalan';
    case Selesai = 'selesai';
    case Gagal = 'gagal';

    public function label(): string
    {
        return match ($this) {
            self::Antre => 'Dalam antrean',
            self::Berjalan => 'Berjalan',
            self::Selesai => 'Selesai',
            self::Gagal => 'Gagal',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Antre => 'muted',
            self::Berjalan => 'info',
            self::Selesai => 'ok',
            self::Gagal => 'danger',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Antre => 'clock',
            self::Berjalan => 'refresh',
            self::Selesai => 'check',
            self::Gagal => 'x',
        };
    }
}
