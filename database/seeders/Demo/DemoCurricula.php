<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

/**
 * Data kurikulum demo. SKS dan struktur adalah CONTOH (bukan kebijakan kampus nyata).
 * Baris: [semester, nama, SKS, [nama prasyarat], [nomor CPL], jenis].
 */
final class DemoCurricula
{
    /** @return list<array{0: string, 1: string}> */
    public static function tiCpls(): array
    {
        return [
            ['CPL01', 'Bertakwa, berpancasila, dan menjunjung etika profesi.'],
            ['CPL02', 'Menguasai konsep matematika dan dasar komputasi.'],
            ['CPL03', 'Menerapkan algoritma dan struktur data untuk menyelesaikan masalah.'],
            ['CPL04', 'Merancang dan mengembangkan perangkat lunak secara sistematis.'],
            ['CPL05', 'Merancang dan mengelola basis data serta sistem informasi.'],
            ['CPL06', 'Mengelola jaringan komputer dan keamanan informasi.'],
            ['CPL07', 'Menerapkan kecerdasan buatan dan analitik data.'],
            ['CPL08', 'Bekerja dalam tim, mengelola proyek, dan berkomunikasi secara efektif.'],
        ];
    }

    /** @return list<array{0: string, 1: string}> */
    public static function siCpls(): array
    {
        return [
            ['CPL01', 'Bertakwa, berpancasila, dan menjunjung etika profesi.'],
            ['CPL02', 'Menguasai konsep dasar matematika, statistika, dan komputasi.'],
            ['CPL03', 'Menganalisis kebutuhan dan merancang sistem informasi organisasi.'],
            ['CPL04', 'Merancang dan mengelola basis data.'],
            ['CPL05', 'Bekerja dalam tim dan berkomunikasi secara efektif.'],
        ];
    }

    /** 8 semester x 18 SKS = 144 SKS. @return list<array{0: int, 1: string, 2: int, 3: list<string>, 4: list<int>, 5: string}> */
    public static function ti(): array
    {
        return [
            [1, 'Pendidikan Agama', 2, [], [1], 'wajib'],
            [1, 'Pancasila', 2, [], [1], 'wajib'],
            [1, 'Bahasa Indonesia', 2, [], [8], 'wajib'],
            [1, 'Matematika Dasar', 3, [], [2], 'wajib'],
            [1, 'Algoritma dan Pemrograman', 4, [], [3, 4], 'wajib'],
            [1, 'Pengantar Teknologi Informasi', 3, [], [2, 8], 'wajib'],
            [1, 'Bahasa Inggris', 2, [], [8], 'wajib'],

            [2, 'Kewarganegaraan', 2, [], [1], 'wajib'],
            [2, 'Kalkulus', 3, ['Matematika Dasar'], [2], 'wajib'],
            [2, 'Struktur Data', 4, ['Algoritma dan Pemrograman'], [3], 'wajib'],
            [2, 'Logika Informatika', 3, [], [2], 'wajib'],
            [2, 'Sistem Digital', 3, [], [2], 'wajib'],
            [2, 'Pemrograman Berorientasi Objek', 3, ['Algoritma dan Pemrograman'], [4], 'wajib'],

            [3, 'Aljabar Linear', 3, ['Kalkulus'], [2], 'wajib'],
            [3, 'Basis Data', 4, ['Struktur Data'], [5], 'wajib'],
            [3, 'Organisasi dan Arsitektur Komputer', 3, ['Sistem Digital'], [2, 6], 'wajib'],
            [3, 'Matematika Diskrit', 3, ['Logika Informatika'], [2], 'wajib'],
            [3, 'Analisis Algoritma', 3, ['Struktur Data'], [3], 'wajib'],
            [3, 'Statistika', 2, ['Kalkulus'], [2, 7], 'wajib'],

            [4, 'Sistem Operasi', 3, ['Organisasi dan Arsitektur Komputer'], [6], 'wajib'],
            [4, 'Jaringan Komputer', 3, ['Organisasi dan Arsitektur Komputer'], [6], 'wajib'],
            [4, 'Rekayasa Perangkat Lunak', 3, ['Pemrograman Berorientasi Objek'], [4, 8], 'wajib'],
            [4, 'Pemrograman Web', 4, ['Basis Data', 'Pemrograman Berorientasi Objek'], [4, 5], 'wajib'],
            [4, 'Interaksi Manusia dan Komputer', 3, [], [4, 8], 'wajib'],
            [4, 'Kecerdasan Buatan', 2, ['Matematika Diskrit'], [7], 'wajib'],

            [5, 'Pemrograman Web Lanjut', 3, ['Pemrograman Web'], [4], 'wajib'],
            [5, 'Pemrograman Mobile', 3, ['Pemrograman Berorientasi Objek'], [4], 'wajib'],
            [5, 'Keamanan Informasi', 3, ['Jaringan Komputer'], [6], 'wajib'],
            [5, 'Pembelajaran Mesin', 3, ['Statistika', 'Kecerdasan Buatan'], [7], 'wajib'],
            [5, 'Manajemen Proyek TI', 3, ['Rekayasa Perangkat Lunak'], [8], 'wajib'],
            [5, 'Metodologi Penelitian', 3, ['Statistika'], [2, 8], 'wajib'],

            [6, 'Komputasi Awan', 3, ['Jaringan Komputer'], [6], 'wajib'],
            [6, 'Data Mining', 3, ['Pembelajaran Mesin'], [7], 'wajib'],
            [6, 'Pengujian Perangkat Lunak', 3, ['Rekayasa Perangkat Lunak'], [4], 'wajib'],
            [6, 'Sistem Terdistribusi', 3, ['Sistem Operasi', 'Jaringan Komputer'], [6], 'wajib'],
            [6, 'Etika Profesi', 2, [], [1], 'wajib'],
            [6, 'Kerja Praktik', 2, [], [8], 'wajib'],
            [6, 'Pilihan I', 2, [], [4], 'pilihan'],

            [7, 'Kewirausahaan Teknologi', 2, [], [8], 'wajib'],
            [7, 'Seminar Proposal', 2, ['Metodologi Penelitian'], [8], 'wajib'],
            [7, 'Pilihan II', 3, [], [7], 'pilihan'],
            [7, 'Pilihan III', 3, [], [6], 'pilihan'],
            [7, 'Kuliah Kerja Nyata', 4, [], [1, 8], 'wajib'],
            [7, 'Proyek Perangkat Lunak', 4, ['Pengujian Perangkat Lunak', 'Manajemen Proyek TI'], [4, 8], 'wajib'],

            [8, 'Skripsi', 6, ['Seminar Proposal'], [2, 8], 'wajib'],
            [8, 'Pilihan IV', 3, [], [7], 'pilihan'],
            [8, 'Pilihan V', 3, [], [5], 'pilihan'],
            [8, 'Praktik Industri', 6, ['Kerja Praktik'], [8], 'wajib'],
        ];
    }

