<?php

namespace Tests\Feature\Academic;

use App\Domain\Academic\Models\Setting;
use App\Domain\Academic\Services\AcademicRules;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\ActivityLog;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    public function test_bawaan_dibaca_dari_config_dan_override_dari_tabel_settings(): void
    {
        $rules = app(AcademicRules::class);
        $this->assertSame(config('academic.import_max_rows'), $rules->get('import_max_rows'));
        $this->assertSame(['A', 'A-', 'B+', 'B', 'B-', 'C+', 'C', 'D', 'E'], $rules->gradeLetters());

        Setting::create(['key' => 'import_max_rows', 'value' => 10]);
        $rules->forget();
        $this->assertSame(10, $rules->get('import_max_rows'));
    }

    public function test_super_admin_melihat_dan_mengubah_pengaturan_dengan_audit(): void
    {
        $this->signInAs(Role::SuperAdmin);

        $this->getJson('/api/v1/settings')->assertOk()->assertJsonPath('data.import_chunk', 200);
        $this->putJson('/api/v1/settings', ['settings' => ['import_chunk' => 50, 'va_expiry_hours' => 24]])
            ->assertOk()->assertJsonPath('data.import_chunk', 50)->assertJsonPath('data.va_expiry_hours', 24);

        $this->assertSame(50, app(AcademicRules::class)->int('import_chunk'));
        $log = ActivityLog::query()->where('action', 'settings.updated')->firstOrFail();
        $this->assertSame(200, $log->properties['before']['import_chunk']);
        $this->assertSame(50, $log->properties['after']['import_chunk']);
    }

    public function test_kunci_tidak_dikenal_dan_nilai_di_luar_batas_ditolak(): void
    {
        $this->signInAs(Role::SuperAdmin);

        $this->putJson('/api/v1/settings', ['settings' => ['rahasia_baru' => 1]])
            ->assertStatus(422)->assertJsonValidationErrors('settings.rahasia_baru');
        $this->putJson('/api/v1/settings', ['settings' => ['import_chunk' => 0]])
            ->assertStatus(422)->assertJsonValidationErrors('settings.import_chunk');
        $this->putJson('/api/v1/settings', ['settings' => ['qr_window_seconds' => 5]])
            ->assertStatus(422)->assertJsonValidationErrors('settings.qr_window_seconds');
        $this->assertDatabaseCount('settings', 0);
    }

    public function test_pola_regex_tidak_valid_ditolak(): void
    {
        $this->signInAs(Role::SuperAdmin);

        $this->putJson('/api/v1/settings', ['settings' => ['nim_pattern' => '/(tidak-tertutup/']])
            ->assertStatus(422)->assertJsonValidationErrors('nim_pattern');
    }

    public function test_skala_nilai_harus_menurun_memuat_batas_nol_dan_huruf_unik(): void
    {
        $this->signInAs(Role::SuperAdmin);
        $ok = [['letter' => 'A', 'min' => 80, 'points' => 4], ['letter' => 'B', 'min' => 60, 'points' => 3], ['letter' => 'E', 'min' => 0, 'points' => 0]];

        $this->putJson('/api/v1/settings', ['settings' => ['grade_scale' => $ok]])->assertOk();
        $this->assertSame(['A', 'B', 'E'], app(AcademicRules::class)->gradeLetters());

        $tanpaNol = [['letter' => 'A', 'min' => 80, 'points' => 4], ['letter' => 'B', 'min' => 60, 'points' => 3]];
        $this->putJson('/api/v1/settings', ['settings' => ['grade_scale' => $tanpaNol]])->assertStatus(422)->assertJsonValidationErrors('grade_scale');

        $naik = [['letter' => 'A', 'min' => 60, 'points' => 4], ['letter' => 'B', 'min' => 80, 'points' => 3], ['letter' => 'E', 'min' => 0, 'points' => 0]];
        $this->putJson('/api/v1/settings', ['settings' => ['grade_scale' => $naik]])->assertStatus(422)->assertJsonValidationErrors('grade_scale');

        $ganda = [['letter' => 'A', 'min' => 80, 'points' => 4], ['letter' => 'A', 'min' => 60, 'points' => 3], ['letter' => 'E', 'min' => 0, 'points' => 0]];
        $this->putJson('/api/v1/settings', ['settings' => ['grade_scale' => $ganda]])->assertStatus(422)->assertJsonValidationErrors('settings.grade_scale.1.letter');

        // gagal -> skala lama (yang valid) tetap
        $this->assertSame(['A', 'B', 'E'], app(AcademicRules::class)->gradeLetters());
    }

    public function test_pengaturan_baru_langsung_dipakai_validasi_impor(): void
    {
        // pola NIM diubah menjadi tepat 4 digit: NIM 5 digit kini ditolak oleh aturan bersama
        $this->signInAs(Role::SuperAdmin);
        $this->putJson('/api/v1/settings', ['settings' => ['nim_pattern' => '/^\d{4}$/']])->assertOk();

        $this->signInAs(Role::Baak);
        $campus = $this->makeCampus();
        $this->postJson('/api/v1/students', ['nim' => '12345', 'name' => 'X', 'study_program_id' => $campus['ti']->id, 'cohort' => 2024])
            ->assertStatus(422)->assertJsonValidationErrors('nim');
        $this->postJson('/api/v1/students', ['nim' => '1234', 'name' => 'X', 'study_program_id' => $campus['ti']->id, 'cohort' => 2024])
            ->assertStatus(201);
    }
}
