<?php

namespace Tests;

use App\Domain\Academic\Models\Faculty;
use App\Domain\Academic\Models\StudyProgram;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Carbon;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Waktu dibekukan: Jumat 30 Okt 2026 10.00 WIB. Test tidak bergantung pada waktu nyata (rules/13).
        Carbon::setTestNow('2026-10-30 03:00:00');
    }

    /** @param  Role|list<Role>  $roles */
    protected function makeUser(Role|array $roles, array $attributes = []): User
    {
        return User::factory()->withRoles($roles)->create($attributes);
    }

    /**
     * Masuk sebagai $role dengan TOKEN Sanctum nyata yang membawa peran aktif (sama seperti login).
     * Memanggil ulang mengganti pengguna/peran pada permintaan berikutnya.
     */
    protected function signInAs(Role $role, ?User $user = null): User
    {
        $user ??= $this->makeUser($role);
        $this->useToken($user, $role);

        return $user;
    }

    protected function useToken(User $user, Role $role): string
    {
        $new = $user->createToken('test');
        $new->accessToken->forceFill(['active_role' => $role->value])->save();
        // Guard Sanctum menyimpan pengguna dari permintaan sebelumnya; lupakan agar token baru dipakai.
        $this->app['auth']->forgetGuards();
        $this->withToken($new->plainTextToken);

        return $new->plainTextToken;
    }

    private int $campusCalls = 0;

    /**
     * Fakultas + dua prodi (TI, SI). Pemanggilan berikutnya memakai kode bersufiks agar tetap unik.
     *
     * @return array{faculty: Faculty, ti: StudyProgram, si: StudyProgram}
     */
    protected function makeCampus(): array
    {
        $n = ++$this->campusCalls;
        $suffix = $n === 1 ? '' : (string) $n;
        $faculty = Faculty::factory()->create(['code' => 'FIK'.$suffix]);

        return [
            'faculty' => $faculty,
            'ti' => StudyProgram::factory()->create(['faculty_id' => $faculty->id, 'code' => 'TI'.$suffix, 'name' => 'Teknik Informatika']),
            'si' => StudyProgram::factory()->create(['faculty_id' => $faculty->id, 'code' => 'SI'.$suffix, 'name' => 'Sistem Informasi']),
        ];
    }
}
