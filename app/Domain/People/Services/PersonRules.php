<?php

declare(strict_types=1);

namespace App\Domain\People\Services;

use App\Domain\Academic\Services\AcademicRules;
use App\Support\Clock;
use Illuminate\Validation\Rule;

/**
 * Aturan validasi mahasiswa/dosen, SATU sumber untuk Form Request dan impor CSV (rules/16).
 * Pola identitas dibaca dari AcademicRules (bukan konstanta).
 */
final class PersonRules
{
    public function __construct(private readonly AcademicRules $rules) {}

    /**
     * @param  bool  $forImport  tanpa `unique` (impor menentukan baru/ubah sendiri)
     * @return array<string, array<int, mixed>>
     */
    public function student(bool $forImport = false, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'nim' => $forImport
                ? [$required, 'string', 'regex:'.$this->rules->pattern('nim')]
                : ($partial ? ['prohibited'] : ['required', 'string', 'regex:'.$this->rules->pattern('nim'), Rule::unique('students', 'nim')]),
            'name' => [$required, 'string', 'max:150'],
            'study_program_id' => [$required, 'integer', Rule::exists('study_programs', 'id')->where('is_active', true)],
            'cohort' => [$required, 'integer', 'between:1990,'.(Clock::campusToday()->year + 1)],
            'nik' => ['nullable', 'string', 'regex:/^\d{16}$/'],
            'mother_name' => ['nullable', 'string', 'max:150'],
            'birth_date' => ['nullable', 'date_format:Y-m-d', 'before:today'],
            'phone' => ['nullable', 'string', 'regex:'.$this->rules->pattern('phone')],
            'advisor_lecturer_id' => ['nullable', 'integer', Rule::exists('lecturers', 'id')->where('is_active', true)],
        ];
    }

    /** @return array<string, array<int, mixed>> */
    public function lecturer(bool $forImport = false, ?int $ignoreId = null, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';
        $nidnUnique = $forImport ? [] : [Rule::unique('lecturers', 'nidn')->ignore($ignoreId)];
        $nipUnique = $forImport ? [] : [Rule::unique('lecturers', 'nip')->ignore($ignoreId)];

        return [
            'nidn' => array_merge(['nullable', 'string', 'regex:'.$this->rules->pattern('nidn')], $nidnUnique, $partial ? [] : ['required_without:nip']),
            'nip' => array_merge(['nullable', 'string', 'regex:'.$this->rules->pattern('nip')], $nipUnique),
            'name' => [$required, 'string', 'max:150'],
            'study_program_id' => [$required, 'integer', Rule::exists('study_programs', 'id')->where('is_active', true)],
            'phone' => ['nullable', 'string', 'regex:'.$this->rules->pattern('phone')],
        ];
    }

    /** Nama atribut Indonesia untuk pesan galat. @return array<string, string> */
    public static function attributes(): array
    {
        return [
            'nim' => 'NIM', 'name' => 'nama', 'study_program_id' => 'prodi', 'cohort' => 'angkatan',
            'nik' => 'NIK', 'mother_name' => 'nama ibu kandung', 'birth_date' => 'tanggal lahir',
            'phone' => 'nomor HP', 'advisor_lecturer_id' => 'dosen wali', 'nidn' => 'NIDN', 'nip' => 'NIP',
        ];
    }
}
