<?php

namespace Tests\Unit;

use App\Support\MoneySplit;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class MoneySplitTest extends TestCase
{
    public function test_sisa_pembulatan_masuk_termin_terakhir(): void
    {
        $this->assertSame([1_266_666, 1_266_666, 1_266_668], MoneySplit::equalParts(3_800_000, 3));
        $this->assertSame([100, 100], MoneySplit::equalParts(200, 2));
        $this->assertSame([3, 3, 4], MoneySplit::equalParts(10, 3));
        $this->assertSame([7], MoneySplit::equalParts(7, 1));
    }

    public function test_jumlah_bagian_selalu_sama_dengan_total_dan_semua_integer(): void
    {
        mt_srand(2026);
        for ($i = 0; $i < 500; $i++) {
            $total = mt_rand(0, 20_000_000);
            $parts = mt_rand(1, 12);
            $split = MoneySplit::equalParts($total, $parts);

            $this->assertCount($parts, $split);
            $this->assertSame($total, array_sum($split), "Σ bagian harus = total ($total / $parts)");
            foreach ($split as $part) {
                $this->assertIsInt($part);
                $this->assertGreaterThanOrEqual(0, $part);
            }
            // Hanya termin terakhir yang boleh berbeda, dan tidak lebih kecil.
            $this->assertSame(array_fill(0, $parts - 1, $split[0]), array_slice($split, 0, $parts - 1));
            $this->assertGreaterThanOrEqual($split[0], $split[$parts - 1]);
        }
    }

    public function test_masukan_tidak_sah_ditolak(): void
    {
        $this->expectException(InvalidArgumentException::class);
        MoneySplit::equalParts(1000, 0);
    }

    public function test_total_negatif_ditolak(): void
    {
        $this->expectException(InvalidArgumentException::class);
        MoneySplit::equalParts(-1, 2);
    }
}
