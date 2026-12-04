<?php

declare(strict_types=1);

namespace App\Support;

/** Layanan luar (penyedia pembayaran) belum dikonfigurasi atau tidak tersedia (503). */
final class Unavailable extends DomainException
{
    public function status(): int
    {
        return 503;
    }
}
