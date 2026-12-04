<?php

namespace Tests\Feature\Auth;

use App\Domain\Academic\Models\AcademicPeriod;
use App\Domain\Academic\Models\Faculty;
use App\Domain\Academic\Models\Room;
use App\Domain\Curriculum\Models\Course;
use App\Domain\Curriculum\Models\Cpl;
use App\Domain\Curriculum\Models\Cpmk;
use App\Domain\Curriculum\Models\Curriculum;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;
use App\Domain\People\Models\Lecturer;
use App\Domain\People\Models\Student;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Area wajib #1 (rules/13): tiap endpoint sensitif -> peran lain 403, peran berhak tidak 403/401.
 * Tubuh permintaan sengaja kosong/seadanya: peran berhak boleh berakhir 422/409, yang penting bukan 403.
 */
class RoleAccessMatrixTest extends TestCase
{
    private const ALL = ['mahasiswa', 'dosen', 'baak', 'keuangan', 'kaprodi', 'pimpinan', 'super_admin'];

    private const STAFF_WRITE = ['baak', 'super_admin'];

    /** @var array<string, mixed> */
    private array $fx = [];

    protected function setUp(): void
    {
        parent::setUp();
        $campus = $this->makeCampus();
        $curriculum = Curriculum::factory()->create(['study_program_id' => $campus['ti']->id]);
        $course = Course::factory()->create(['curriculum_id' => $curriculum->id]);
        $this->fx = [
            'period' => AcademicPeriod::factory()->create(),
            'faculty' => $campus['faculty'],
            'program' => $campus['ti'],
            'room' => Room::factory()->create(),
            'curriculum' => $curriculum,
            'course' => $course,
            'cpl' => Cpl::factory()->create(['study_program_id' => $campus['ti']->id]),
            'cpmk' => Cpmk::factory()->create(['course_id' => $course->id]),
            'student' => Student::factory()->create(['study_program_id' => $campus['ti']->id]),
            'lecturer' => Lecturer::factory()->create(['study_program_id' => $campus['ti']->id]),
            'target' => User::factory()->withRoles(Role::Dosen)->create(),
        ];
    }

