<?php

namespace Database\Seeders;

use App\Domain\Academic\Enums\PeriodDateType;
use App\Domain\Academic\Enums\PeriodStatus;
use App\Domain\Academic\Models\AcademicPeriod;
use App\Domain\Academic\Models\Faculty;
use App\Domain\Academic\Models\PeriodDate;
use App\Domain\Academic\Models\Room;
use App\Domain\Academic\Models\StudyProgram;
use App\Domain\Curriculum\Enums\CourseKind;
use App\Domain\Curriculum\Models\Course;
use App\Domain\Curriculum\Models\CoursePrerequisite;
use App\Domain\Curriculum\Models\Cpl;
use App\Domain\Curriculum\Models\Cpmk;
use App\Domain\Curriculum\Models\Curriculum;
use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\RoleAssignment;
use App\Domain\Identity\Models\User;
use App\Domain\People\Enums\StudentStatus;
use App\Domain\People\Models\AdvisorAssignment;
use App\Domain\People\Models\Lecturer;
use App\Domain\People\Models\Student;
use Database\Seeders\Demo\DemoClassesAndFinance;
use Database\Seeders\Demo\DemoCurricula;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Data demo "Univ. Nusantara Mandiri". Angka di tangkapan layar adalah CONTOH; seeder menghasilkan data
 * yang konsisten dengan aturan, bukan menyalin angka gambar. Semua NIK/nama adalah data PALSU.
 * Tidak berjalan di produksi tanpa SEED_ALLOW_PRODUCTION=true. Kata sandi demo dari SEED_DEMO_PASSWORD
 * (atau acak dan ditampilkan sekali).
 */
class DemoSeeder extends Seeder
{
    private const FIRST_NAMES = ['Andi', 'Budi', 'Citra', 'Dewi', 'Eka', 'Fajar', 'Gita', 'Hadi', 'Indah', 'Joko', 'Kirana', 'Lestari', 'Mulyadi', 'Novi', 'Oktaviani', 'Putra', 'Qori', 'Rahma', 'Satria', 'Tiara', 'Umar', 'Vina', 'Wahyu', 'Xena', 'Yusuf', 'Zahra', 'Bayu', 'Cahya', 'Dimas', 'Elsa', 'Farhan', 'Hana', 'Irfan', 'Jihan', 'Kevin', 'Laras', 'Maulana', 'Nadia', 'Prasetyo', 'Rizky'];

    private const LAST_NAMES = ['Pratama', 'Saputra', 'Wijaya', 'Kusuma', 'Santoso', 'Hidayat', 'Ramadhan', 'Nugroho', 'Permata', 'Lestari', 'Utami', 'Setiawan', 'Firmansyah', 'Anggraini', 'Maharani', 'Susanto', 'Purnama', 'Hakim', 'Rahayu', 'Kurniawan', 'Wulandari', 'Syahputra', 'Fauzi', 'Handayani', 'Siregar', 'Nasution', 'Lubis', 'Simanjuntak', 'Harahap', 'Tanjung'];

    public function run(): void
    {
        if (app()->isProduction() && ! config('demo.allow_in_production')) {
            throw new RuntimeException('DemoSeeder tidak berjalan di produksi. Set SEED_ALLOW_PRODUCTION=true bila benar-benar disengaja.');
        }

        $password = (string) (config('demo.password') ?: Str::random(14));
        $generated = ! config('demo.password');
        $hash = Hash::make($password);

        DB::transaction(function () use ($hash) {
            $programs = $this->master();
            $this->periods($programs);
            $this->curricula($programs);
            $lecturers = $this->staffAndLecturers($programs, $hash);
            $this->students($programs, $lecturers, $hash);
        });

        // Sesi 2: kelas paralel, tarif, tagihan, pembayaran simulasi, dispensasi.
        (new DemoClassesAndFinance($this->command))->run();

        $this->command?->info('Seeder demo selesai. Username demo: sri (BAAK), hendra (Keuangan), agus (Kaprodi TI + Dosen), dewi (Kaprodi SI + Dosen), rina (Dosen), bambang (Pimpinan + Super Admin), 2311102045 (Mahasiswa).');
        if ($generated) {
            $this->command?->warn("Kata sandi demo (dibuat acak, tampil sekali): {$password}");
        }
    }

