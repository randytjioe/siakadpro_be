<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Menyaring rahasia dari log dan properti audit (rules/12): token, secret, password, NIK 16 digit.
 */
final class LogScrubber
{
    public const MASK = '[disembunyikan]';

    /** Potongan nama kunci yang cukup dikenali dengan "mengandung" (cukup panjang, tidak ambigu). */
    private const SUBSTRING_KEYS = ['password', 'passwd', 'secret', 'token', 'authorization', 'api_key', 'apikey'];

    /** Kata utuh pada nama kunci (dipisah _ - spasi). Dicocokkan utuh agar "dibuat" tidak terkena "ibu". */
    private const WORD_KEYS = ['nik', 'ibu', 'mother', 'kk'];

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public static function scrubArray(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && self::isSensitiveKey($key)) {
                $out[$key] = self::MASK;

                continue;
            }
            $out[$key] = is_array($value) ? self::scrubArray($value) : (is_string($value) ? self::scrubString($value) : $value);
        }

        return $out;
    }

    public static function scrubString(string $text): string
    {
        // Authorization: Bearer xxx / token Sanctum "id|plain"
        $text = preg_replace('/Bearer\s+[A-Za-z0-9|._\-]+/i', 'Bearer '.self::MASK, $text) ?? $text;
        $text = preg_replace('/\b\d+\|[A-Za-z0-9]{20,}\b/', self::MASK, $text) ?? $text;

        // NIK: 16 digit berurutan (mis. 3201010101010001)
        return preg_replace('/(?<!\d)\d{16}(?!\d)/', self::MASK, $text) ?? $text;
    }

    public static function isSensitiveKey(string $key): bool
    {
        $k = strtolower($key);
        foreach (self::SUBSTRING_KEYS as $needle) {
            if (str_contains($k, $needle)) {
                return true;
            }
        }
        // camelCase -> snake_case lalu pecah per kata: "motherName" -> mother, name
        $words = preg_split('/[^a-z0-9]+/', strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $key))) ?: [];

        return array_intersect($words, self::WORD_KEYS) !== [];
    }
}
