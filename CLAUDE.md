# SiakadPro Hermes — Backend (Laravel 13)

Sumber kebenaran ada di `../.claude/`: `prd/siakadpro.md` (PRD, mengikat), `rules/01…19` (aturan kerja, mengikat),
`design/` (prototipe). Baca rules yang relevan sebelum mengubah kode; catat selisih di `rules/19-development-plan.md`.

## Perintah

```
php artisan migrate:fresh --seed      # data demo (hanya non-produksi); kata sandi demo dari SEED_DEMO_PASSWORD atau acak (tampil sekali)
vendor/bin/pint --test                # gaya kode
php artisan test                      # PHPUnit (SQLite memori)
php artisan siakad:make-admin <username> "<nama>"   # Super Admin pertama (kata sandi lewat prompt)
```

## Aturan singkat (rinci di rules)

- Controller tipis: Form Request → Policy → Service → Resource. Logika bisnis hanya di `app/Domain/*/Services`.
- Otorisasi mengikuti **peran aktif token**, bukan gabungan peran. Setiap endpoint sensitif punya test 403.
- Aturan akademik hanya lewat `AcademicRules` (tabel `settings` → `config/academic.php`). Dilarang angka aturan tersebar.
- Uang integer rupiah. Tidak ada `float`/`decimal` untuk uang. Waktu lewat `App\Support\Clock`.
- Jangan menulis rahasia/NIK ke log; `ActivityLogger` dan kanal log sudah menyaring.
- Tanpa Filament/Nova/Livewire/Inertia. Jangan memasang paket asisten/panel baru tanpa keputusan tertulis.
- Jangan mengarang kredensial; kata sandi demo/admin tidak pernah ditulis di repo.