    /** @return array{ti: StudyProgram, si: StudyProgram} */
    private function master(): array
    {
        $faculty = Faculty::create(['code' => 'FIK', 'name' => 'Fakultas Ilmu Komputer', 'is_active' => true]);
        $ti = StudyProgram::create(['faculty_id' => $faculty->id, 'code' => 'TI', 'name' => 'Teknik Informatika', 'degree' => 'S1', 'is_active' => true]);
        $si = StudyProgram::create(['faculty_id' => $faculty->id, 'code' => 'SI', 'name' => 'Sistem Informasi', 'degree' => 'S1', 'is_active' => true]);

        foreach ([
            ['LAB-JK', 'Lab Jaringan Komputer', 30, 'lab'], ['LAB-RPL', 'Lab Rekayasa Perangkat Lunak', 30, 'lab'],
            ['LAB-BD', 'Lab Basis Data', 30, 'lab'], ['LAB-MM', 'Lab Multimedia', 25, 'lab'],
            ['R-101', 'Ruang 101', 40, 'kelas'], ['R-102', 'Ruang 102', 40, 'kelas'], ['R-103', 'Ruang 103', 40, 'kelas'],
            ['R-201', 'Ruang 201', 45, 'kelas'], ['R-202', 'Ruang 202', 45, 'kelas'], ['R-203', 'Ruang 203', 45, 'kelas'],
            ['R-301', 'Ruang 301', 60, 'kelas'], ['AULA', 'Aula Fakultas', 200, 'aula'],
        ] as [$code, $name, $cap, $kind]) {
            Room::create(['code' => $code, 'name' => $name, 'capacity' => $cap, 'kind' => $kind, 'is_active' => true]);
        }

        return ['ti' => $ti, 'si' => $si];
    }

    /** @param  array{ti: StudyProgram, si: StudyProgram}  $programs */
    private function periods(array $programs): void
    {
        $closed = AcademicPeriod::create(['code' => '20252', 'name' => 'Genap 2025/2026', 'year' => 2025, 'term' => 2, 'status' => PeriodStatus::Closed, 'closed_at' => '2026-08-31 00:00:00']);
        $active = AcademicPeriod::create(['code' => '20261', 'name' => 'Ganjil 2026/2027', 'year' => 2026, 'term' => 1, 'status' => PeriodStatus::Active]);

        $dates = [
            [PeriodDateType::KrsFilling, '2026-10-27', '2026-11-02'],
            [PeriodDateType::Advising, '2026-10-28', '2026-11-05'],
            [PeriodDateType::KrsChange, '2026-11-04', '2026-11-09'],
            [PeriodDateType::Lectures, '2026-11-04', '2027-02-07'],
            [PeriodDateType::Midterm, '2026-12-23', '2026-12-28'],
            [PeriodDateType::Final, '2027-02-01', '2027-02-07'],
            [PeriodDateType::Reporting, '2027-02-15', '2027-04-19'],
            [PeriodDateType::Closing, '2027-04-19', '2027-04-19'],
        ];
        foreach ($programs as $program) {
            foreach ($dates as [$type, $from, $to]) {
                PeriodDate::create(['academic_period_id' => $active->id, 'study_program_id' => $program->id, 'type' => $type, 'starts_on' => $from, 'ends_on' => $to]);
            }
            PeriodDate::create(['academic_period_id' => $closed->id, 'study_program_id' => $program->id, 'type' => PeriodDateType::Lectures, 'starts_on' => '2026-02-23', 'ends_on' => '2026-06-20']);
        }
    }

    /** @param  array{ti: StudyProgram, si: StudyProgram}  $programs */
    private function curricula(array $programs): void
    {
        $this->curriculum($programs['ti'], 'TIF24', 'Kurikulum TI 2024', DemoCurricula::tiCpls(), DemoCurricula::ti());
        $this->curriculum($programs['si'], 'SIF24', 'Kurikulum SI 2024 (tahap awal)', DemoCurricula::siCpls(), DemoCurricula::si());
    }

