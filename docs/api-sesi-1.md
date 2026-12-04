# Kontrak API — Sesi 1 (`/api/v1`)

Bentuk umum (rules/15): sukses `{ "data": … }` atau `{ "data": […], "meta": { "page", "per_page", "total" } }`;
galat `{ "message": "…", "errors": { "field": ["…"] } }`. Kode: 401 belum masuk · **403 peran/lingkup tidak berhak** ·
404 · 409 konflik keadaan · 422 validasi/aturan bisnis · 429 throttle. `Authorization: Bearer <token>`.
Badge status selalu `{ value, label, color, icon }` (satu sumber dari Enum). Daftar berpaginasi: `per_page` ≤ 100.

Peran: `mahasiswa dosen baak keuangan kaprodi pimpinan super_admin`. Token membawa **peran aktif**; semua izin
diperiksa terhadap peran aktif saja. Akun dengan `must_change_password` hanya boleh `me`, `auth/*`.

## Auth
| | | Peran |
|---|---|---|
| POST | `/auth/login` `{username, password}` → `{token, token_type, user}` (throttle 5/menit per IP+username) | publik |
| POST | `/auth/logout` | semua |
| GET | `/me` | semua |
| POST | `/auth/switch-role` `{role}` (403 bila peran tidak dimiliki) | semua |
| POST | `/auth/change-password` `{current_password, password, password_confirmation}` | semua |

## Periode & kalender
| | | Peran |
|---|---|---|
| GET | `/periods`, `/periods/{id}`, `/periods/current` (periode berjalan + fase per prodi) | semua |
| POST | `/periods` `{year, term}` · PUT `/periods/{id}` `{name, reason?}` | baak, super_admin |
| POST | `/periods/{id}/activate`, `/periods/{id}/close` (409 bila ada periode lain berjalan / status salah) | baak, super_admin |
| PUT | `/periods/{id}/dates` `{study_program_id, dates:[{type,starts_on,ends_on}], reason?}` (periode ditutup: hanya super_admin + alasan) | baak, super_admin |

## Master data
`GET/POST/PUT` `/faculties`, `/study-programs`, `/rooms` — baca: semua kecuali mahasiswa; tulis: baak, super_admin.
Tidak ada DELETE: nonaktifkan lewat `is_active` (409 bila masih dipakai).

## Kurikulum
| | | Peran |
|---|---|---|
| GET | `/curricula`, `/curricula/{id}`, `/curricula/{id}/courses`, `/curricula/{id}/cpl-matrix`, `/courses/{id}`, `/courses/{id}/cpmks`, `/study-programs/{id}/cpls` | semua kecuali keuangan |
| POST/PUT | `/curricula`, `/curricula/{id}/courses`, `/courses/{id}` | baak, super_admin |
| PUT | `/courses/{id}/prerequisites` `{prerequisites:[{prerequisite_id, min_grade?, allow_concurrent?}]}` — tolak diri sendiri, lintas kurikulum, siklus, urutan semester | baak, super_admin |
| POST/PUT/DELETE | `/study-programs/{id}/cpls`, `/cpls/{id}`, `/courses/{id}/cpmks`, `/cpmks/{id}` (409 bila dipetakan/dipakai komponen nilai) | baak, super_admin |
| PUT | `/cpmks/{id}/cpl-mapping` `{mappings:[{cpl_id, weight}]}` (Σ bobot ≤ 100, CPL harus prodi yang sama) | baak, super_admin |

## Mahasiswa & dosen
| | | Peran |
|---|---|---|
| GET | `/students` `?q&study_program_id&cohort&status` · `/students/{id}` — lingkup: kaprodi = prodinya, dosen = anak wali, mahasiswa = dirinya | dosen, baak, keuangan, kaprodi, pimpinan, super_admin (mhs: hanya `show` diri) |
| POST/PUT | `/students`, `/students/{id}` (NIM tidak dapat diubah) · POST `/students/{id}/deactivate\|activate` · PUT `/students/{id}/advisor` `{lecturer_id}` | baak, super_admin |
| GET/POST/PUT | `/lecturers`, `/lecturers/{id}` · POST `/lecturers/{id}/deactivate\|activate` | baca: dosen (diri), baak, kaprodi, pimpinan, super_admin; tulis: baak, super_admin |

`nik`, `mother_name`, `birth_date`, `phone` mahasiswa hanya muncul untuk **baak** dan **super_admin**.
Akun login dibuat otomatis (kata sandi acak, wajib ganti); kata sandi awal tidak pernah ditampilkan — Super Admin mereset.

## Impor CSV dua langkah (baak, super_admin; batch hanya untuk pembuat + super_admin)
| | |
|---|---|
| GET `/imports/templates/{students\|lecturers}` | templat CSV |
| POST `/imports/preview` (multipart `type`, `file`) | **tidak menulis** ke tabel domain → `{id, counts:{baru,ubah,duplikat,invalid}}` |
| GET `/imports/{id}` · `/imports/{id}/rows?status=&per_page=` · `/imports/{id}/errors` (CSV) | ringkasan, baris + alasan, laporan galat |
| POST `/imports/{id}/apply` → 202 | kunci atomik `siap → berjalan → selesai`; 409 bila sudah diterapkan/berjalan |

## Super Admin
`GET/POST /users`, `GET /users/{id}`, `PUT /users/{id}/roles`, `PUT /users/{id}/program-scopes`,
`POST /users/{id}/activate|deactivate|reset-password` (kata sandi sementara tampil sekali) ·
`GET/PUT /settings` (aturan akademik) · `GET /activity-logs` (`?action=&user_id=&subject_type=&from=&to=`).
