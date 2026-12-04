# Kontrak API — Sesi 2 (`/api/v1`): Kelas, Jadwal & Pembayaran UKT

Konvensi sama dengan `api-sesi-1.md`: sukses `{ "data": … }` atau `{ "data": […], "meta": { "page", "per_page", "total" } }`;
galat `{ "message": "…", "errors": { "field": ["…"] }, "code"? }`. 401 belum masuk · **403 peran/lingkup tidak berhak** · 404 ·
409 konflik keadaan · 413 badan terlalu besar · 422 validasi/aturan bisnis · 429 throttle · 503 penyedia pembayaran belum dikonfigurasi.
Uang = **integer rupiah** (JSON bilangan bulat; desimal ditolak). Tanggal `Y-m-d`; waktu ISO-8601. Badge status selalu
`{ value, label, color, icon }`. Otorisasi memakai **peran aktif** token.

## Kelas paralel & jadwal

| | | Peran |
|---|---|---|
| GET | `/classes` `?academic_period_id&study_program_id&course_id&semester&is_active&q&per_page` (bawaan: periode berjalan). Lingkup: kaprodi = prodinya, dosen = kelas yang diampu | dosen, baak, kaprodi, pimpinan, super_admin |
| GET | `/classes/{id}` | sama (di luar lingkup → 403) |
| POST | `/classes` `{academic_period_id, course_id, section (A-Z0-9, ≤5), capacity (1–500), lecturer_ids[1–6], coordinator_id?, meetings:[{day 1–7, starts_at "HH:MM", ends_at, room_id}]}` → 201 | baak, super_admin |
| PUT | `/classes/{id}` `{section?, capacity?, is_active?, lecturer_ids?, coordinator_id?, meetings?}` (periode & MK tidak dapat dipindah) | baak, super_admin |
| PUT | `/classes/{id}/meetings` `{meetings:[…]}` mengganti seluruh jadwal | baak, super_admin |
| GET | `/schedule` `?range=day\|week&date=Y-m-d` — dosen: pertemuan kelasnya pada periode berjalan; peran lain: `[]` (jadwal mahasiswa diisi dari KRS di Sesi 3) | semua |

Aturan: irisan `start < other.end AND end > other.start` pada hari yang sama untuk **ruang** atau **dosen**; bersentuhan
(10.00 selesai, 10.00 mulai) bukan bentrok. Hanya kelas aktif pada periode yang sama. Bentrok → **422**
`code: "schedule_conflict"`, `errors.meetings[]` menyebut kelas/ruang/dosen/hari/jam. Pertemuan beririsan di dalam satu kelas juga ditolak.
Kapasitas tidak boleh di bawah `enrolled_count` (422). Periode `closed` → 409. Penyimpanan jadwal dalam satu transaksi yang
mengunci baris ruang dan dosen (urut id). `enrolled_count` hanya diubah transaksi KRS (Sesi 3).

## Jenis biaya & tarif (keuangan, super_admin menulis; baak/kaprodi/pimpinan membaca)

| | |
|---|---|
| GET `/fee-types` · POST `/fee-types` `{code ^[A-Z0-9_-]{2,20}$, name, is_active?}` · PUT `/fee-types/{id}` `{name?, is_active?}` | kode tidak dapat diubah; tidak ada DELETE |
| GET `/fee-rates` `?fee_type_id&study_program_id` · POST `/fee-rates` `{fee_type_id, study_program_id, cohort?, ukt_group?, amount}` · PUT `/fee-rates/{id}` `{amount}` | `amount` integer ≥ 0; kombinasi (jenis, prodi, angkatan, golongan) unik (422) |
| PUT `/students/{id}/ukt-group` `{ukt_group: "G2"\|null}` | golongan UKT mahasiswa (keuangan, super_admin) |

Pemilihan tarif: paling spesifik menang — angkatan+golongan › angkatan › golongan › umum prodi. Mengubah tarif **tidak** mengubah tagihan lama.

## Tagihan

