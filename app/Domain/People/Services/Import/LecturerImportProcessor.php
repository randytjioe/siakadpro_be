<?php

declare(strict_types=1);

namespace App\Domain\People\Services\Import;

use App\Domain\Academic\Models\StudyProgram;
use App\Domain\Identity\Models\User;
use App\Domain\People\Enums\ImportRowStatus;
use App\Domain\People\Enums\ImportType;
use App\Domain\People\Models\Lecturer;
use App\Domain\People\Services\LecturerService;
use App\Domain\People\Services\PersonRules;
use Illuminate\Support\Facades\Validator;

/** Impor dosen (rules/16). Kunci alami: NIDN, atau NIP bila tanpa NIDN. */
final class LecturerImportProcessor implements ImportRowProcessor
{
    /** @var array<string, int>|null */
    private ?array $programs = null;

    public function __construct(
        private readonly PersonRules $personRules,
        private readonly LecturerService $lecturers,
    ) {}

    public function type(): ImportType
    {
        return ImportType::Lecturers;
    }

    public function columns(): array
    {
        return [
            'nidn' => ['nidn'],
            'nip' => ['nip'],
            'name' => ['nama', 'name', 'nama_lengkap'],
            'study_program' => ['prodi', 'kode_prodi', 'program_studi', 'study_program'],
            'phone' => ['hp', 'no_hp', 'nomor_hp', 'telepon', 'phone'],
        ];
    }

    public function requiredColumns(): array
    {
        return ['name', 'study_program'];
    }

    public function evaluate(array $row, int $rowNo, array &$seen): array
    {
        $r = array_map(fn ($v) => ($v === '' ? null : $v), $row);
        $key = $r['nidn'] ?? $r['nip'] ?? null;

        if ($key !== null && isset($seen[$key])) {
            return $this->result($key, ImportRowStatus::Duplikat, ["Duplikat dengan baris {$seen[$key]} pada berkas ini."], $r);
        }
        if ($key !== null) {
            $seen[$key] = $rowNo;
        }

        $errors = [];
        $programId = null;
        if (($r['study_program'] ?? null) !== null) {
            $programId = $this->programs()[strtoupper($r['study_program'])] ?? null;
            if ($programId === null) {
                $errors[] = "Prodi '{$r['study_program']}' tidak dikenal atau tidak aktif.";
            }
        }

        $data = [
            'nidn' => $r['nidn'] ?? null,
            'nip' => $r['nip'] ?? null,
            'name' => $r['name'] ?? null,
            'study_program_id' => $programId,
            'phone' => $r['phone'] ?? null,
        ];

        $validator = Validator::make($data, $this->personRules->lecturer(forImport: true), [], PersonRules::attributes());
        foreach ($validator->errors()->all() as $message) {
            if ($programId === null && str_contains($message, 'prodi') && $errors !== []) {
                continue;
            }
            $errors[] = $message;
        }
        if ($errors !== []) {
            return $this->result($key, ImportRowStatus::Invalid, array_values(array_unique($errors)), $data);
        }

        $existing = $this->find($data);
        if ($existing === null) {
            if (User::query()->where('username', $key)->whereHas('lecturer')->exists()) {
                return $this->result($key, ImportRowStatus::Invalid, ['NIDN/NIP sudah dipakai akun dosen lain.'], $data);
            }

            return $this->result($key, ImportRowStatus::Baru, [], $data);
        }

        return $this->changes($existing, $data) === []
            ? $this->result($key, ImportRowStatus::Duplikat, ['Data sudah sama dengan yang tersimpan.'], $data)
            : $this->result($key, ImportRowStatus::Ubah, [], $data);
    }

    public function apply(array $data, User $actor): string
    {
        $existing = $this->find($data);
        if ($existing === null) {
            $this->lecturers->create($data, $actor, audit: false);

            return 'dibuat';
        }

        $filled = array_filter($data, fn ($v) => $v !== null);
        $result = $this->lecturers->update($existing, $filled, $actor, audit: false);

        return $result['changed'] === [] ? 'dilewati' : 'diubah';
    }

    private function find(array $data): ?Lecturer
    {
        return Lecturer::query()
            ->when($data['nidn'] ?? null, fn ($q, $v) => $q->where('nidn', $v))
            ->when(($data['nidn'] ?? null) === null && ($data['nip'] ?? null) !== null, fn ($q) => $q->where('nip', $data['nip']))
            ->first();
    }

    /** @return list<string> */
    private function changes(Lecturer $existing, array $data): array
    {
        $changed = [];
        foreach (['name', 'study_program_id', 'nidn', 'nip', 'phone'] as $f) {
            if (($data[$f] ?? null) !== null && (string) $existing->{$f} !== (string) $data[$f]) {
                $changed[] = $f;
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

    /** @return array{key: ?string, status: ImportRowStatus, errors: list<string>, data: array<string, mixed>} */
    private function result(?string $key, ImportRowStatus $status, array $errors, array $data): array
    {
        return ['key' => $key, 'status' => $status, 'errors' => array_values($errors), 'data' => $data];
    }
}
