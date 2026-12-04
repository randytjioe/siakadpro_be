<?php

declare(strict_types=1);

namespace App\Domain\People\Services;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccountProvisioner;
use App\Domain\Identity\Services\ActivityLogger;
use App\Domain\People\Models\Lecturer;
use App\Support\Conflict;
use App\Support\RuleViolation;
use Illuminate\Support\Facades\DB;

final class LecturerService
{
    public function __construct(
        private readonly AccountProvisioner $accounts,
        private readonly ActivityLogger $audit,
    ) {}

    /**
     * Membuat dosen + akun. Bila username (NIDN/NIP) sudah dipakai akun yang TIDAK terhubung ke dosen lain,
     * akun itu dipakai dan diberi peran dosen (mis. kaprodi yang juga mengajar).
     */
    public function create(array $data, User $actor, bool $audit = true): Lecturer
    {
        return DB::transaction(function () use ($data, $actor, $audit) {
            $username = (string) ($data['nidn'] ?? $data['nip']);
            $existing = User::query()->where('username', $username)->first();

            if ($existing !== null) {
                if ($existing->lecturer()->exists() || $existing->student()->exists()) {
                    throw new RuleViolation('Data tidak valid.', ['nidn' => ['Username sudah dipakai akun lain.']]);
                }
                $this->accounts->grant($existing, Role::Dosen);
                $user = $existing;
            } else {
                $user = $this->accounts->createFor($username, $data['name'], Role::Dosen);
            }

            $lecturer = Lecturer::create([
                'user_id' => $user->id,
                'study_program_id' => $data['study_program_id'],
                'nidn' => $data['nidn'] ?? null,
                'nip' => $data['nip'] ?? null,
                'name' => $data['name'],
                'phone' => $data['phone'] ?? null,
                'is_active' => true,
            ]);
            if ($audit) {
                $this->audit->record('lecturers.created', $actor, $lecturer, ['after' => $data]);
            }

            return $lecturer;
        });
    }

    /** @return array{lecturer: Lecturer, changed: list<string>} */
    public function update(Lecturer $lecturer, array $data, User $actor, bool $audit = true): array
    {
        $before = [];
        $after = [];
        foreach (['name', 'study_program_id', 'nidn', 'nip', 'phone'] as $f) {
            if (array_key_exists($f, $data) && (string) $lecturer->{$f} !== (string) $data[$f]) {
                $before[$f] = $lecturer->{$f};
                $after[$f] = $data[$f];
            }
        }
        if ($after !== []) {
            DB::transaction(function () use ($lecturer, $after) {
                $lecturer->update($after);
                if (isset($after['name'])) {
                    $lecturer->loadMissing('user')->user?->update(['name' => $after['name']]);
                }
            });
            if ($audit) {
                $this->audit->record('lecturers.updated', $actor, $lecturer, ['before' => $before, 'after' => $after]);
            }
        }

        return ['lecturer' => $lecturer->refresh(), 'changed' => array_keys($after)];
    }

    public function setActive(Lecturer $lecturer, bool $active, User $actor): Lecturer
    {
        if (! $active && $lecturer->user_id === $actor->id) {
            throw new Conflict('Anda tidak dapat menonaktifkan akun sendiri.');
        }
        DB::transaction(function () use ($lecturer, $active, $actor) {
            $lecturer->update(['is_active' => $active]);
            // Akun login hanya dinonaktifkan bila dosen ini satu-satunya peran akunnya.
            $user = $lecturer->user()->first();
            if ($user !== null && count($user->roles()) === 1) {
                $user->update(['is_active' => $active]);
                if (! $active) {
                    $user->tokens()->delete();
                }
            }
            $this->audit->record($active ? 'lecturers.activated' : 'lecturers.deactivated', $actor, $lecturer);
        });

        return $lecturer->refresh();
    }
}
