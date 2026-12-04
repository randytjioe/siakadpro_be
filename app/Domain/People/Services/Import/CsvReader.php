<?php

declare(strict_types=1);

namespace App\Domain\People\Services\Import;

use App\Support\RuleViolation;

/** Membaca CSV UTF-8 (pemisah koma atau titik koma) menjadi baris berkunci header ternormalisasi. */
final class CsvReader
{
    /**
     * @return array{header: list<string>, rows: list<array{row_no: int, values: array<string, string>}>}
     */
    public function parse(string $content, int $maxRows): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        if ($content === '' || ! mb_check_encoding($content, 'UTF-8') || str_contains($content, "\0")) {
            throw new RuleViolation('Berkas harus berupa CSV UTF-8 yang valid.', ['file' => ['Berkas bukan CSV UTF-8 yang valid.']]);
        }

        $firstLine = strtok($content, "\r\n") ?: '';
        $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);

        $rawHeader = fgetcsv($stream, 0, $delimiter, '"', '');
        if ($rawHeader === false || $rawHeader === [null]) {
            throw new RuleViolation('Berkas kosong.', ['file' => ['Berkas tidak memiliki baris header.']]);
        }
        $header = array_map(fn ($h) => self::normalizeHeader((string) $h), $rawHeader);
        if (count($header) !== count(array_unique($header))) {
            throw new RuleViolation('Header berkas tidak valid.', ['file' => ['Terdapat nama kolom ganda pada header.']]);
        }

        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            $line++;
            if ($cells === [null] || count(array_filter($cells, fn ($c) => trim((string) $c) !== '')) === 0) {
                continue;
            }
            if (count($rows) >= $maxRows) {
                fclose($stream);
                throw new RuleViolation("Berkas melebihi batas {$maxRows} baris.", ['file' => ["Maksimum {$maxRows} baris data per berkas."]]);
            }
            $cells = array_pad(array_slice($cells, 0, count($header)), count($header), '');
            $rows[] = ['row_no' => $line, 'values' => array_combine($header, array_map(fn ($c) => trim((string) $c), $cells))];
        }
        fclose($stream);

        return ['header' => $header, 'rows' => $rows];
    }

    public static function normalizeHeader(string $header): string
    {
        $h = strtolower(trim($header));

        return trim(preg_replace('/[^a-z0-9]+/', '_', $h) ?? $h, '_');
    }
}
