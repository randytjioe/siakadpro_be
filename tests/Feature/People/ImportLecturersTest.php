<?php

namespace Tests\Feature\People;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\User;
use App\Domain\People\Models\Lecturer;
use App\Domain\People\Models\Student;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class ImportLecturersTest extends TestCase
{
    private array $campus;

    protected function setUp(): void
    {
        parent::setUp();
        $this->campus = $this->makeCampus();
        $this->signInAs(Role::Baak);
    }

    private function upload(string $content, string $type = 'lecturers')
    {
        return $this->post('/api/v1/imports/preview', ['type' => $type, 'file' => UploadedFile::fake()->createWithContent('dosen.csv', $content)], ['Accept' => 'application/json']);
    }

    private const HEADER = "nidn,nip,nama,prodi,hp\n";

    public function test_pratinjau_dosen_menandai_baru_ubah_duplikat_dan_invalid_tanpa_menulis(): void
    {
        Lecturer::factory()->create(['nidn' => '0011111111', 'name' => 'Nama Lama', 'study_program_id' => $this->campus['ti']->id]);
        Lecturer::factory()->create(['nidn' => '0022222222', 'name' => 'Sama', 'study_program_id' => $this->campus['ti']->id]);
        $before = Lecturer::query()->count();

        $res = $this->upload(self::HEADER.implode("\n", [
            '0033333333,,Dosen Baru,TI,081234567890',      // baru
            '0011111111,,Nama Baru,TI,',                   // ubah
            '0022222222,,Sama,TI,',                        // duplikat (sudah sama)
            ',198001012005011001,Hanya NIP,SI,',           // baru (NIP)
            ',,Tanpa Identitas,TI,',                       // invalid
            '12,,NIDN Pendek,TI,',                         // invalid
            '0044444444,,Prodi Asing,XX,',                 // invalid
        ]))->assertStatus(201);

        $res->assertJsonPath('data.counts.baru', 2)->assertJsonPath('data.counts.ubah', 1)
            ->assertJsonPath('data.counts.duplikat', 1)->assertJsonPath('data.counts.invalid', 3);
        $this->assertSame($before, Lecturer::query()->count());
        $this->assertDatabaseMissing('users', ['username' => '0033333333']);
    }

    public function test_terapkan_membuat_dosen_dengan_akun_dan_peran_dosen_dan_mengubah_yang_ada(): void
    {
        $existing = Lecturer::factory()->create(['nidn' => '0011111111', 'name' => 'Nama Lama', 'phone' => '081111111111', 'study_program_id' => $this->campus['ti']->id]);
        $id = $this->upload(self::HEADER."0033333333,,Dosen Baru,TI,081234567890\n0011111111,,Nama Baru,SI,\n")->json('data.id');

        $this->postJson("/api/v1/imports/{$id}/apply")->assertStatus(202)
            ->assertJsonPath('data.summary.dibuat', 1)->assertJsonPath('data.summary.diubah', 1);

        $new = Lecturer::query()->where('nidn', '0033333333')->firstOrFail();
        $user = User::query()->find($new->user_id);
        $this->assertSame([Role::Dosen], $user->roles());
        $this->assertTrue($user->must_change_password);

        $existing->refresh();
        $this->assertSame('Nama Baru', $existing->name);
        $this->assertSame($this->campus['si']->id, $existing->study_program_id);
        $this->assertSame('081111111111', $existing->phone, 'kolom kosong tidak menimpa');
    }

    public function test_akun_kaprodi_yang_sudah_ada_diberi_peran_dosen_saat_impor(): void
    {
        $kaprodi = $this->makeUser(Role::Kaprodi, ['username' => '0033333333']);
        $id = $this->upload(self::HEADER."0033333333,,Dr. Agus,TI,\n")->json('data.id');

        $this->postJson("/api/v1/imports/{$id}/apply")->assertStatus(202)->assertJsonPath('data.summary.dibuat', 1);

        $this->assertEqualsCanonicalizing([Role::Kaprodi, Role::Dosen], $kaprodi->refresh()->roles());
        $this->assertSame($kaprodi->id, Lecturer::query()->where('nidn', '0033333333')->value('user_id'));
    }

    public function test_dosen_hasil_impor_dapat_dipakai_sebagai_dosen_wali_pada_impor_mahasiswa(): void
    {
        $lecturers = $this->upload(self::HEADER."0033333333,,Dr. Wali,TI,\n")->json('data.id');
        $this->postJson("/api/v1/imports/{$lecturers}/apply")->assertStatus(202);

        $students = $this->upload("nim,nama,prodi,angkatan,dosen_wali\n2311100001,Andi,TI,2023,0033333333\n", 'students')->json('data.id');
        $this->postJson("/api/v1/imports/{$students}/apply")->assertStatus(202)->assertJsonPath('data.summary.dibuat', 1);

        $student = Student::query()->where('nim', '2311100001')->firstOrFail();
        $this->assertSame(Lecturer::query()->where('nidn', '0033333333')->value('id'), $student->advisorAssignments()->whereNull('ends_on')->value('lecturer_id'));
    }

    public function test_terapkan_dua_kali_dan_pratinjau_ulang_tidak_menggandakan_dosen(): void
    {
        $content = self::HEADER."0033333333,,Dr. Wali,TI,\n";
        $id = $this->upload($content)->json('data.id');
        $this->postJson("/api/v1/imports/{$id}/apply")->assertStatus(202);
        $this->postJson("/api/v1/imports/{$id}/apply")->assertStatus(409);

        $this->upload($content)->assertStatus(201)->assertJsonPath('data.counts.duplikat', 1);
        $this->assertSame(1, Lecturer::query()->count());
        $this->assertSame(1, User::query()->where('username', '0033333333')->count());
    }

    public function test_kolom_wajib_dosen_dan_header_alias(): void
    {
        $this->upload("nidn,nama\n0033333333,X\n")->assertStatus(422);
        $this->upload("NIDN;Nama Lengkap;Program Studi\n0033333333;Dr. Wali;ti\n")->assertStatus(201)->assertJsonPath('data.counts.baru', 1);
    }
}
