<?php

declare(strict_types=1);

namespace App\Domain\Identity\Services;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\Notification;
use App\Domain\Identity\Models\User;
use App\Support\Clock;

/**
 * Satu pintu membuat notifikasi dalam-aplikasi (rules/18). Isi tidak boleh memuat nilai, NIK, atau nomor VA penuh.
 */
final class NotificationService
{
    /** @param  array<string, mixed>  $data */
    public function notify(int $userId, string $type, string $title, string $body, array $data = []): void
    {
        $this->notifyMany([$userId], $type, $title, $body, $data);
    }

    /**
     * Sisip massal (satu query per potongan) untuk generate tagihan dan pengingat.
     *
     * @param  list<int>  $userIds
     * @param  array<string, mixed>  $data
     */
    public function notifyMany(array $userIds, string $type, string $title, string $body, array $data = []): void
    {
        $userIds = array_values(array_unique(array_filter($userIds)));
        if ($userIds === []) {
            return;
        }
        $now = Clock::now();
        $json = $data === [] ? null : json_encode($data, JSON_UNESCAPED_UNICODE);
        foreach (array_chunk($userIds, 500) as $chunk) {
            Notification::query()->insert(array_map(fn (int $id) => [
                'user_id' => $id, 'type' => $type, 'title' => $title, 'body' => $body, 'data' => $json,
                'read_at' => null, 'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
        }
    }

    /**
     * Penerima untuk satu peran (pengguna aktif). Kaprodi dapat dibatasi ke prodi tertentu.
     *
     * @return list<int>
     */
    public function userIdsForRole(Role $role, ?int $studyProgramId = null): array
    {
        return User::query()
            ->where('is_active', true)
            ->whereHas('roleAssignments', fn ($q) => $q->where('role', $role->value))
            ->when($role === Role::Kaprodi && $studyProgramId !== null, fn ($q) => $q->whereHas('studyPrograms', fn ($p) => $p->where('study_programs.id', $studyProgramId)))
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
