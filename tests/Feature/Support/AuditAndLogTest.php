<?php

namespace Tests\Feature\Support;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\ActivityLog;
use App\Domain\Identity\Services\ActivityLogger;
use App\Support\ScrubLogTap;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use LogicException;
use Tests\TestCase;

class AuditAndLogTest extends TestCase
{
    public function test_log_audit_tidak_dapat_diubah_atau_dihapus(): void
    {
        $log = app(ActivityLogger::class)->record('uji.aksi');

        try {
            $log->update(['action' => 'diubah']);
            $this->fail('Log audit seharusnya tidak dapat diubah.');
        } catch (LogicException $e) {
            $this->assertSame('Log audit tidak dapat diubah.', $e->getMessage());
        }
        try {
            $log->delete();
            $this->fail('Log audit seharusnya tidak dapat dihapus.');
        } catch (LogicException $e) {
            $this->assertSame('Log audit tidak dapat dihapus.', $e->getMessage());
        }
        $this->assertSame('uji.aksi', $log->refresh()->action);
    }

    public function test_tidak_ada_rute_untuk_mengubah_atau_menghapus_log_audit(): void
    {
        $this->signInAs(Role::SuperAdmin);

        $this->postJson('/api/v1/activity-logs', [])->assertStatus(405);
        $this->putJson('/api/v1/activity-logs/1', [])->assertStatus(404);
        $this->deleteJson('/api/v1/activity-logs/1')->assertStatus(404);
    }

    public function test_properti_audit_disaring_dari_rahasia_dan_nik(): void
    {
        $this->signInAs(Role::SuperAdmin);

        $log = app(ActivityLogger::class)->record('uji.rahasia', null, null, [
            'password' => 'kata-sandi-asli', 'token' => 'abc', 'nik' => '9900123456789012',
            'catatan' => 'hubungi NIK 9900123456789012 segera', 'aman' => 'terlihat',
        ]);

        $json = json_encode($log->refresh()->properties);
        foreach (['kata-sandi-asli', '"abc"', '9900123456789012'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->assertSame('terlihat', $log->properties['aman']);
    }

    public function test_log_mencatat_pelaku_peran_aktif_dan_ip(): void
    {
        $user = $this->signInAs(Role::Baak);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->postJson('/api/v1/periods', ['year' => 2031, 'term' => 1])->assertStatus(201);

        $log = ActivityLog::query()->where('action', 'periods.created')->firstOrFail();
        $this->assertSame($user->id, $log->user_id);
        $this->assertSame('baak', $log->active_role);
        $this->assertSame('203.0.113.7', $log->ip);
    }

    public function test_super_admin_membaca_audit_dengan_filter_dan_halaman(): void
    {
        $admin = $this->signInAs(Role::SuperAdmin);
        $logger = app(ActivityLogger::class);
        foreach (range(1, 60) as $i) {
            $logger->record($i % 2 === 0 ? 'auth.login' : 'grades.locked', $admin);
        }

        $this->getJson('/api/v1/activity-logs')->assertOk()->assertJsonCount(50, 'data')->assertJsonPath('meta.total', 60)
            ->assertJsonPath('data.0.actor.username', $admin->username);
        $this->getJson('/api/v1/activity-logs?action=auth')->assertOk()->assertJsonPath('meta.total', 30)->assertJsonPath('data.0.category', 'auth');
        $this->getJson('/api/v1/activity-logs?action=grades.locked&per_page=5')->assertOk()->assertJsonCount(5, 'data');
        $this->getJson('/api/v1/activity-logs?action=100%25')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/activity-logs?from=2099-01-01')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_log_aplikasi_menyaring_rahasia_lewat_tap_kanal(): void
    {
        $path = storage_path('framework/testing/scrub-'.uniqid().'.log');
        File::ensureDirectoryExists(dirname($path));

        // Kanal terkonfigurasi (tap pada kanal on-demand tidak didukung Laravel); bentuknya sama dengan single/daily.
        config(['logging.channels.scrub_test' => ['driver' => 'single', 'path' => $path, 'tap' => [ScrubLogTap::class]]]);
        Log::channel('scrub_test')
            ->error('Gagal untuk NIK 9900123456789012 dengan Bearer 7|abcdefghijklmnopqrstuvwxyz0123456789', ['password' => 'p4ssw0rd-rahasia', 'aman' => 'ok']);

        $written = File::get($path);
        File::delete($path);
        foreach (['9900123456789012', 'abcdefghijklmnopqrstuvwxyz', 'p4ssw0rd-rahasia'] as $secret) {
            $this->assertStringNotContainsString($secret, $written);
        }
        $this->assertStringContainsString('"aman":"ok"', $written);
    }

    public function test_kanal_log_default_memakai_penyaring(): void
    {
        foreach (['single', 'daily'] as $channel) {
            $this->assertContains(ScrubLogTap::class, config("logging.channels.{$channel}.tap"), "kanal {$channel} tanpa penyaring");
        }
    }

    public function test_header_keamanan_dan_tanpa_cache_pada_respons_api(): void
    {
        $this->signInAs(Role::Baak);

        $res = $this->getJson('/api/v1/periods')->assertOk();

        $res->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        $this->assertStringContainsString("default-src 'none'", (string) $res->headers->get('Content-Security-Policy'));
    }

    public function test_bentuk_galat_seragam_dan_berbahasa_indonesia(): void
    {
        $this->getJson('/api/v1/tidak-ada')->assertStatus(404)->assertExactJson(['message' => 'Data tidak ditemukan.']);

        $this->signInAs(Role::Mahasiswa);
        $this->getJson('/api/v1/users')->assertStatus(403)->assertExactJson(['message' => 'Anda tidak memiliki akses ke sumber daya ini.']);

        $this->signInAs(Role::Baak);
        $this->postJson('/api/v1/periods', [])->assertStatus(422)->assertJsonStructure(['message', 'errors' => ['year', 'term']])
            ->assertJsonPath('errors.year.0', 'tahun wajib diisi.');
    }
}
