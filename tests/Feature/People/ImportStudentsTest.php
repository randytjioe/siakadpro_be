<?php

namespace Tests\Feature\People;

use App\Domain\Academic\Models\Setting;
use App\Domain\Academic\Services\AcademicRules;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\ActivityLog;
use App\Domain\Identity\Models\RoleAssignment;
use App\Domain\Identity\Models\User;
use App\Domain\People\Enums\ImportBatchStatus;
use App\Domain\People\Models\AdvisorAssignment;
use App\Domain\People\Models\ImportBatch;
use App\Domain\People\Models\Lecturer;
use App\Domain\People\Models\Student;
use App\Jobs\ApplyImportBatchJob;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ImportStudentsTest extends TestCase
{
    private const HEADER = ['nim', 'nama', 'prodi', 'angkatan', 'nik', 'nama_ibu', 'tgl_lahir', 'hp', 'dosen_wali'];

    private array $campus;

    protected function setUp(): void
    {
        parent::setUp();
        $this->campus = $this->makeCampus();
        $this->signInAs(Role::Baak);
    }

    /** @param  list<list<string>>  $rows */
    private function csv(array $rows, array $header = self::HEADER, string $delimiter = ','): string
    {
        $h = fopen('php://memory', 'w+');
        fputcsv($h, $header, $delimiter, '"', '');
        foreach ($rows as $row) {
            fputcsv($h, $row, $delimiter, '"', '');
        }
        rewind($h);

        return (string) stream_get_contents($h);
    }

    private function row(string $nim, string $name = 'Mahasiswa', array $over = []): array
    {
        return array_values(array_replace([
            'nim' => $nim, 'nama' => $name, 'prodi' => 'TI', 'angkatan' => '2023',
            'nik' => '', 'nama_ibu' => '', 'tgl_lahir' => '', 'hp' => '', 'dosen_wali' => '',
        ], $over));
    }

    private function upload(string $content, string $name = 'mahasiswa.csv', string $type = 'students')
    {
        return $this->post('/api/v1/imports/preview', ['type' => $type, 'file' => UploadedFile::fake()->createWithContent($name, $content)], ['Accept' => 'application/json']);
    }

    private function preview(array $rows, array $header = self::HEADER)
    {
        return $this->upload($this->csv($rows, $header));
    }

    private function applied(string $id): void
    {
        $this->postJson("/api/v1/imports/{$id}/apply")->assertStatus(202);
    }

    // ---------- langkah 1: pratinjau ----------

    public function test_pratinjau_tidak_menulis_ke_tabel_domain(): void
    {
        $before = [Student::query()->count(), User::query()->count(), AdvisorAssignment::query()->count()];

        $res = $this->preview([$this->row('2311100001'), $this->row('2311100002'), $this->row('2311100003')])->assertStatus(201);

        $this->assertSame($before, [Student::query()->count(), User::query()->count(), AdvisorAssignment::query()->count()]);
        $res->assertJsonPath('data.status.value', 'siap')->assertJsonPath('data.total_rows', 3)
            ->assertJsonPath('data.counts.baru', 3)->assertJsonPath('data.counts.invalid', 0);
        $this->assertDatabaseCount('import_batches', 1);
        $this->assertDatabaseCount('import_rows', 3);
    }

    public function test_pratinjau_melaporkan_baris_tidak_valid_beserta_alasan_per_baris(): void
    {
        $res = $this->preview([
            $this->row('2311100001', 'Valid'),
            $this->row('2311100002', 'NIK Salah', ['nik' => '12345']),
            $this->row('2311100003', 'Prodi Asing', ['prodi' => 'XX']),
            $this->row('2311100004', '', []),
            $this->row('12', 'NIM Pendek'),
            $this->row('2311100006', 'HP Salah', ['hp' => '555']),
            $this->row('2311100007', 'Lahir Masa Depan', ['tgl_lahir' => '2099-01-01']),
            $this->row('2311100008', 'Wali Asing', ['dosen_wali' => '0000000000']),
            $this->row('2311100009', 'Angkatan Teks', ['angkatan' => 'dua ribu']),
        ])->assertStatus(201);

        $res->assertJsonPath('data.counts.baru', 1)->assertJsonPath('data.counts.invalid', 8);
        $id = $res->json('data.id');
        $rows = collect($this->getJson("/api/v1/imports/{$id}/rows?per_page=50")->assertOk()->json('data'))->keyBy('row_no');

        $this->assertStringContainsString('NIK', $rows[3]['errors'][0]);
        $this->assertSame("Prodi 'XX' tidak dikenal atau tidak aktif.", $rows[4]['errors'][0]);
        $this->assertStringContainsString('nama', $rows[5]['errors'][0]);
        $this->assertStringContainsString('NIM', $rows[6]['errors'][0]);
        $this->assertStringContainsString('HP', $rows[7]['errors'][0]);
        $this->assertStringContainsString('tanggal lahir', $rows[8]['errors'][0]);
        $this->assertStringContainsString("Dosen wali '0000000000'", $rows[9]['errors'][0]);
        $this->assertStringContainsString('angkatan', $rows[10]['errors'][0]);
        $this->assertSame('invalid', $rows[3]['status']['value']);
        $this->assertSame('baru', $rows[2]['status']['value']);
    }

    public function test_nomor_baris_mengikuti_baris_berkas_dengan_header_di_baris_1(): void
    {
        $id = $this->preview([$this->row('2311100001'), $this->row('2311100002')])->json('data.id');

        $rows = $this->getJson("/api/v1/imports/{$id}/rows")->json('data');

        $this->assertSame([2, 3], array_column($rows, 'row_no'));
    }

    public function test_duplikat_nim_di_dalam_berkas_ditandai_pada_kemunculan_berikutnya(): void
    {
        $res = $this->preview([$this->row('2311100001', 'Pertama'), $this->row('2311100001', 'Kedua')])->assertStatus(201);

        $res->assertJsonPath('data.counts.baru', 1)->assertJsonPath('data.counts.duplikat', 1);
        $rows = $this->getJson('/api/v1/imports/'.$res->json('data.id').'/rows')->json('data');
        $this->assertSame('Duplikat dengan baris 2 pada berkas ini.', $rows[1]['errors'][0]);
    }

    public function test_kolom_alias_pemisah_titik_koma_bom_dan_tanggal_dd_mm_yyyy(): void
    {
        $header = ['NIM', 'Nama Lengkap', 'Kode Prodi', 'Tahun Masuk', 'Tanggal Lahir', 'No HP'];
        $content = "\xEF\xBB\xBF".$this->csv([['2311100001', 'Andi', 'ti', '2023', '17/05/2004', '081234567890']], $header, ';');

        $res = $this->upload($content)->assertStatus(201)->assertJsonPath('data.counts.baru', 1);

        $row = $this->getJson('/api/v1/imports/'.$res->json('data.id').'/rows')->json('data.0');
        $this->assertSame('2004-05-17', $row['data']['birth_date']);
        $this->assertSame($this->campus['ti']->id, $row['data']['study_program_id']);
    }

    public function test_baris_kosong_dilewati_dan_sel_dipangkas(): void
    {
        $content = $this->csv([$this->row('  2311100001  ', '  Andi  '), ['', '', '', '', '', '', '', '', ''], $this->row('2311100002')]);

        $res = $this->upload($content)->assertStatus(201);

        $res->assertJsonPath('data.total_rows', 2);
        $this->assertSame('Andi', $this->getJson('/api/v1/imports/'.$res->json('data.id').'/rows')->json('data.0.data.name'));
    }

    public function test_nik_disamarkan_dan_nama_ibu_tidak_dikirim_pada_tampilan_baris(): void
    {
        $id = $this->preview([$this->row('2311100001', 'Andi', ['nik' => '9900123456789012', 'nama_ibu' => 'Ibu Andi'])])->json('data.id');

        $data = $this->getJson("/api/v1/imports/{$id}/rows")->json('data.0.data');

        $this->assertSame('************9012', $data['nik']);
        $this->assertArrayNotHasKey('mother_name', $data);
        // di database baris impor terenkripsi
        $this->assertStringNotContainsString('9900123456789012', (string) DB::table('import_rows')->value('data'));
    }

    public function test_laporan_galat_csv_memuat_baris_bermasalah_dan_aman_dari_injeksi_rumus(): void
    {
        $id = $this->preview([
            $this->row('2311100001', 'Valid'),
            $this->row('=1+1', 'Rumus'),
        ])->json('data.id');

        $body = $this->get("/api/v1/imports/{$id}/errors")->assertOk()->streamedContent();

        $this->assertStringContainsString('baris,kunci,status,alasan', $body);
        $this->assertStringContainsString("3,'=1+1,", $body); // sel berawalan = diberi apostrof
        $this->assertDoesNotMatchRegularExpression('/(^|,)=1\+1/m', $body);
        $this->assertStringNotContainsString('2311100001', $body); // baris valid tidak dilaporkan
    }

    // ---------- validasi berkas ----------

    public function test_berkas_dengan_tipe_salah_ditolak(): void
    {
        $this->upload($this->csv([$this->row('2311100001')]), 'data.pdf')->assertStatus(422)->assertJsonValidationErrors('file');
        $this->upload($this->csv([$this->row('2311100001')]), 'data.xlsx')->assertStatus(422)->assertJsonValidationErrors('file');
        $this->assertDatabaseCount('import_batches', 0);
    }

    public function test_berkas_bukan_utf8_atau_biner_ditolak(): void
    {
        $this->upload("nim,nama\n2311100001,Caf\xE9 \xFF\xFE")->assertStatus(422);
        $this->upload("nim,nama,prodi,angkatan\n2311100001,A\0B,TI,2023")->assertStatus(422);
        $this->assertDatabaseCount('import_batches', 0);
    }

    public function test_berkas_kosong_atau_tanpa_kolom_wajib_ditolak_dengan_pesan_jelas(): void
    {
        $this->upload('')->assertStatus(422);

        $res = $this->upload("nim,nama\n2311100001,Andi\n")->assertStatus(422);
        $this->assertStringContainsString('Kolom wajib tidak ditemukan', $res->json('message'));
        $this->assertStringContainsString('prodi', $res->json('message'));
        $this->assertStringContainsString('angkatan', $res->json('message'));
    }

    public function test_header_ganda_ditolak(): void
    {
        $this->upload("nim,nim,nama,prodi,angkatan\n1,2,3,4,5\n")->assertStatus(422);
    }

    public function test_batas_jumlah_baris_dan_ukuran_berkas_dari_pengaturan(): void
    {
        Setting::create(['key' => 'import_max_rows', 'value' => 2]);
        app(AcademicRules::class)->forget();
        $rows = [$this->row('2311100001'), $this->row('2311100002'), $this->row('2311100003')];

        $res = $this->preview($rows)->assertStatus(422);
        $this->assertStringContainsString('melebihi batas 2 baris', $res->json('message'));
        $this->preview(array_slice($rows, 0, 2))->assertStatus(201);

        Setting::updateOrCreate(['key' => 'import_max_kb'], ['value' => 1]);
        app(AcademicRules::class)->forget();
        $big = $this->csv([$this->row('2311100001', str_repeat('x', 2000))]);
        $this->upload($big)->assertStatus(422)->assertJsonValidationErrors('file');
    }

    public function test_jenis_impor_tidak_dikenal_ditolak(): void
    {
        $this->upload($this->csv([$this->row('2311100001')]), 'a.csv', 'nilai')->assertStatus(422)->assertJsonValidationErrors('type');
    }

    // ---------- langkah 2: terapkan ----------

    public function test_terapkan_membuat_mahasiswa_akun_dan_dosen_wali(): void
    {
        $advisor = Lecturer::factory()->create(['nidn' => '0012345678', 'study_program_id' => $this->campus['ti']->id]);
        $id = $this->preview([
            $this->row('2311100001', 'Andi', ['nik' => '9900123456789012', 'nama_ibu' => 'Ibu Andi', 'tgl_lahir' => '2004-05-17', 'hp' => '081234567890', 'dosen_wali' => '0012345678']),
            $this->row('2311100002', 'Budi'),
        ])->json('data.id');

        $this->postJson("/api/v1/imports/{$id}/apply")->assertStatus(202)
            ->assertJsonPath('data.status.value', 'selesai')->assertJsonPath('data.summary.dibuat', 2)->assertJsonPath('data.processed_rows', 2);

        $andi = Student::query()->where('nim', '2311100001')->firstOrFail();
        $this->assertSame('9900123456789012', $andi->nik);
        $this->assertSame('Ibu Andi', $andi->mother_name);
        $this->assertSame($advisor->id, $andi->advisorAssignments()->whereNull('ends_on')->value('lecturer_id'));
        $user = User::query()->find($andi->user_id);
        $this->assertSame('2311100001', $user->username);
        $this->assertTrue($user->must_change_password);
        $this->assertSame([Role::Mahasiswa], $user->roles());
        $this->assertSame(2, Student::query()->count());
    }

    public function test_baris_tidak_valid_dilewati_sementara_baris_valid_masuk(): void
    {
        $id = $this->preview([
            $this->row('2311100001', 'Valid 1'),
            $this->row('2311100002', 'NIK Salah', ['nik' => '1']),
            $this->row('2311100003', 'Valid 2'),
        ])->json('data.id');

        $this->postJson("/api/v1/imports/{$id}/apply")->assertStatus(202)
            ->assertJsonPath('data.summary.dibuat', 2)->assertJsonPath('data.summary.tidak_valid', 1)->assertJsonPath('data.summary.gagal', 0);

        $this->assertSame(['2311100001', '2311100003'], Student::query()->orderBy('nim')->pluck('nim')->all());
        $this->assertDatabaseMissing('users', ['username' => '2311100002']);
    }

    public function test_terapkan_dua_kali_ditolak_409_dan_tidak_menggandakan(): void
    {
        $id = $this->preview([$this->row('2311100001'), $this->row('2311100002')])->json('data.id');

        $this->applied($id);
        $this->postJson("/api/v1/imports/{$id}/apply")->assertStatus(409)
            ->assertJsonPath('message', 'Batch ini sudah diterapkan atau sedang berjalan.');

        $this->assertSame(2, Student::query()->count());
        $this->assertSame(2, User::query()->where('username', 'like', '231110000%')->count());
    }

    public function test_penerapan_paralel_dikunci_hanya_satu_yang_menjalankan_job(): void
    {
        Queue::fake();
        $id = $this->preview([$this->row('2311100001')])->json('data.id');

        $this->postJson("/api/v1/imports/{$id}/apply")->assertStatus(202)->assertJsonPath('data.status.value', 'berjalan');
        $this->postJson("/api/v1/imports/{$id}/apply")->assertStatus(409);
        $this->postJson("/api/v1/imports/{$id}/apply")->assertStatus(409);

        Queue::assertPushed(ApplyImportBatchJob::class, 1);
        $this->assertSame(0, Student::query()->count(), 'belum ada penulisan sebelum job berjalan');
    }

    public function test_pratinjau_ulang_berkas_yang_sama_setelah_terapkan_semua_duplikat_tanpa_efek(): void
    {
        $rows = [$this->row('2311100001', 'Andi', ['nik' => '9900123456789012']), $this->row('2311100002', 'Budi')];
        $this->applied($this->preview($rows)->json('data.id'));

        $second = $this->preview($rows)->assertStatus(201)->assertJsonPath('data.counts.duplikat', 2)->assertJsonPath('data.counts.baru', 0);
        $this->applied($second->json('data.id'));

        $this->assertSame(2, Student::query()->count());
        $this->assertSame(2, RoleAssignment::query()->where('role', 'mahasiswa')->count());
        $this->assertDatabaseHas('import_batches', ['ulid' => $second->json('data.id'), 'status' => 'selesai']);
        $this->assertSame(2, ImportBatch::query()->where('ulid', $second->json('data.id'))->first()->summary['dilewati']);
    }

    public function test_mode_ubah_hanya_memperbarui_kolom_yang_diisi(): void
    {
        $student = Student::factory()->create([
            'study_program_id' => $this->campus['ti']->id, 'nim' => '2311100001', 'name' => 'Nama Lama', 'cohort' => 2023,
            'nik' => '9900123456789012', 'mother_name' => 'Ibu Lama', 'phone' => '081111111111',
        ]);
        $advisor = Lecturer::factory()->create(['nidn' => '0012345678', 'study_program_id' => $this->campus['ti']->id]);

        $res = $this->preview([$this->row('2311100001', 'Nama Baru', ['dosen_wali' => '0012345678'])])->assertStatus(201)
            ->assertJsonPath('data.counts.ubah', 1);
        $this->postJson('/api/v1/imports/'.$res->json('data.id').'/apply')->assertStatus(202)->assertJsonPath('data.summary.diubah', 1);

        $student->refresh();
        $this->assertSame('Nama Baru', $student->name);
        $this->assertSame('9900123456789012', $student->nik, 'kolom kosong di berkas tidak menimpa data');
        $this->assertSame('Ibu Lama', $student->mother_name);
        $this->assertSame('081111111111', $student->phone);
        $this->assertSame($advisor->id, $student->advisorAssignments()->whereNull('ends_on')->value('lecturer_id'));
        $this->assertSame('Nama Baru', User::query()->find($student->user_id)->name);
    }

    public function test_impor_tidak_pernah_menghapus_mahasiswa_yang_tidak_ada_di_berkas(): void
    {
        Student::factory()->count(3)->create(['study_program_id' => $this->campus['ti']->id]);

        $this->applied($this->preview([$this->row('2311100001')])->json('data.id'));

        $this->assertSame(4, Student::query()->count());
    }

    public function test_kegagalan_satu_baris_saat_terapkan_tidak_menggagalkan_batch(): void
    {
        $id = $this->preview([$this->row('2311100001'), $this->row('2311100002'), $this->row('2311100003')])->json('data.id');
        // Setelah pratinjau, akun lain mengambil username 2311100002 (kondisi balapan)
        User::factory()->withRoles(Role::Baak)->create(['username' => '2311100002']);

        $this->postJson("/api/v1/imports/{$id}/apply")->assertStatus(202)
            ->assertJsonPath('data.status.value', 'selesai')->assertJsonPath('data.summary.dibuat', 2)->assertJsonPath('data.summary.gagal', 1);

        $this->assertSame(['2311100001', '2311100003'], Student::query()->orderBy('nim')->pluck('nim')->all());
        $failed = $this->getJson("/api/v1/imports/{$id}/rows")->json('data.1');
        $this->assertSame('gagal', $failed['result']);
        $this->assertStringContainsString('NIM sudah dipakai', $failed['errors'][0]);
        $this->assertDatabaseMissing('students', ['nim' => '2311100002']);
    }

    public function test_progres_naik_monoton_dan_berakhir_di_total(): void
    {
        Setting::create(['key' => 'import_chunk', 'value' => 2]);
        app(AcademicRules::class)->forget();
        $id = $this->preview(array_map(fn ($i) => $this->row('231110'.str_pad((string) $i, 4, '0', STR_PAD_LEFT)), range(1, 7)))->json('data.id');

        $seen = [];
        ImportBatch::updated(function (ImportBatch $b) use (&$seen) {
            $seen[] = $b->processed_rows;
        });
        $this->applied($id);

        $this->assertSame([2, 4, 6, 7, 7], array_values($seen)); // 4 potongan + penutupan
        $sorted = $seen;
        sort($sorted);
        $this->assertSame($sorted, $seen);
    }

    public function test_pratinjau_dan_penerapan_tercatat_di_audit_tanpa_nik(): void
    {
        $id = $this->preview([$this->row('2311100001', 'Andi', ['nik' => '9900123456789012'])])->json('data.id');
        $this->applied($id);

        $this->assertDatabaseHas('activity_logs', ['action' => 'imports.previewed']);
        $applied = ActivityLog::query()->where('action', 'imports.applied')->firstOrFail();
        $this->assertSame(1, $applied->properties['dibuat']);
        $this->assertStringNotContainsString('9900123456789012', json_encode(ActivityLog::query()->pluck('properties')));
    }

    // ---------- hak akses & kebersihan ----------

    public function test_batch_hanya_terlihat_pembuatnya_dan_super_admin(): void
    {
        $id = $this->preview([$this->row('2311100001')])->json('data.id');

        $this->signInAs(Role::Baak); // BAAK lain
        $this->getJson("/api/v1/imports/{$id}")->assertStatus(403);
        $this->getJson("/api/v1/imports/{$id}/rows")->assertStatus(403);
        $this->get("/api/v1/imports/{$id}/errors")->assertStatus(403);
        $this->postJson("/api/v1/imports/{$id}/apply")->assertStatus(403);
        $this->assertSame(0, Student::query()->count());

        $this->signInAs(Role::SuperAdmin);
        $this->getJson("/api/v1/imports/{$id}")->assertOk();
        $this->postJson("/api/v1/imports/{$id}/apply")->assertStatus(202);
        $this->assertSame(1, Student::query()->count());
    }

    public function test_peran_lain_tidak_dapat_memakai_impor(): void
    {
        $id = $this->preview([$this->row('2311100001')])->json('data.id');

        foreach ([Role::Dosen, Role::Kaprodi, Role::Keuangan, Role::Mahasiswa, Role::Pimpinan] as $role) {
            $this->signInAs($role);
            $this->getJson("/api/v1/imports/{$id}")->assertStatus(403);
            $this->postJson("/api/v1/imports/{$id}/apply")->assertStatus(403);
            $this->upload($this->csv([$this->row('2311100009')]))->assertStatus(403);
        }
        $this->assertSame(0, Student::query()->count());
    }

    public function test_batch_tidak_dikenal_404(): void
    {
        $this->getJson('/api/v1/imports/01ZZZZZZZZZZZZZZZZZZZZZZZZ')->assertStatus(404);
    }

    public function test_templat_csv_dapat_diunduh_dan_diterima_kembali_sebagai_masukan(): void
    {
        $body = $this->get('/api/v1/imports/templates/students')->assertOk()->streamedContent();

        $this->assertStringStartsWith('nim,nama,prodi,angkatan,nik,nama_ibu,tgl_lahir,hp,dosen_wali', $body);
        $this->upload($body)->assertStatus(201)->assertJsonPath('data.counts.baru', 1);
        $this->get('/api/v1/imports/templates/nilai')->assertStatus(404);
    }

    public function test_daftar_baris_dapat_difilter_per_status_dan_dipaginasi(): void
    {
        $id = $this->preview([
            $this->row('2311100001'), $this->row('2311100002', 'X', ['nik' => '1']), $this->row('2311100003'), $this->row('2311100004', 'Y', ['prodi' => 'ZZ']),
        ])->json('data.id');

        $this->getJson("/api/v1/imports/{$id}/rows?status=invalid")->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson("/api/v1/imports/{$id}/rows?status=baru&per_page=1")->assertOk()->assertJsonPath('meta.total', 2)->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/imports/{$id}/rows")->assertOk()->assertJsonPath('meta.total', 4);
    }

    public function test_batas_waktu_simpan_menghapus_batch_lama_beserta_barisnya(): void
    {
        $old = $this->preview([$this->row('2311100001')])->json('data.id');
        Carbon::setTestNow('2026-10-30 12:00:00');
        $fresh = $this->preview([$this->row('2311100002')])->json('data.id');
        Carbon::setTestNow('2026-10-31 04:00:00'); // batch lama 25 jam, baru 16 jam

        $this->artisan('imports:purge')->expectsOutput('Batch impor dihapus: 1')->assertSuccessful();

        $this->assertDatabaseMissing('import_batches', ['ulid' => $old]);
        $this->assertDatabaseHas('import_batches', ['ulid' => $fresh]);
        $this->assertDatabaseCount('import_rows', 1);
        $this->assertSame(ImportBatchStatus::Siap, ImportBatch::query()->where('ulid', $fresh)->first()->status);
    }
}
