<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/** Pembagian uang integer tanpa float (rules/07 §5): jumlah termin sama, sisa pembulatan masuk termin TERAKHIR. */
final class MoneySplit
{
    /**
     * @return list<int> n bagian; Σ bagian = $total persis
     */
    public static function equalParts(int $total, int $parts): array
    {
        if ($total < 0 || $parts < 1) {
            throw new InvalidArgumentException('Total harus ≥ 0 dan jumlah bagian ≥ 1.');
        }
        $base = intdiv($total, $parts);
        $out = array_fill(0, $parts, $base);
        $out[$parts - 1] = $total - $base * ($parts - 1);

        return $out;
    }
}
