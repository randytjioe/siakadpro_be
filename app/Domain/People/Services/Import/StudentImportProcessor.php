<?php

declare(strict_types=1);

namespace App\Domain\People\Services\Import;

use App\Domain\Academic\Models\StudyProgram;
use App\Domain\Identity\Models\User;
use App\Domain\People\Enums\ImportRowStatus;
use App\Domain\People\Enums\ImportType;
use App\Domain\People\Models\Lecturer;
use App\Domain\People\Models\Student;
use App\Domain\People\Services\PersonRules;
use App\Domain\People\Services\StudentService;
use Illuminate\Support\Facades\Validator;

/** Impor mahasiswa (rules/16). Kunci alami: NIM. */
final class StudentImportProcessor implements ImportRowProcessor
{
    /** @var array<string, int>|null kode prodi (huruf besar) => id */
    private ?array $programs = null;

    /** @var array<string, int>|null NIDN/NIP => id dosen aktif */
    private ?array $advisors = null;

    public function __construct(
        private readonly PersonRules $personRules,
        private readonly StudentService $students,
    ) {}

    public function type(): ImportType
    {
        return ImportType::Students;
    }

    public function columns(): array
    {
        return [
            'nim' => ['nim'],
            'name' => ['nama', 'name', 'nama_lengkap'],
            'study_program' => ['prodi', 'kode_prodi', 'program_studi', 'study_program'],
            'cohort' => ['angkatan', 'tahun_masuk', 'cohort'],
            'nik' => ['nik'],
            'mother_name' => ['nama_ibu', 'ibu_kandung', 'nama_ibu_kandung', 'mother_name'],
            'birth_date' => ['tgl_lahir', 'tanggal_lahir', 'birth_date'],
            'phone' => ['hp', 'no_hp', 'nomor_hp', 'telepon', 'phone'],
            'advisor' => ['dosen_wali', 'nidn_wali', 'wali', 'advisor'],
        ];
    }

    public function requiredColumns(): array
    {
        return ['nim', 'name', 'study_program', 'cohort'];
    }

    public function evaluate(array $row, int $rowNo, array &$seen): array
    {
        $r = array_map(fn ($v) => ($v === '' ? null : $v), $row);
        $nim = $r['nim'] ?? null;
        $errors = [];

        if ($nim !== null && isset($seen[$nim])) {
            return $this->result($nim, ImportRowStatus::Duplikat, ["Duplikat dengan baris {$seen[$nim]} pada berkas ini."], $this->display($r));
        }
        if ($nim !== null) {
            $seen[$nim] = $rowNo;
        }

        $programId = null;
        if (($r['study_program'] ?? null) !== null) {
            $programId = $this->programs()[strtoupper($r['study_program'])] ?? null;
            if ($programId === null) {
                $errors[] = "Prodi '{$r['study_program']}' tidak dikenal atau tidak aktif.";
            }
        }

        $advisorId = null;
        if (($r['advisor'] ?? null) !== null) {
            $advisorId = $this->advisors()[$r['advisor']] ?? null;
            if ($advisorId === null) {
                $errors[] = "Dosen wali '{$r['advisor']}' tidak dikenal atau tidak aktif.";
            }
        }

        $data = [
            'nim' => $nim,
            'name' => $r['name'] ?? null,
            'study_program_id' => $programId,
            'cohort' => isset($r['cohort']) && ctype_digit($r['cohort']) ? (int) $r['cohort'] : ($r['cohort'] ?? null),
            'nik' => $r['nik'] ?? null,
            'mother_name' => $r['mother_name'] ?? null,
            'birth_date' => self::date($r['birth_date'] ?? null),
            'phone' => $r['phone'] ?? null,
            'advisor_lecturer_id' => $advisorId,
        ];

        $validator = Validator::make($data, $this->personRules->student(forImport: true), [], PersonRules::attributes());
        foreach ($validator->errors()->all() as $message) {
            // Galat "prodi/dosen wali wajib" sudah dijelaskan oleh pesan tidak dikenal di atas.
            if ($programId === null && str_contains($message, 'prodi') && $errors !== []) {
                continue;
            }
            $errors[] = $message;
        }
        if ($errors !== []) {
            return $this->result($nim, ImportRowStatus::Invalid, array_values(array_unique($errors)), $data);
        }

        $existing = Student::query()->where('nim', $nim)->first();
        if ($existing === null) {
            if (User::query()->where('username', $nim)->exists()) {
                return $this->result($nim, ImportRowStatus::Invalid, ['NIM sudah dipakai sebagai username akun lain.'], $data);
            }

            return $this->result($nim, ImportRowStatus::Baru, [], $data);
        }

        if ($this->changes($existing, $data) === []) {
            return $this->result($nim, ImportRowStatus::Duplikat, ['Data sudah sama dengan yang tersimpan.'], $data);
        }

        return $this->result($nim, ImportRowStatus::Ubah, [], $data);
    }