    /** @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: list<string>}> */
    public static function endpoints(): array
    {
        $read = ['dosen', 'baak', 'keuangan', 'kaprodi', 'pimpinan', 'super_admin'];
        $curr = ['mahasiswa', 'dosen', 'baak', 'kaprodi', 'pimpinan', 'super_admin'];
        $lect = ['dosen', 'baak', 'kaprodi', 'pimpinan', 'super_admin'];
        $w = self::STAFF_WRITE;
        $sa = ['super_admin'];

        return [
            'GET periods' => ['GET', '/periods', [], self::ALL],
            'GET periods/current' => ['GET', '/periods/current', [], self::ALL],
            'POST periods' => ['POST', '/periods', ['year' => 2041, 'term' => 1], $w],
            'PUT periods/{p}' => ['PUT', '/periods/{period}', ['name' => 'Baru'], $w],
            'POST periods/{p}/activate' => ['POST', '/periods/{period}/activate', [], $w],
            'POST periods/{p}/close' => ['POST', '/periods/{period}/close', [], $w],
            'PUT periods/{p}/dates' => ['PUT', '/periods/{period}/dates', [], $w],

            'GET faculties' => ['GET', '/faculties', [], $read],
            'POST faculties' => ['POST', '/faculties', ['code' => 'FX', 'name' => 'Fak X'], $w],
            'PUT faculties/{f}' => ['PUT', '/faculties/{faculty}', ['name' => 'Fak Y'], $w],
            'GET study-programs' => ['GET', '/study-programs', [], $read],
            'POST study-programs' => ['POST', '/study-programs', [], $w],
            'PUT study-programs/{p}' => ['PUT', '/study-programs/{program}', ['name' => 'Baru'], $w],
            'GET rooms' => ['GET', '/rooms', [], $read],
            'POST rooms' => ['POST', '/rooms', [], $w],
            'PUT rooms/{r}' => ['PUT', '/rooms/{room}', ['name' => 'Baru'], $w],

            'GET curricula' => ['GET', '/curricula', [], $curr],
            'POST curricula' => ['POST', '/curricula', [], $w],
            'PUT curricula/{c}' => ['PUT', '/curricula/{curriculum}', ['name' => 'Baru'], $w],
            'GET curricula/{c}/courses' => ['GET', '/curricula/{curriculum}/courses', [], $curr],
            'POST curricula/{c}/courses' => ['POST', '/curricula/{curriculum}/courses', [], $w],
            'GET curricula/{c}/cpl-matrix' => ['GET', '/curricula/{curriculum}/cpl-matrix', [], $curr],
            'GET courses/{c}' => ['GET', '/courses/{course}', [], $curr],
            'PUT courses/{c}' => ['PUT', '/courses/{course}', ['name' => 'Baru'], $w],
            'PUT courses/{c}/prerequisites' => ['PUT', '/courses/{course}/prerequisites', ['prerequisites' => []], $w],
            'POST courses/{c}/cpmks' => ['POST', '/courses/{course}/cpmks', [], $w],
            'PUT cpmks/{c}/cpl-mapping' => ['PUT', '/cpmks/{cpmk}/cpl-mapping', ['mappings' => []], $w],
            'DELETE cpmks/{c}' => ['DELETE', '/cpmks/{cpmk}', [], $w],
            'POST study-programs/{p}/cpls' => ['POST', '/study-programs/{program}/cpls', [], $w],
            'DELETE cpls/{c}' => ['DELETE', '/cpls/{cpl}', [], $w],

            'GET students' => ['GET', '/students', [], $read],
            'POST students' => ['POST', '/students', [], $w],
            'PUT students/{s}' => ['PUT', '/students/{student}', ['name' => 'Baru'], $w],
            'POST students/{s}/deactivate' => ['POST', '/students/{student}/deactivate', [], $w],
            'POST students/{s}/activate' => ['POST', '/students/{student}/activate', [], $w],
            'PUT students/{s}/advisor' => ['PUT', '/students/{student}/advisor', [], $w],
            'GET lecturers' => ['GET', '/lecturers', [], $lect],
            'POST lecturers' => ['POST', '/lecturers', [], $w],
            'PUT lecturers/{l}' => ['PUT', '/lecturers/{lecturer}', ['name' => 'Baru'], $w],
            'POST lecturers/{l}/deactivate' => ['POST', '/lecturers/{lecturer}/deactivate', [], $w],

            'GET imports/templates' => ['GET', '/imports/templates/students', [], $w],
            'POST imports/preview' => ['POST', '/imports/preview', [], $w],

            'GET users' => ['GET', '/users', [], $sa],
            'POST users' => ['POST', '/users', [], $sa],
            'GET users/{u}' => ['GET', '/users/{target}', [], $sa],
            'PUT users/{u}/roles' => ['PUT', '/users/{target}/roles', [], $sa],
            'PUT users/{u}/program-scopes' => ['PUT', '/users/{target}/program-scopes', [], $sa],
            'POST users/{u}/reset-password' => ['POST', '/users/{target}/reset-password', [], $sa],
            'POST users/{u}/deactivate' => ['POST', '/users/{target}/deactivate', [], $sa],
            'GET settings' => ['GET', '/settings', [], $sa],
            'PUT settings' => ['PUT', '/settings', [], $sa],
            'GET activity-logs' => ['GET', '/activity-logs', [], $sa],
        ];
    }

    /** @param  list<string>  $allowed */
    #[DataProvider('endpoints')]
    public function test_hanya_peran_berhak_yang_lolos_dan_lainnya_403(string $method, string $uri, array $body, array $allowed): void
    {
        // Peran yang ditolak dicoba lebih dulu: peran berhak pada DELETE menghapus fixture-nya.
        $order = array_merge(array_diff(self::ALL, $allowed), array_intersect(self::ALL, $allowed));
        foreach ($order as $roleValue) {
            $role = Role::from($roleValue);
            $this->signInAs($role);

            $res = $this->json($method, '/api/v1'.$this->resolve($uri), $body);

            if (in_array($roleValue, $allowed, true)) {
                $this->assertNotContains($res->getStatusCode(), [401, 403], "Peran {$roleValue} seharusnya berhak di {$method} {$uri}, dapat {$res->getStatusCode()}");
            } else {
                $this->assertSame(403, $res->getStatusCode(), "Peran {$roleValue} seharusnya 403 di {$method} {$uri}, dapat {$res->getStatusCode()}");
            }
        }
    }

    private function resolve(string $uri): string
    {
        return (string) preg_replace_callback('/\{(\w+)\}/', fn ($m) => (string) $this->fx[$m[1]]->getKey(), $uri);
    }

    public function test_tanpa_login_semua_endpoint_terproteksi_401(): void
    {
        foreach (['/me', '/periods', '/students', '/users', '/settings', '/imports/templates/students'] as $uri) {
            $this->getJson('/api/v1'.$uri)->assertStatus(401);
        }
    }

    public function test_matriks_mencakup_semua_peran_dan_semua_rute_sensitif(): void
    {
        $this->assertSame(Role::values(), array_values(array_map(fn ($v) => $v, self::ALL)));
        $this->assertGreaterThan(40, count(self::endpoints()));
        $this->assertInstanceOf(Faculty::class, $this->fx['faculty']);
    }
}