    /**
     * @param  list<array{0: string, 1: string}>  $cplRows
     * @param  list<array{0: int, 1: string, 2: int, 3: list<string>, 4: list<int>, 5: string}>  $courseRows
     */
    private function curriculum(StudyProgram $program, string $prefix, string $name, array $cplRows, array $courseRows): void
    {
        $curriculum = Curriculum::create(['study_program_id' => $program->id, 'code' => $prefix, 'name' => $name, 'effective_from_year' => 2024, 'is_active' => true]);

        $cpls = [];
        foreach ($cplRows as $i => [$code, $desc]) {
            $cpls[$i + 1] = Cpl::create(['study_program_id' => $program->id, 'code' => $code, 'description' => $desc]);
        }

        $byName = [];
        foreach ($courseRows as $n => [$semester, $title, $credits, , $cplNumbers, $kind]) {
            $course = Course::create([
                'curriculum_id' => $curriculum->id,
                'code' => $prefix.str_pad((string) ($n + 1), 2, '0', STR_PAD_LEFT),
                'name' => $title,
                'credits' => $credits,
                'semester' => $semester,
                'kind' => CourseKind::from($kind),
                'is_active' => true,
            ]);
            $byName[$title] = $course;

            foreach ([1, 2] as $k) {
                $cpmk = Cpmk::create([
                    'course_id' => $course->id,
                    'code' => 'CPMK'.$k,
                    'description' => $k === 1 ? "Memahami konsep dasar {$title}." : "Menerapkan {$title} pada studi kasus.",
                ]);
                $cplNumber = $cplNumbers[min($k - 1, count($cplNumbers) - 1)];
                $cpmk->cpls()->attach($cpls[$cplNumber]->id, ['weight' => 100]);
            }
        }

        foreach ($courseRows as [, $title, , $prereqNames]) {
            foreach ($prereqNames as $prereqName) {
                CoursePrerequisite::create([
                    'course_id' => $byName[$title]->id,
                    'prerequisite_id' => $byName[$prereqName]->id,
                    'min_grade' => 'D',
                    'allow_concurrent' => false,
                ]);
            }
        }
    }

    /**
     * @param  array{ti: StudyProgram, si: StudyProgram}  $programs
     * @return array{ti: list<Lecturer>, si: list<Lecturer>}
     */
    private function staffAndLecturers(array $programs, string $hash): array
    {
        $staff = [
            ['sri', 'Sri Handayani', [Role::Baak]],
            ['hendra', 'Hendra Gunawan', [Role::Keuangan]],
            ['bambang', 'Prof. Dr. Bambang Sutrisno, M.Sc.', [Role::Pimpinan, Role::SuperAdmin]],
        ];
        foreach ($staff as [$username, $name, $roles]) {
            $this->user($username, $name, $roles, $hash);
        }

        // [username|null, nama, prodi, peran tambahan]
        $rows = [
            'ti' => [
                ['agus', 'Dr. Agus Wibowo, M.T.', [Role::Dosen, Role::Kaprodi]],
                ['rina', 'Dr. Rina Kartika, M.Kom.', [Role::Dosen]],
                [null, 'Ir. Teguh Prakoso, M.Kom.', [Role::Dosen]],
                [null, 'Dr. Lina Marlina, M.Cs.', [Role::Dosen]],
                [null, 'Ahmad Zulkifli, M.T.', [Role::Dosen]],
                [null, 'Dr. Maya Sari, M.Sc.', [Role::Dosen]],
                [null, 'Bagus Setyawan, M.Kom.', [Role::Dosen]],
                [null, 'Fitri Handayani, M.T.', [Role::Dosen]],
                [null, 'Rudi Hartono, M.Kom.', [Role::Dosen]],
            ],
            'si' => [
                ['dewi', 'Dr. Dewi Anggraeni, M.M.', [Role::Dosen, Role::Kaprodi]],
                [null, 'Dr. Yudi Prasetya, M.Kom.', [Role::Dosen]],
                [null, 'Nurul Aini, M.Si.', [Role::Dosen]],
                [null, 'Hendri Saputra, M.T.', [Role::Dosen]],
                [null, 'Ratna Dewanti, M.M.', [Role::Dosen]],
                [null, 'Dr. Irwan Kusuma, M.Kom.', [Role::Dosen]],
                [null, 'Sinta Maharani, M.Sc.', [Role::Dosen]],
                [null, 'Eko Prabowo, M.Kom.', [Role::Dosen]],
            ],
        ];

        $out = ['ti' => [], 'si' => []];
        $seq = 1;
        foreach ($rows as $key => $list) {
            foreach ($list as [$username, $name, $roles]) {
                $nidn = '00'.str_pad((string) (10000000 + $seq * 137), 8, '0', STR_PAD_LEFT);
                $user = $this->user($username ?? $nidn, $name, $roles, $hash);
                $lecturer = Lecturer::create([
                    'user_id' => $user->id,
                    'study_program_id' => $programs[$key]->id,
                    'nidn' => $nidn,
                    'name' => $name,
                    'phone' => '0812'.str_pad((string) (30000000 + $seq * 911), 8, '0', STR_PAD_LEFT),
                    'is_active' => true,
                ]);
                if (in_array(Role::Kaprodi, $roles, true)) {
                    $user->studyPrograms()->sync([$programs[$key]->id]);
                }
                $out[$key][] = $lecturer;
                $seq++;
            }
        }

        return $out;
    }

