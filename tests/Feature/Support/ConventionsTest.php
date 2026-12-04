<?php

namespace Tests\Feature\Support;

use App\Domain\Academic\Services\AcademicRules;
use App\Support\Badge;
use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Konvensi arsitektur yang ditegakkan lewat test statis (rules/03, rules/04, rules/02). */
class ConventionsTest extends TestCase
{
    /** @return list<string> */
    private function phpFiles(string $dir): array
    {
        return array_map(fn ($f) => $f->getPathname(), File::allFiles(base_path($dir)));
    }

    /** @return list<class-string<BackedEnum>> */
    private function enums(): array
    {
        $out = [];
        foreach ($this->phpFiles('app/Domain') as $file) {
            if (! str_contains(str_replace('\\', '/', $file), '/Enums/')) {
                continue;
            }
            $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], substr(str_replace('\\', '/', $file), strlen(str_replace('\\', '/', base_path('app/')))));
            $out[] = $class;
        }

        return $out;
    }

    public function test_semua_enum_status_punya_label_warna_dan_ikon_dari_satu_sumber(): void
    {
        $enums = $this->enums();
        $this->assertGreaterThanOrEqual(7, count($enums));

        $tokens = ['brand', 'info', 'ok', 'amber', 'danger', 'muted', 'hermes'];
        foreach ($enums as $enum) {
            foreach ($enum::cases() as $case) {
                $badge = Badge::of($case);
                $this->assertNotSame('', $badge['label'], "{$enum}::{$case->name} tanpa label");
                $this->assertContains($badge['color'], $tokens, "{$enum}::{$case->name} memakai warna di luar token desain: {$badge['color']}");
                $this->assertNotSame('', $badge['icon'], "{$enum}::{$case->name} tanpa ikon");
                $this->assertMatchesRegularExpression('/^[a-z0-9_]+$/', $badge['value']);
            }
        }
    }

    public function test_service_tidak_menyentuh_request_atau_auth_global(): void
    {
        foreach ($this->phpFiles('app/Domain') as $file) {
            if (! str_contains(str_replace('\\', '/', $file), '/Services/')) {
                continue;
            }
            $code = file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression('/\brequest\(\)|Request::|Auth::|auth\(\)/', $code, basename($file).' menyentuh request()/Auth di dalam Service');
        }
    }

    public function test_controller_tipis_tanpa_query_builder_langsung_ke_tabel_atau_aturan_bisnis(): void
    {
        foreach ($this->phpFiles('app/Http/Controllers') as $file) {
            $code = file_get_contents($file);
            $this->assertStringNotContainsString('DB::', $code, basename($file).' memakai DB:: langsung');
            $this->assertStringNotContainsString('DB::raw', $code);
            $this->assertStringNotContainsString('->delete()', $code, basename($file).' menghapus data di controller');
        }
    }

    public function test_tidak_ada_float_atau_decimal_untuk_uang_dan_tidak_ada_enum_mysql(): void
    {
        foreach (File::allFiles(database_path('migrations')) as $file) {
            $code = file_get_contents($file->getPathname());
            $this->assertDoesNotMatchRegularExpression('/->(float|double)\(/', $code, $file->getFilename());
            $this->assertDoesNotMatchRegularExpression('/->enum\(/', $code, $file->getFilename().' memakai ENUM MySQL');
            // decimal hanya untuk skor akademik (rules/04); belum ada di sesi 1
            $this->assertStringNotContainsString('->decimal(', $code, $file->getFilename());
        }
    }

    public function test_migrasi_memakai_fk_tegas_dan_tidak_ada_hapus_beruntun_pada_data_akademik(): void
    {
        $tables = ['students', 'lecturers', 'courses', 'curricula', 'cpls', 'cpmks', 'study_programs', 'advisor_assignments', 'period_dates'];
        foreach ($tables as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
        // students/lecturers/advisor: ON DELETE RESTRICT (bukan cascade) agar riwayat tidak hilang
        foreach (['students', 'lecturers', 'advisor_assignments', 'courses', 'cpmks', 'cpls'] as $table) {
            foreach (DB::select("PRAGMA foreign_key_list('{$table}')") as $fk) {
                $this->assertNotSame('CASCADE', $fk->on_delete, "{$table}.{$fk->from} memakai ON DELETE CASCADE");
            }
        }
    }

    public function test_batas_integritas_unik_ditegakkan_database(): void
    {
        $unique = [
            'students' => 'nim', 'lecturers' => 'nidn', 'academic_periods' => 'code', 'users' => 'username', 'courses' => 'code',
        ];
        foreach ($unique as $table => $column) {
            $found = false;
            foreach (DB::select("PRAGMA index_list('{$table}')") as $index) {
                if ($index->unique && collect(DB::select("PRAGMA index_info('{$index->name}')"))->pluck('name')->contains($column)) {
                    $found = true;
                }
            }
            $this->assertTrue($found, "{$table}.{$column} harus UNIQUE di database");
        }
    }

    public function test_semua_aturan_validasi_yang_dipakai_punya_pesan_indonesia(): void
    {
        $used = ['accepted', 'array', 'before', 'boolean', 'confirmed', 'date_format', 'different', 'distinct', 'email', 'enum', 'exists', 'extensions',
            'file', 'in', 'integer', 'numeric', 'present', 'prohibited', 'regex', 'required', 'required_without', 'string', 'unique', 'between', 'max', 'min'];
        foreach ($used as $rule) {
            $this->assertTrue(Lang::has("validation.{$rule}", 'id'), "validation.{$rule} belum diterjemahkan");
        }
        $this->assertSame('id', app()->getLocale());
    }

    public function test_config_academic_memuat_semua_kunci_yang_boleh_diatur(): void
    {
        foreach (AcademicRules::validationRules() as $key => $_) {
            $root = explode('.', $key)[0];
            $this->assertArrayHasKey($root, config('academic'), "{$root} tidak punya nilai bawaan");
        }
    }
}
