# SiakadPro Hermes — Backend (Sesi 1)

Laravel 13 + Sanctum. Sesi 1 = **fondasi**: peran & peran aktif, periode akademik per prodi, master data, kurikulum
(prasyarat, CPL/CPMK, matriks), data mahasiswa & dosen, impor CSV dua langkah, audit log, pengaturan aturan akademik.
Kontrak API sesi ini: [`docs/api-sesi-1.md`](docs/api-sesi-1.md). Aturan kerja: `../.claude/rules/`.

## Menjalankan

```
composer install
cp .env.example .env && php artisan key:generate
php artisan migrate:fresh --seed
php artisan serve
```

`.env` bawaan memakai SQLite. Seeder demo mencetak kata sandi acak **sekali** bila `SEED_DEMO_PASSWORD` kosong;
isi `SEED_DEMO_PASSWORD` di `.env` lokal untuk kata sandi tetap. Jangan menyimpan kata sandi di repo.
Produksi: `php artisan siakad:make-admin <username> "<nama>"`; seeder demo menolak berjalan di produksi
kecuali `SEED_ALLOW_PRODUCTION=true`.

## Tes

```
vendor/bin/pint --test
php artisan test
```

Tes memakai SQLite memori dan waktu dibekukan. Pengujian di MySQL belum dijalankan (butuh kredensial dari pemilik proyek).

## Antrean

`QUEUE_CONNECTION=database` di `.env.example` (rules/03). Penerapan impor CSV berjalan sebagai job; di produksi jalankan
`php artisan queue:work` dan `schedule:run` (membersihkan batch impor lama tiap jam). Tes memakai `sync`.