    /**
     * @param  array{ti: StudyProgram, si: StudyProgram}  $programs
     * @param  array{ti: list<Lecturer>, si: list<Lecturer>}  $lecturers
     */
    private function students(array $programs, array $lecturers, string $hash): void
    {
        // [kunci prodi, kode NIM prodi, {angkatan => jumlah}]
        $plan = [
            ['ti', '102', [2022 => 48, 2023 => 60, 2024 => 62, 2025 => 52]],
            ['si', '101', [2022 => 34, 2023 => 40, 2024 => 42, 2025 => 35]],
        ];

        $counter = 0;
        foreach ($plan as [$key, $prodiCode, $cohorts]) {
            $advisors = $lecturers[$key];
            foreach ($cohorts as $cohort => $count) {
                for ($seq = 1; $seq <= $count; $seq++) {
                    $counter++;
                    $nim = substr((string) $cohort, 2).'11'.$prodiCode.str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
                    $first = self::FIRST_NAMES[$counter % count(self::FIRST_NAMES)];
                    $name = $first.' '.self::LAST_NAMES[($counter * 7 + 3) % count(self::LAST_NAMES)];
                    if ($nim === '2311102045') {
                        $name = 'Andi Pratama';
                        $first = 'Andi';
                    }

                    $user = User::create([
                        'username' => $nim, 'name' => $name, 'password' => $hash,
                        'is_active' => true, 'must_change_password' => false,
                    ]);
                    RoleAssignment::create(['user_id' => $user->id, 'role' => Role::Mahasiswa->value]);

                    $student = Student::create([
                        'user_id' => $user->id,
                        'study_program_id' => $programs[$key]->id,
                        'nim' => $nim,
                        'name' => $name,
                        'cohort' => $cohort,
                        'status' => StudentStatus::Aktif,
                        // NIK palsu berawalan 9900 (kode provinsi tidak ada). Sebagian sengaja kosong: bahan validator PDDikti.
                        'nik' => $counter % 13 === 0 ? null : '9900'.str_pad((string) (100000000000 + $counter * 7919), 12, '0', STR_PAD_LEFT),
                        'mother_name' => $counter % 17 === 0 ? null : 'Ibu '.$first,
                        'birth_date' => sprintf('%d-%02d-%02d', $cohort - 19, ($counter % 12) + 1, ($counter % 27) + 1),
                        'phone' => $counter % 19 === 0 ? null : '0813'.str_pad((string) (10000000 + $counter * 5231), 8, '0', STR_PAD_LEFT),
                    ]);

                    AdvisorAssignment::create([
                        'student_id' => $student->id,
                        'lecturer_id' => $advisors[$counter % count($advisors)]->id,
                        'starts_on' => '2026-08-03',
                    ]);
                }
            }
        }
    }

    /** @param  list<Role>  $roles */
    private function user(string $username, string $name, array $roles, string $hash): User
    {
        $user = User::create(['username' => $username, 'name' => $name, 'password' => $hash, 'is_active' => true, 'must_change_password' => false]);
        foreach ($roles as $role) {
            RoleAssignment::create(['user_id' => $user->id, 'role' => $role->value]);
        }

        return $user;
    }
}