    public function apply(array $data, User $actor): string
    {
        $existing = Student::query()->where('nim', $data['nim'])->first();
        if ($existing === null) {
            $this->students->create($data, $actor, audit: false);

            return 'dibuat';
        }

        // Mode ubah: hanya kolom yang diisi; kolom kosong tidak menimpa data.
        $filled = array_filter($data, fn ($v) => $v !== null);
        unset($filled['nim']);
        $result = $this->students->update($existing, $filled, $actor, audit: false);

        return $result['changed'] === [] ? 'dilewati' : 'diubah';
    }

    /** @return list<string> kolom yang akan berubah */
    private function changes(Student $existing, array $data): array
    {
        $changed = [];
        foreach (['name', 'study_program_id', 'cohort', 'nik', 'mother_name', 'birth_date', 'phone'] as $f) {
            if (($data[$f] ?? null) === null) {
                continue;
            }
            $old = $existing->{$f};
            $old = $old instanceof \DateTimeInterface ? $old->format('Y-m-d') : $old;
            if ((string) $old !== (string) $data[$f]) {
                $changed[] = $f;
            }
        }
        if (($data['advisor_lecturer_id'] ?? null) !== null) {
            $current = $existing->advisorAssignments()->whereNull('ends_on')->value('lecturer_id');
            if ((int) $current !== (int) $data['advisor_lecturer_id']) {
                $changed[] = 'advisor_lecturer_id';
            }
        }

        return $changed;
    }

    /** @return array<string, int> */
    private function programs(): array
    {
        return $this->programs ??= StudyProgram::query()->where('is_active', true)->pluck('id', 'code')
            ->mapWithKeys(fn ($id, $code) => [strtoupper((string) $code) => (int) $id])->all();
    }

    /** @return array<string, int> */
    private function advisors(): array
    {
        if ($this->advisors === null) {
            $this->advisors = [];
            foreach (Lecturer::query()->where('is_active', true)->get(['id', 'nidn', 'nip']) as $l) {
                foreach ([$l->nidn, $l->nip] as $identifier) {
                    if ($identifier !== null) {
                        $this->advisors[$identifier] = $l->id;
                    }
                }
            }
        }

        return $this->advisors;
    }

    /** Menerima YYYY-MM-DD atau DD/MM/YYYY atau DD-MM-YYYY. */
    private static function date(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (preg_match('#^(\d{1,2})[/-](\d{1,2})[/-](\d{4})$#', $value, $m) === 1) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }

        return $value;
    }

    /** @param  array<string, mixed>  $r */
    private function display(array $r): array
    {
        return ['nim' => $r['nim'] ?? null, 'name' => $r['name'] ?? null, 'study_program' => $r['study_program'] ?? null];
    }

    /** @return array{key: ?string, status: ImportRowStatus, errors: list<string>, data: array<string, mixed>} */
    private function result(?string $key, ImportRowStatus $status, array $errors, array $data): array
    {
        return ['key' => $key, 'status' => $status, 'errors' => array_values($errors), 'data' => $data];
    }
}
