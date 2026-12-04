<?php

namespace Tests\Feature\Classes;

use App\Domain\Academic\Enums\PeriodStatus;
use App\Domain\Academic\Models\AcademicPeriod;
use App\Domain\Academic\Models\Room;
use App\Domain\Classes\Models\CourseClass;
use App\Domain\Classes\Services\ScheduleConflictDetector;
use App\Domain\Curriculum\Models\Course;
use App\Domain\Curriculum\Models\Curriculum;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\ActivityLog;
use App\Domain\People\Models\Lecturer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Kelas paralel + jadwal + deteksi bentrok ruang/dosen (rules/06 §3). */
class ClassTest extends TestCase
{
    private AcademicPeriod $period;

    private array $campus;

    private Room $room;

    private Lecturer $lecturer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->campus = $this->makeCampus();
        $this->period = AcademicPeriod::factory()->status(PeriodStatus::Active)->create();
        $this->room = Room::factory()->create(['code' => 'R-101']);
        $this->lecturer = Lecturer::factory()->create(['study_program_id' => $this->campus['ti']->id, 'name' => 'Dr. Rina Kartika']);
        $this->signInAs(Role::Baak);
    }

    private function course(?string $code = null, string $program = 'ti'): Course
    {
        $curriculum = Curriculum::factory()->create(['study_program_id' => $this->campus[$program]->id]);

        return Course::factory()->create(['curriculum_id' => $curriculum->id] + ($code ? ['code' => $code] : []));
    }

    private function payload(Course $course, array $overrides = []): array
    {
        return array_replace_recursive([
            'academic_period_id' => $this->period->id,
            'course_id' => $course->id,
            'section' => 'A',
            'capacity' => 40,
            'lecturer_ids' => [$this->lecturer->id],
            'meetings' => [['day' => 1, 'starts_at' => '07:30', 'ends_at' => '10:00', 'room_id' => $this->room->id]],
        ], $overrides);
    }

    private function meeting(int $day, string $from, string $to, ?int $roomId = null): array
    {
        return ['day' => $day, 'starts_at' => $from, 'ends_at' => $to, 'room_id' => $roomId ?? $this->room->id];
    }

    public function test_baak_membuat_kelas_paralel_dengan_dosen_dan_jadwal(): void
    {
        $course = $this->course('TIF2401');

        $res = $this->postJson('/api/v1/classes', $this->payload($course))->assertCreated();

        $res->assertJsonPath('data.section', 'A')->assertJsonPath('data.capacity', 40)->assertJsonPath('data.enrolled_count', 0)
            ->assertJsonPath('data.available', 40)->assertJsonPath('data.course.code', 'TIF2401')
            ->assertJsonPath('data.lecturers.0.name', 'Dr. Rina Kartika')->assertJsonPath('data.lecturers.0.is_coordinator', true)
            ->assertJsonPath('data.meetings.0.day_label', 'Senin')->assertJsonPath('data.meetings.0.room.code', 'R-101');
        // Prodi disalin dari kurikulum mata kuliah (dasar lingkup kaprodi).
        $this->assertSame($this->campus['ti']->id, CourseClass::query()->firstOrFail()->study_program_id);
    }

    public function test_dua_seksi_paralel_satu_mk_dan_seksi_kembar_ditolak(): void
    {
        $course = $this->course();
        $b = $this->room->replicate();
        $b->code = 'R-102';
        $b->save();

        $this->postJson('/api/v1/classes', $this->payload($course))->assertCreated();
        $this->postJson('/api/v1/classes', $this->payload($course, ['section' => 'B', 'meetings' => [$this->meeting(2, '07:30', '10:00', $b->id)]]))->assertCreated();
        $this->postJson('/api/v1/classes', $this->payload($course, ['meetings' => [$this->meeting(3, '07:30', '10:00')]]))
            ->assertUnprocessable()->assertJsonValidationErrors('section');
    }

    public function test_bentrok_ruang_ditolak_dan_menyebut_kelas_yang_bertabrakan(): void
    {
        $this->postJson('/api/v1/classes', $this->payload($this->course('TIF2401')))->assertCreated();
        $otherLecturer = Lecturer::factory()->create(['study_program_id' => $this->campus['ti']->id]);

        $res = $this->postJson('/api/v1/classes', $this->payload($this->course('TIF2409'), [
            'lecturer_ids' => [$otherLecturer->id], 'meetings' => [$this->meeting(1, '09:00', '11:00')],
        ]))->assertUnprocessable();

        $res->assertJsonPath('code', 'schedule_conflict');
        $this->assertStringContainsString('Bentrok ruang R-101 dengan TIF2401 Kelas A (Senin 07.30–10.00)', $res->json('message'));
        $this->assertSame(1, CourseClass::query()->count(), 'kelas yang bentrok tidak tersimpan');
    }

    public function test_bentrok_dosen_ditolak_walau_ruang_berbeda(): void
    {
        $this->postJson('/api/v1/classes', $this->payload($this->course('TIF2401')))->assertCreated();
        $room2 = Room::factory()->create(['code' => 'R-102']);

        $res = $this->postJson('/api/v1/classes', $this->payload($this->course('TIF2409'), [
            'meetings' => [$this->meeting(1, '08:00', '09:00', $room2->id)],
        ]))->assertUnprocessable();

        $this->assertStringContainsString('Bentrok dosen Dr. Rina Kartika dengan TIF2401 Kelas A', $res->json('message'));
    }

    public function test_jadwal_yang_hanya_bersentuhan_bukan_bentrok(): void
    {
        $this->postJson('/api/v1/classes', $this->payload($this->course()))->assertCreated();

        // 10.00 mulai = 10.00 selesai kelas pertama: ruang dan dosen sama, tetapi tidak beririsan.
        $this->postJson('/api/v1/classes', $this->payload($this->course(), ['meetings' => [$this->meeting(1, '10:00', '12:30')]]))->assertCreated();
        // Ujung depan juga bersentuhan (07.30 selesai = 07.30 mulai).
        $this->postJson('/api/v1/classes', $this->payload($this->course(), ['meetings' => [$this->meeting(1, '05:00', '07:30')]]))->assertCreated();
    }

    public function test_hari_berbeda_periode_berbeda_dan_kelas_nonaktif_tidak_bentrok(): void
    {
        $first = $this->postJson('/api/v1/classes', $this->payload($this->course()))->assertCreated()->json('data.id');

        $this->postJson('/api/v1/classes', $this->payload($this->course(), ['meetings' => [$this->meeting(2, '07:30', '10:00')]]))->assertCreated();

        $draft = AcademicPeriod::factory()->create();
        $this->postJson('/api/v1/classes', $this->payload($this->course(), ['academic_period_id' => $draft->id]))->assertCreated();

        $this->putJson("/api/v1/classes/{$first}", ['is_active' => false])->assertOk();
        $this->postJson('/api/v1/classes', $this->payload($this->course()))->assertCreated();
    }

    public function test_pertemuan_beririsan_di_dalam_satu_kelas_ditolak(): void
    {
        $this->postJson('/api/v1/classes', $this->payload($this->course(), ['meetings' => [
            $this->meeting(1, '07:30', '10:00'), $this->meeting(1, '09:00', '11:00', Room::factory()->create()->id),
        ]]))->assertUnprocessable()->assertJsonPath('code', 'schedule_conflict');
    }

    public function test_jam_selesai_harus_setelah_jam_mulai_dan_format_jam_dijaga(): void
    {
        $course = $this->course();
        $this->postJson('/api/v1/classes', $this->payload($course, ['meetings' => [$this->meeting(1, '10:00', '10:00')]]))
            ->assertUnprocessable()->assertJsonValidationErrors('meetings.0.ends_at');
        $this->postJson('/api/v1/classes', $this->payload($course, ['meetings' => [$this->meeting(1, '7:30', '10:00')]]))
            ->assertUnprocessable()->assertJsonValidationErrors('meetings.0.starts_at');
        $this->postJson('/api/v1/classes', $this->payload($course, ['meetings' => [$this->meeting(8, '07:30', '10:00')]]))
            ->assertUnprocessable()->assertJsonValidationErrors('meetings.0.day');
    }

    #[DataProvider('overlapCases')]
    public function test_irisan_rentang_waktu(string $a1, string $a2, string $b1, string $b2, bool $expected): void
    {
        $this->assertSame($expected, ScheduleConflictDetector::overlaps($a1, $a2, $b1, $b2));
        $this->assertSame($expected, ScheduleConflictDetector::overlaps($b1, $b2, $a1, $a2), 'irisan simetris');
    }

    public static function overlapCases(): array
    {
        return [
            'beririsan sebagian' => ['07:30', '10:00', '09:00', '11:00', true],
            'di dalam' => ['07:30', '12:30', '08:00', '09:00', true],
            'sama persis' => ['07:30', '10:00', '07:30', '10:00', true],
            'bersentuhan' => ['07:30', '10:00', '10:00', '12:30', false],
            'terpisah' => ['07:30', '10:00', '13:00', '15:30', false],
            'selisih satu menit' => ['07:30', '10:00', '09:59', '11:00', true],
        ];
    }

    public function test_kapasitas_tidak_boleh_di_bawah_jumlah_peserta(): void
    {
        $id = $this->postJson('/api/v1/classes', $this->payload($this->course()))->assertCreated()->json('data.id');
        CourseClass::query()->whereKey($id)->update(['enrolled_count' => 25]);

        $this->putJson("/api/v1/classes/{$id}", ['capacity' => 24])->assertUnprocessable()->assertJsonValidationErrors('capacity');
        $this->putJson("/api/v1/classes/{$id}", ['capacity' => 25])->assertOk()->assertJsonPath('data.capacity', 25);
        $this->assertSame(25, CourseClass::query()->findOrFail($id)->enrolled_count, 'peserta tidak berubah');
    }

    public function test_ubah_jadwal_kelas_sendiri_tidak_bentrok_dengan_dirinya(): void
    {
        $id = $this->postJson('/api/v1/classes', $this->payload($this->course()))->assertCreated()->json('data.id');

        // Memperlebar jadwal sendiri (07.30-10.00 -> 07.30-11.00) tidak dianggap bentrok dengan jadwal lamanya.
        $this->putJson("/api/v1/classes/{$id}/meetings", ['meetings' => [$this->meeting(1, '07:30', '11:00')]])
            ->assertOk()->assertJsonPath('data.meetings.0.ends_at', '11:00');
        $this->assertSame(1, CourseClass::query()->findOrFail($id)->meetings()->count(), 'jadwal diganti, bukan ditambah');
    }

    public function test_ganti_jadwal_yang_bentrok_dengan_kelas_lain_ditolak_dan_jadwal_lama_utuh(): void
    {
        $this->postJson('/api/v1/classes', $this->payload($this->course('TIF2401')))->assertCreated();
        $other = Lecturer::factory()->create(['study_program_id' => $this->campus['ti']->id]);
        $id = $this->postJson('/api/v1/classes', $this->payload($this->course(), [
            'lecturer_ids' => [$other->id], 'meetings' => [$this->meeting(2, '07:30', '10:00')],
        ]))->assertCreated()->json('data.id');

        $this->putJson("/api/v1/classes/{$id}/meetings", ['meetings' => [$this->meeting(1, '09:00', '11:00')]])
            ->assertUnprocessable()->assertJsonPath('code', 'schedule_conflict');

        $kept = CourseClass::query()->findOrFail($id)->meetings()->first();
        $this->assertSame(2, $kept->day, 'jadwal lama tidak hilang ketika ganti jadwal gagal');
    }

    public function test_ganti_dosen_memeriksa_ulang_bentrok_dosen(): void
    {
        $this->postJson('/api/v1/classes', $this->payload($this->course('TIF2401')))->assertCreated();
        $other = Lecturer::factory()->create(['study_program_id' => $this->campus['ti']->id]);
        $room2 = Room::factory()->create();
        $id = $this->postJson('/api/v1/classes', $this->payload($this->course(), [
            'lecturer_ids' => [$other->id], 'meetings' => [$this->meeting(1, '08:00', '09:00', $room2->id)],
        ]))->assertCreated()->json('data.id');

        $this->putJson("/api/v1/classes/{$id}", ['lecturer_ids' => [$this->lecturer->id]])->assertUnprocessable();
        $this->putJson("/api/v1/classes/{$id}", ['lecturer_ids' => [$other->id, $this->lecturer->id]])->assertUnprocessable();
    }

    public function test_periode_ditutup_menolak_kelas_baru_dan_perubahan(): void
    {
        $id = $this->postJson('/api/v1/classes', $this->payload($this->course()))->assertCreated()->json('data.id');
        $this->period->update(['status' => PeriodStatus::Closed]);

        $this->postJson('/api/v1/classes', $this->payload($this->course(), ['meetings' => [$this->meeting(3, '07:30', '10:00')]]))->assertStatus(409);
        $this->putJson("/api/v1/classes/{$id}", ['capacity' => 30])->assertStatus(409);
    }

    public function test_mata_kuliah_nonaktif_ditolak(): void
    {
        $course = $this->course();
        $course->update(['is_active' => false]);

        $this->postJson('/api/v1/classes', $this->payload($course))->assertUnprocessable()->assertJsonValidationErrors('course_id');
    }

    public function test_dosen_dan_ruang_nonaktif_atau_tidak_dikenal_ditolak(): void
    {
        $course = $this->course();
        $inactive = Lecturer::factory()->create(['is_active' => false]);
        $this->postJson('/api/v1/classes', $this->payload($course, ['lecturer_ids' => [$inactive->id]]))->assertUnprocessable()->assertJsonValidationErrors('lecturer_ids.0');

        $closedRoom = Room::factory()->create(['is_active' => false]);
        $this->postJson('/api/v1/classes', $this->payload($course, ['meetings' => [$this->meeting(1, '07:30', '10:00', $closedRoom->id)]]))->assertUnprocessable()->assertJsonValidationErrors('meetings.0.room_id');

        $noLecturer = $this->payload($course);
        $noLecturer['lecturer_ids'] = [];
        $this->postJson('/api/v1/classes', $noLecturer)->assertUnprocessable()->assertJsonValidationErrors('lecturer_ids');
    }

    public function test_peristiwa_penting_tercatat_di_audit(): void
    {
        $id = $this->postJson('/api/v1/classes', $this->payload($this->course()))->assertCreated()->json('data.id');
        $this->putJson("/api/v1/classes/{$id}", ['capacity' => 35])->assertOk();

        $created = ActivityLog::query()->where('action', 'classes.created')->firstOrFail();
        $this->assertSame($id, (int) $created->subject_id);
        $updated = ActivityLog::query()->where('action', 'classes.updated')->firstOrFail();
        $this->assertSame(40, $updated->properties['before']['capacity']);
        $this->assertSame(35, $updated->properties['after']['capacity']);
    }

    public function test_daftar_kelas_dapat_disaring_dan_dipaginasi(): void
    {
        $this->postJson('/api/v1/classes', $this->payload($this->course('TIF2401')))->assertCreated();
        $this->postJson('/api/v1/classes', $this->payload($this->course('SIF2101', 'si'), ['meetings' => [$this->meeting(2, '07:30', '10:00')]]))->assertCreated();

        $this->getJson("/api/v1/classes?academic_period_id={$this->period->id}")->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson("/api/v1/classes?study_program_id={$this->campus['si']->id}")->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.course.code', 'SIF2101');
        $this->getJson('/api/v1/classes?q=TIF24')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/classes?per_page=1')->assertOk()->assertJsonPath('meta.per_page', 1)->assertJsonCount(1, 'data');
        // Bawaan: periode berjalan.
        $this->getJson('/api/v1/classes')->assertOk()->assertJsonPath('meta.total', 2);
    }

    public function test_lingkup_kaprodi_dan_dosen_di_query(): void
    {
        $this->postJson('/api/v1/classes', $this->payload($this->course('TIF2401')))->assertCreated();
        $siLecturer = Lecturer::factory()->create(['study_program_id' => $this->campus['si']->id]);
        $this->postJson('/api/v1/classes', $this->payload($this->course('SIF2101', 'si'), [
            'lecturer_ids' => [$siLecturer->id], 'meetings' => [$this->meeting(2, '07:30', '10:00')],
        ]))->assertCreated();
        $siClassId = CourseClass::query()->where('study_program_id', $this->campus['si']->id)->value('id');

        $kaprodi = $this->makeUser(Role::Kaprodi);
        $kaprodi->studyPrograms()->attach($this->campus['ti']->id);
        $this->signInAs(Role::Kaprodi, $kaprodi);
        $this->getJson('/api/v1/classes')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.course.code', 'TIF2401');
        $this->getJson("/api/v1/classes/{$siClassId}")->assertForbidden();

        $this->signInAs(Role::Dosen, $this->lecturer->user);
        $this->getJson('/api/v1/classes')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson("/api/v1/classes/{$siClassId}")->assertForbidden();
    }

    public function test_hanya_baak_dan_super_admin_mengubah_kelas(): void
    {
        $course = $this->course();
        $payload = $this->payload($course);
        $id = $this->postJson('/api/v1/classes', $payload)->assertCreated()->json('data.id');

        foreach ([Role::Mahasiswa, Role::Dosen, Role::Keuangan, Role::Kaprodi, Role::Pimpinan] as $role) {
            $this->signInAs($role);
            $this->postJson('/api/v1/classes', $this->payload($this->course(), ['meetings' => [$this->meeting(4, '07:30', '10:00')]]))->assertForbidden();
            $this->putJson("/api/v1/classes/{$id}", ['capacity' => 10])->assertForbidden();
            $this->putJson("/api/v1/classes/{$id}/meetings", ['meetings' => []])->assertForbidden();
        }
        $this->signInAs(Role::SuperAdmin);
        $this->putJson("/api/v1/classes/{$id}", ['capacity' => 33])->assertOk();
    }

    public function test_mahasiswa_dan_keuangan_tidak_membaca_daftar_kelas(): void
    {
        foreach ([Role::Mahasiswa, Role::Keuangan] as $role) {
            $this->signInAs($role);
            $this->getJson('/api/v1/classes')->assertForbidden();
        }
    }

    public function test_jadwal_dosen_per_hari_dan_per_minggu(): void
    {
        $this->postJson('/api/v1/classes', $this->payload($this->course('TIF2401'), ['meetings' => [
            $this->meeting(5, '07:30', '10:00'), $this->meeting(2, '13:00', '15:30', Room::factory()->create()->id),
        ]]))->assertCreated();

        $this->signInAs(Role::Dosen, $this->lecturer->user);
        // 30 Okt 2026 = Jumat (hari 5).
        $this->getJson('/api/v1/schedule?range=day&date=2026-10-30')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.day_label', 'Jumat');
        $week = $this->getJson('/api/v1/schedule?range=week')->assertOk()->assertJsonCount(2, 'data');
        $this->assertSame([2, 5], array_column($week->json('data'), 'day'), 'urut hari lalu jam');
    }

    public function test_jadwal_dosen_lain_tidak_muncul_dan_mahasiswa_belum_punya_jadwal(): void
    {
        $this->postJson('/api/v1/classes', $this->payload($this->course()))->assertCreated();

        $this->signInAs(Role::Dosen);
        $this->getJson('/api/v1/schedule')->assertOk()->assertJsonCount(0, 'data');
        $this->signInAs(Role::Mahasiswa);
        $this->getJson('/api/v1/schedule')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/schedule?range=bulan')->assertUnprocessable();
    }
}