| | | Peran |
|---|---|---|
| GET | `/invoices` `?academic_period_id&status&fee_type_id&student_id&study_program_id&overdue=1&q&per_page`. Lingkup: mahasiswa = miliknya, kaprodi = prodinya | mahasiswa, keuangan, kaprodi, pimpinan, super_admin |
| GET | `/invoices/{id}` — memuat `virtual_account` aktif dan `installments` | sama (milik orang lain → 403) |
| GET | `/invoices/generate/preview` `?academic_period_id&fee_type_id&study_program_id?&cohort?` → `{active_in_scope, already_invoiced, to_generate, without_rate, will_create}` (dasar banner "N mahasiswa aktif belum punya tagihan") | keuangan, super_admin |
| POST | `/invoices/generate` `{academic_period_id, fee_type_id, study_program_id?, cohort?, due_date}` → **202** (pekerjaan antre di queue) | keuangan, super_admin |
| GET | `/invoice-generation-runs/{id}` → `status` (antre/berjalan/selesai/gagal), `created_count`, `skipped_existing_count`, `no_rate_count`, `no_rate[{nim,name}]` | keuangan, super_admin |
| POST | `/invoices` `{student_ids[1–500], fee_type_id, amount ≥ 1, due_date, reason (≥5), description?, academic_period_id?}` tagihan tambahan; semua atau tidak sama sekali; sudah ada tagihan jenis itu pada periode itu → 409 | keuangan, super_admin |
| POST | `/invoices/{id}/cancel` `{reason (≥5)}` — tagihan berpembayaran/lunas/batal → 409; VA aktif ikut dibatalkan; baris tidak dihapus | keuangan, super_admin |
| POST | `/invoices/{id}/installment-plan` `{terms 2–12, first_due_date, interval_days?}` **atau** `{installments:[{amount, due_date}]}` (Σ = jumlah tagihan) → 201. Sisa pembulatan masuk termin terakhir | keuangan, super_admin |

Generate **idempoten**: kandidat = mahasiswa `aktif` yang belum punya tagihan (periode, jenis); `UNIQUE(student_id, academic_period_id, fee_type_id)`
+ `INSERT OR IGNORE`. Mahasiswa tanpa tarif dilaporkan di `no_rate`. Pekerjaan hanya diproses sekali (status diklaim atomik).
Produksi: `QUEUE_CONNECTION=database` + `php artisan queue:work`.

Status tagihan: `belum_bayar → menunggu_pembayaran (VA terbit) → cicilan | lunas`; `dibatalkan`. `is_overdue` turunan (jatuh tempo < hari ini kampus dan masih terbuka).

## Virtual Account (mahasiswa pemilik tagihan)

`POST /invoices/{id}/va` → **201** `{invoice, created:true, virtual_account_id}`; permintaan berulang → **200** `created:false` dengan VA yang sama.
VA kedaluwarsa (bawaan 72 jam, `settings.va_expiry_hours`) diganti VA baru. Tagihan lunas/batal → 409. Penyedia belum dikonfigurasi → 503.
Throttle `va`: 10/menit/pengguna. `schedule:run` menjalankan `finance:expire-virtual-accounts` (tiap 10 menit).

## Webhook pembayaran (tanpa token)

`POST /webhooks/payments/{provider}` — header `X-Signature` = HMAC-SHA256 heksadesimal atas **badan mentah** (rahasia dari env; `hash_equals`).
Badan JSON: `{"provider_ref": "…", "va_number": "…", "amount": 3800000, "paid_at": "ISO-8601"}` (`amount` integer ≥ 1).

| Kondisi | Respons |
|---|---|
| badan > `FINANCE_WEBHOOK_MAX_BYTES` (8192) | 413 |
| penyedia tidak dikenal / bukan penyedia aktif | 404 |
| tanda tangan salah/kosong | 401 `Tanda tangan tidak valid.` — tanpa efek |
| JSON/muatan tidak valid (mis. `amount` desimal) | 422 |
| pembayaran dialokasikan | 200 `{"data":{"status":"accepted"}}` |
| `(provider, provider_ref)` sudah ada | 200 `duplicate` — tanpa efek |
| VA tak dikenal, VA kedaluwarsa, tagihan batal/lunas, jumlah lebih/kurang (tanpa cicilan) | 200 `perlu_rekonsiliasi` — dicatat, **tidak dialokasikan** |

