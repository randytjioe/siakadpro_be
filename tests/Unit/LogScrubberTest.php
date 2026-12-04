<?php

namespace Tests\Unit;

use App\Support\LogScrubber;
use PHPUnit\Framework\TestCase;

class LogScrubberTest extends TestCase
{
    public function test_kunci_sensitif_disembunyikan_di_semua_kedalaman(): void
    {
        $out = LogScrubber::scrubArray([
            'password' => 'rahasia', 'new_password' => 'x', 'token' => 't', 'plain_text_token' => 'y', 'secret' => 's', 'api_key' => 'k',
            'Authorization' => 'Bearer abc', 'nik' => '9900123456789012', 'mother_name' => 'Ibu', 'motherName' => 'Ibu', 'nama_ibu' => 'Ibu',
            'nested' => ['deep' => ['password_confirmation' => 'p', 'ok' => 'terlihat']],
        ]);

        foreach (['password', 'new_password', 'token', 'plain_text_token', 'secret', 'api_key', 'Authorization', 'nik', 'mother_name', 'motherName', 'nama_ibu'] as $k) {
            $this->assertSame(LogScrubber::MASK, $out[$k], $k);
        }
        $this->assertSame(LogScrubber::MASK, $out['nested']['deep']['password_confirmation']);
        $this->assertSame('terlihat', $out['nested']['deep']['ok']);
    }

    public function test_kunci_biasa_yang_mengandung_huruf_serupa_tidak_ikut_disembunyikan(): void
    {
        // Regresi: "dibuat" mengandung "ibu"; "nikah" mengandung "nik"; "tokoh" bukan token.
        $out = LogScrubber::scrubArray(['dibuat' => 3, 'diubah' => 2, 'nikah' => 'x', 'tokoh' => 'y', 'before' => ['a' => 1], 'reason' => 'z', 'study_program_ids' => [1]]);

        $this->assertSame(['dibuat' => 3, 'diubah' => 2, 'nikah' => 'x', 'tokoh' => 'y', 'before' => ['a' => 1], 'reason' => 'z', 'study_program_ids' => [1]], $out);
    }

    public function test_pola_nik_16_digit_token_sanctum_dan_bearer_disaring_dari_teks(): void
    {
        $text = LogScrubber::scrubString('NIK 9900123456789012 dan token 12|abcdefghijklmnopqrstuvwxyz0123456789ABCD serta Authorization: Bearer 12|abcdef.ghij');

        $this->assertStringNotContainsString('9900123456789012', $text);
        $this->assertStringNotContainsString('abcdefghijklmnopqrstuvwxyz', $text);
        $this->assertStringNotContainsString('abcdef.ghij', $text);
        $this->assertStringContainsString('Bearer '.LogScrubber::MASK, $text);
    }

    public function test_angka_biasa_tidak_disaring(): void
    {
        $this->assertSame('NIM 2311102045 dan Rp 3800000, 15 digit 123456789012345', LogScrubber::scrubString('NIM 2311102045 dan Rp 3800000, 15 digit 123456789012345'));
        $this->assertSame('digit 17: 12345678901234567', LogScrubber::scrubString('digit 17: 12345678901234567'));
    }

    public function test_nilai_bukan_string_dipertahankan(): void
    {
        $this->assertSame(['a' => 1, 'b' => true, 'c' => null, 'd' => 1.5], LogScrubber::scrubArray(['a' => 1, 'b' => true, 'c' => null, 'd' => 1.5]));
    }
}