    /** Kurikulum SI tahap awal (semester 1-3). @return list<array{0: int, 1: string, 2: int, 3: list<string>, 4: list<int>, 5: string}> */
    public static function si(): array
    {
        return [
            [1, 'Pendidikan Agama', 2, [], [1], 'wajib'],
            [1, 'Pancasila', 2, [], [1], 'wajib'],
            [1, 'Bahasa Indonesia', 2, [], [5], 'wajib'],
            [1, 'Matematika Bisnis', 3, [], [2], 'wajib'],
            [1, 'Dasar Pemrograman', 4, [], [2, 3], 'wajib'],
            [1, 'Pengantar Sistem Informasi', 3, [], [3], 'wajib'],
            [1, 'Bahasa Inggris', 2, [], [5], 'wajib'],

            [2, 'Kewarganegaraan', 2, [], [1], 'wajib'],
            [2, 'Statistika Bisnis', 3, ['Matematika Bisnis'], [2], 'wajib'],
            [2, 'Pengantar Basis Data', 4, ['Dasar Pemrograman'], [4], 'wajib'],
            [2, 'Akuntansi Dasar', 3, [], [3], 'wajib'],
            [2, 'Analisis Proses Bisnis', 3, ['Pengantar Sistem Informasi'], [3], 'wajib'],

            [3, 'Analisis dan Perancangan Sistem', 4, ['Analisis Proses Bisnis'], [3], 'wajib'],
            [3, 'Basis Data Lanjut', 3, ['Pengantar Basis Data'], [4], 'wajib'],
            [3, 'Jaringan Komputer', 3, [], [2], 'wajib'],
            [3, 'Pemrograman Web', 4, ['Dasar Pemrograman'], [3, 4], 'wajib'],
            [3, 'Komunikasi Profesional', 2, [], [5], 'wajib'],
        ];
    }
}