Throttle `webhook`: 120/menit/IP. Dengan rencana cicilan, jumlah ≤ sisa dialokasikan ke termin tertua; lunas → VA `dibayar`. Event `PaymentRegistered` → notifikasi mahasiswa.

## Simulator (hanya bila `FINANCE_PROVIDER=simulator`; 404 selain itu; aplikasi menolak boot di produksi bila aktif)

`POST /simulator/invoices/{id}/pay` `{amount?}` — membangun muatan bertanda tangan lalu melewati **jalur webhook yang sama**. Pemilik tagihan, keuangan, super_admin. Tanpa VA aktif → 422.

## Rekonsiliasi (keuangan, super_admin menulis; pimpinan membaca)

| | |
|---|---|
| GET `/payments` `?status&invoice_id&from&to` — nomor VA disamarkan | keuangan, pimpinan, super_admin |
| POST `/payments/{id}/reconcile` `{action:"cocokkan", invoice_id, note?}` — jumlah harus pas/boleh cicilan, selain itu 422 `reconcile_rejected` · `{action:"tolak", note (≥5)}` | keuangan, super_admin |

Hanya pembayaran `perlu_rekonsiliasi` yang dapat diputuskan (selain itu 409). Pembayaran tidak pernah dihapus.

## Dispensasi bertingkat

| | | Peran |
|---|---|---|
| POST | `/dispensations` `{invoice_id, reason (≥10), requested_due_date?}` → 201, tahap `kaprodi`. Satu pengajuan `diproses` per tagihan (409); tagihan orang lain → 404; throttle 5/menit | mahasiswa |
| GET | `/dispensations` `?scope=queue\|all&status` — staf: antrean di tahap perannya (bawaan) atau semua dalam lingkup; mahasiswa: miliknya | mahasiswa, kaprodi, keuangan, pimpinan, super_admin |
| GET | `/dispensations/{id}` — memuat `decisions[]` | sesuai lingkup |
| POST | `/dispensations/{id}/decide` `{decision:"setuju"\|"tolak", note?}` (tolak: catatan ≥ 5) | kaprodi (prodinya), keuangan, pimpinan |

Urutan **kaprodi → keuangan → pimpinan** dipaksa (bukan giliran → 409); satu penolakan menghentikan alur; penyetuju ≠ pemohon (403). Disetujui penuh:
`status = disetujui` (dibaca sebagai izin KRS di Sesi 3) dan `due_date` tagihan bergeser bila tanggal diminta lebih akhir. Tidak mengubah pembayaran/status tagihan.

## Laporan keuangan

| | | Peran |
|---|---|---|
| GET | `/reports/payments/daily` `?from&to` (bawaan 14 hari terakhir) → `days[{date,count,total_rupiah,by_provider[]}]`, `total_rupiah`, `pending_reconciliation{count,total_rupiah}` — hanya pembayaran teralokasi; tanggal = hari kampus (`paid_on`) | keuangan, pimpinan, super_admin |
| GET | `/reports/arrears` → per prodi Σ(`amount − paid_amount`) tagihan terbuka berjatuh tempo < hari ini; kaprodi hanya prodinya | keuangan, kaprodi, pimpinan, super_admin |
| GET | `/reports/arrears/details` `?study_program_id&per_page` — daftar tagihan penyusun angka itu (Σ sama dengan ringkasan) | sama |

## Notifikasi (semua peran, milik sendiri)

`GET /notifications` `?unread=1` → `meta.unread`; `POST /notifications/{id}/read` (milik orang lain → 404). Tanpa nilai, NIK, atau nomor VA penuh.
Pemicu Sesi 2: tagihan terbit/dibatalkan, pembayaran (lunas/cicilan), dispensasi menunggu/diputuskan.

## Audit (`activity_logs`)

`classes.created|updated`, `fees.type_created|type_updated|rate_created|rate_updated|student_group_set`, `invoices.generation_requested|generated|extra_created|cancelled`,
`va.created` (empat digit terakhir), `payments.received` (pelaku kosong; tanpa nomor VA)`|reconciled|reconcile_rejected|simulated`,
`installments.created`, `dispensations.submitted|decided`. Pembayaran dicatat di transaksi yang sama dengan perubahannya.
