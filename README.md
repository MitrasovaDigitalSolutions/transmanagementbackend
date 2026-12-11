# TransManagement

Backend API manajemen armada: kendaraan, tipe kendaraan, crew, jadwal harian, booking multi-bus (driver/kondektur/marketing), role & permission, serta gallery media.

Dokumen: [plan.md](plan.md) (backend), [frontend-plan.md](frontend-plan.md) (handover frontend), [frontend-booking-plan.md](frontend-booking-plan.md) (delta booking untuk frontend), [DEPLOY.md](DEPLOY.md) (production).

Stack: **Laravel 12 API-only**, Sanctum, spatie/laravel-permission, PHPUnit, Pint. SQLite untuk lokal/test, PostgreSQL untuk production.

## Setup Lokal

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed
php artisan storage:link
php artisan serve
```

Windows (PowerShell):

```powershell
composer install
Copy-Item .env.example .env
php artisan key:generate
New-Item database/database.sqlite -ItemType File -Force
php artisan migrate --seed
php artisan storage:link
php artisan serve
```

Seeder membuat role `superadmin`, `admin`, `crew` dan akun superadmin:

- Email: `SUPERADMIN_EMAIL` (default `admin@transmanagement.test`)
- Password: `SUPERADMIN_PASSWORD` (default `password` di lokal)

## Production (PostgreSQL)

Set di `.env`:

```env
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=transmanagement
DB_USERNAME=...
DB_PASSWORD=...

SUPERADMIN_EMAIL=admin@example.com
SUPERADMIN_PASSWORD=password-yang-kuat
```

`SUPERADMIN_PASSWORD` wajib diisi di production; seeder akan menolak password kosong. Jalankan `php artisan migrate --seed` dan `php artisan storage:link`.

## API

Base URL: `/api/v1`. Kirim header `Authorization: Bearer <token>` untuk endpoint selain login dan file dokumen bertanda tangan. Login dibatasi 10 percobaan/menit.

| Grup | Endpoint |
| :--- | :--- |
| Health | `GET /health` (publik) |
| Auth | `POST /auth/login`, `GET /auth/me`, `POST /auth/logout` |
| Tipe kendaraan | `GET/POST /vehicle-types`, `GET/PUT/DELETE /vehicle-types/{id}` |
| Kendaraan | `GET/POST /vehicles`, `GET/PUT/DELETE /vehicles/{id}` |
| Lampiran | `POST /vehicles/{id}/attachments`, `POST /crews/{id}/attachments` |
| Crew | `GET/POST /crews`, `GET/PUT/DELETE /crews/{id}` |
| Jadwal | `GET /schedules`, `GET /schedules/daily?date=YYYY-MM-DD`, `POST /schedules`, `GET/PUT/DELETE /schedules/{id}`, `GET /schedules/{id}/spj`, `GET /schedules/{id}/spj/pdf` |
| Booking | `GET/POST /bookings`, `GET/PUT/DELETE /bookings/{id}`, `POST /bookings/{id}/settle`, `POST /bookings/bulk-settle`, `GET /bookings/{id}/kwitansi`, `GET /bookings/{id}/kwitansi/pdf` |
| Fasilitas | `GET/POST /facilities`, `GET/PUT/DELETE /facilities/{id}` |
| Jadwal publik | `GET /public/schedules` (publik, throttle 60/menit) |
| Kendaraan publik | `GET /public/vehicles` (publik, throttle 60/menit) |
| Pengaturan | `GET/PUT /settings/public-schedule` (tampilkan/sembunyikan crew di jadwal publik) |
| Profil perusahaan | `GET/PUT /settings/company`, `POST/DELETE /settings/company/logo`, `POST/DELETE /settings/company/admin-signature` (nama, tagline, telepon, admin, logo, tanda tangan admin, bank, alamat kantor) |
| Profil perusahaan publik | `GET /public/company` (publik, throttle 60/menit; nama, tagline, telepon, logo, bank, alamat kantor; tanpa data admin) |
| User | `GET/POST /users`, `GET/PUT/DELETE /users/{id}` |
| Role | `GET/POST /roles`, `GET/PUT/DELETE /roles/{id}`, `GET /permissions` |
| Media | `GET /media`, `PUT /media/{id}`, `POST /media/{id}/replace`, `DELETE /media/{id}` |
| Analitik | `GET /analytics/overview` (permission `analytics.view`) |
| Laporan | `GET /reports/vehicles`, `GET /reports/marketing` (permission `analytics.view`) |
| File dokumen | `GET /attachments/{id}/file` (signed URL, 30 menit) |

Crew tidak punya tipe; role driver/kondektur/marketing ditentukan saat booking atau jadwal manual. SIM hanya data inventaris opsional; `has_sim` menandai kelengkapan SIM untuk informasi UI, bukan syarat penugasan.

Response sukses: `{ success, message?, data }`. List memakai `data` + `meta` pagination. Error validasi: `{ success: false, message, errors }`.

`GET /public/vehicles` hanya mengembalikan kendaraan berstatus `active`, urut `code`, tanpa pagination. Field: `id`, `code`, `name`, `plate_number`, `seat_capacity`, `year`, `vehicle_type { id, name }`, `thumbnail_url` (cover), `photos: [{ id, url }]`. `notes`, status internal, dan dokumen tidak pernah diekspos.

## Dokumentasi API

- Swagger UI: `/docs`
- Spesifikasi OpenAPI: `/openapi.json`

Spesifikasi dibuat dengan Scramble (dev dependency) dan di-commit sebagai file statis. Setelah route/validation berubah, regenerate:

```bash
composer openapi
```

Lalu commit `public/openapi.json`. Image production tidak menginstal Scramble (`composer install --no-dev`), tapi `/docs` tetap jalan dari file statis.

## Deploy

Production: `http://43.157.197.42:8090` — docs `/docs`, health `/api/v1/health`.

Lihat [DEPLOY.md](DEPLOY.md). Ringkas: image `ghcr.io/mitrasovadigitalsolutions/transmanagementbackend:latest`, port host `8090`, deploy manual via Docker Compose di VPS. CI GitHub Actions menjalankan test lalu build & push image ke GHCR saat push ke `main`.

## Role

| Role | Akses |
| :--- | :--- |
| superadmin | Semua, termasuk role & permission |
| admin | Operasional (kendaraan, tipe, crew, jadwal, booking, fasilitas), user, lihat role, media |
| crew | Read-only `vehicles.view` + `schedules.view` |

Hanya superadmin yang bisa memberi role `superadmin` atau mengubah/menghapus akun superadmin. Role `superadmin` tidak bisa diubah/dihapus, dan minimal satu akun superadmin harus tetap ada.

## Aturan Jadwal

- Satu record per kendaraan per tanggal (`vehicle_id` + `schedule_date` unik).
- `POST /schedules` menerima `schedule_date` **atau** `start_date` + `end_date`; rentang disimpan per tanggal.
- Input ulang tanggal yang sama meng-update record (bukan duplikat).
- Crew tidak boleh bertugas di dua kendaraan pada tanggal yang sama.
- SIM bersifat inventaris opsional; tidak ada kewajiban SIM saat menugaskan driver/kondektur.
- Status jadwal: `ready`, `in_use`, `maintenance`, `off`.
- `GET /schedules/daily` mengembalikan semua kendaraan; yang belum punya record berstatus `ready` dengan `is_recorded=false`.
- `GET /public/schedules` hanya menampilkan record jadwal yang sudah ada (tanpa kendaraan kosong), default hari ini (Asia/Jakarta), filter `date` atau `from`+`to`. Driver/kondektur hanya dikirim jika toggle `show_crew` aktif; data sensitif crew (NIK, SIM, telepon, alamat, catatan) tidak pernah diekspos.

## Booking

- Satu booking punya customer inline, satu marketing (crew aktif mana pun), banyak bus, satu titik penjemputan (free text), serta harga, DP, dan pelunasan per bus. `total_price`, `dp_amount`, dan `settlement_amount` booking adalah jumlah dari nilai per bus; `paid_amount` = `dp_amount + settlement_amount`.
- Harga dan DP diisi per armada lewat `vehicles.*.price` dan `vehicles.*.dp_amount` (integer rupiah, harga wajib >= 0, DP opsional default 0). `total_price`/`dp_amount`/`settlement_amount`/`paid_amount` dihitung server dan tidak diterima sebagai input create/update.
- Setiap booking mendapat `booking_code` unik `BK-{Ymd start_date}-{id 4 digit}`, mis. `BK-20261209-0001`, dibuat setelah insert dalam transaksi yang sama.
- `pickup_point` opsional (free text, maks. 150) untuk titik penjemputan.
- `passenger_count` opsional (integer >= 1) untuk jumlah penumpang; tidak memengaruhi lock/rebuild schedule.
- Tiap bus punya driver dan kondektur **opsional**; keduanya cukup crew aktif, SIM tidak wajib.
- `POST /bookings` membuat satu schedule per bus per tanggal dengan status `booked`; semua dicek dalam satu transaksi.
- Jika bus/crew bentrok, seluruh booking rollback (tidak ada partial).
- Schedule `booked` tidak bisa diubah/dihapus lewat `/schedules`; cancel lewat `DELETE /bookings/{id}`.
- `PUT /bookings/{id}` bisa mengubah customer/marketing/harga/DP/jam/tujuan/titik jemput/catatan/jumlah penumpang sekaligus tanggal, bus, dan crew per bus (berlaku untuk semua tanggal). Reschedule/rebuild schedule dilakukan atomik tanpa cancel/rebook; konflik membalas 422 dan me-rollback ke data lama. Jika `vehicles` dikirim, `total_price`/`dp_amount` dihitung ulang dari per bus; item tanpa `dp_amount` mempertahankan DP lama (item baru default 0). `settlement_amount` per bus dipertahankan sebagai riwayat (bus baru default 0), dan `settlement_amount` booking selalu jumlah dari nilai per bus.
- DP per bus boleh 0 dan tidak boleh melebihi harga bus tersebut (error `vehicles.{index}.dp_amount`). `payment_status` dihitung dari `paid_amount` (`dp_amount + settlement_amount`) terhadap total harga: `unpaid` jika 0, `paid` jika >= total, selain itu `dp_paid`. `remaining_amount` = `max(total_price - paid_amount, 0)`.
- `POST /bookings/{id}/settle` (permission `bookings.update`, crew 403) mencatat pelunasan terpisah dari DP tanpa menimpa riwayat DP: tiap `booking_vehicles.settlement_amount` = `max(price - dp_amount, 0)` dan `bookings.settlement_amount` = jumlah nilai per bus, dalam satu transaksi, tanpa mengubah status booking maupun schedule. `dp_amount` tidak pernah diubah. Booking `cancelled` atau `total_price <= 0` dibalas 422 (`Booking sudah dibatalkan.` / `Harga armada belum diisi.`); booking yang sudah `paid` tetap 200 dengan pesan `Booking sudah lunas.` Sukses normal membalas detail booking (format `show`, termasuk `dp_amount`/`settlement_amount`/`paid_amount` per booking dan per bus) dengan `payment_status=paid` dan pesan `Booking berhasil dilunasi.`
- `POST /bookings/bulk-settle` body `{ "booking_ids": [1,2] }` (maks. 100, permission `bookings.update`) memakai aturan settle yang sama untuk banyak booking secara atomik. Booking yang sudah `paid` dilewati; jika ada booking cancelled atau tanpa harga, seluruh proses rollback 422. Response memuat `meta.settled` dan `meta.already_paid`.
- Fasilitas dipilih per booking (bukan per bus) lewat `facility_ids` opsional di `POST`/`PUT`; hanya fasilitas `is_active` yang diterima. Response booking memuat `facilities: [{ id, name }]`. `PUT` tanpa `facility_ids` tidak mengubah fasilitas yang sudah ada.
- Customer, harga, DP, pelunasan, dan marketing tidak pernah dikirim ke endpoint publik.
- `GET /bookings` mendukung `sort=start_date|created_at` (default `start_date`) dan `direction=asc|desc` (default `desc`).
- `GET /bookings/{id}/kwitansi` (permission `bookings.view`) mengembalikan JSON kwitansi: profil perusahaan (termasuk tagline), objek `admin { name, signature_url }`, `booking_code`, customer, marketing, tanggal, daftar bus + harga/DP/pelunasan per bus, fasilitas, total/DP/pelunasan/`paid_amount`/sisa/status bayar, `received_by_name` (nama admin, fallback `null`), dan `generated_at`. Tidak mengubah lock schedule.
- `GET /schedules/{id}/spj` (permission `bookings.view`) mengembalikan JSON SPJ per bus/tanggal: profil perusahaan, objek `admin { name, signature_url }`, `spj_number` (`booking_code-vehicle_code`), data booking/customer/marketing, kendaraan, driver/kondektur, fasilitas, catatan, `received_by_name` (nama admin, fallback `null`), dan `generated_at`. Jadwal manual tanpa `booking_id` dibalas 422. Crew tidak punya `bookings.view` sehingga tidak bisa mengakses SPJ.
- `GET /bookings/{id}/kwitansi/pdf` dan `GET /schedules/{id}/spj/pdf` (permission `bookings.view`) mengembalikan file `application/pdf` dengan nama `kwitansi-{booking_code}.pdf` dan `spj-{booking_code}-{vehicle_code}.pdf`. Keduanya memakai data builder yang sama dengan JSON; logo perusahaan dan tanda tangan admin dikirim sebagai base64 agar tampil di PDF. Blok tanda tangan memakai label "Diterima oleh," / "Admin" dengan nama admin di bawah garis. Jadwal manual tanpa booking tetap 422.
- PDF dibuat dengan `barryvdh/laravel-dompdf` (`^3.1`). Runtime butuh ekstensi PHP `gd` (render logo), `dom`, dan `mbstring`; image production sudah memasang `gd` beserta `libpng`, `libjpeg`, dan `libfreetype`.
- Kontrak frontend: [frontend-booking-plan.md](frontend-booking-plan.md).

## Analitik

`GET /analytics/overview` (permission `analytics.view`, admin/superadmin; crew 403) mengembalikan KPI, tren, dan breakdown booking untuk grafik dashboard. Query opsional: `from`, `to` (tanggal inklusif, default awal/akhir bulan berjalan Asia/Jakarta), `granularity` (`day|week|month`, default `day`), `date_basis` (`start_date|created_at`, default `start_date`), `marketing_id`, `vehicle_type_id`, `status` (`confirmed|cancelled`). `to` harus >= `from`.

Definisi revenue:

- **Revenue** = `paid_amount` (`dp_amount + settlement_amount`) booking **confirmed**.
- **Gross booking value** = `total_price` booking confirmed.
- **Outstanding** = `remaining_amount` booking confirmed.
- Booking `cancelled` hanya masuk hitungan `bookings_cancelled` (dan `cancelled` di trend/marketing), tidak pernah ke revenue/gross/outstanding.
- Belum ada riwayat tanggal pembayaran; revenue adalah posisi terbayar saat ini, ditempatkan pada periode menurut `date_basis`.
- Status `paid`/`dp_paid`/`unpaid` memakai accessor `payment_status` booking.
- Revenue per tipe kendaraan dialokasikan proporsional terhadap harga bus dalam booking (dibulatkan); revenue per kendaraan tidak dihitung. Utilisasi memakai semua hari kalender dan hanya kendaraan `active`.
- Tanpa data: KPI nol dan array kosong (trend tetap berisi bucket nol sesuai rentang), bukan error.

## Laporan

Dua endpoint JSON laporan (permission `analytics.view`, admin/superadmin; crew 403):

- `GET /reports/vehicles` — laporan per kendaraan (utilisasi, hari bertugas driver/kondektur, nilai booking, detail booking per bus).
- `GET /reports/marketing` — laporan per marketing (booking, revenue, penumpang, customer unik, detail booking).

Query umum:

- `from`, `to` tanggal inklusif; default awal/akhir bulan berjalan Asia/Jakarta; `to` wajib >= `from` (422).
- `status` opsional `confirmed|cancelled` — memfilter status booking pada baris/detail; total mengikuti filter.
- `include_bookings` boolean default `true`; `false` menghilangkan `bookings_detail` di setiap baris.
- Basis tanggal tetap `start_date` booking (tanggal trip); response `period.date_basis = "start_date"`.
- Filter kendaraan: `vehicle_id`, `vehicle_type_id` (harus ada). Filter marketing: `marketing_id` (harus ada).

Definisi angka:

- **Gross booking value** = jumlah `booking_vehicles.price` booking **confirmed** (laporan kendaraan) / `bookings.total_price` booking confirmed (laporan marketing).
- **DP** = jumlah `booking_vehicles.dp_amount` / `bookings.dp_amount` confirmed; **settlement** = jumlah `settlement_amount` confirmed; **paid** = DP + settlement.
- **Outstanding** = `max(gross - paid, 0)` per baris. Booking `cancelled` tidak pernah masuk gross/DP/settlement/paid/outstanding.
- Laporan kendaraan: `booked_days` = tanggal unik schedule `booked` dalam periode; `utilization_pct` = `booked_days / jumlah hari kalender periode x 100` (2 desimal, semua hari). `driver_days`/`kondektur_days` = tanggal unik schedule booking confirmed dengan `driver_id`/`kondektur_id` terisi.
- Laporan kendaraan menampilkan semua kendaraan `active` urut `code` (kecuali filter `vehicle_id`); kendaraan tanpa booking tetap muncul dengan angka nol. **Tidak ada jumlah penumpang per kendaraan.**
- Laporan marketing hanya menampilkan marketing yang punya booking pada periode (urut nama). `average_booking_value` = gross / jumlah booking confirmed (0 jika kosong); `passengers` = jumlah `passenger_count` confirmed; `unique_customers` = nomor telepon customer unik confirmed (di-trim; null/`''`/`-` diabaikan).
- Total tidak menjumlahkan `rows[].bookings` (booking multi-bus bisa dihitung lebih dari sekali per baris); total booking dihitung distinct di level booking, nominal uang dijumlahkan dari nilai per bus sehingga tidak dobel.
- Tanpa data: `success: true`, `rows: []` (laporan marketing) atau baris kendaraan bernilai nol, dan total nol.
- Kontrak JSON detail untuk frontend: [frontend-plan.md](frontend-plan.md) dan [frontend-booking-plan.md](frontend-booking-plan.md).

## Media

- Thumbnail kendaraan (cover tunggal): disk `public`, maks. 5 MB (jpg/jpeg/png/webp). Upload baru mengganti cover lama.
- Foto kendaraan (`category=photo`): disk `public`, maks. 5 MB (jpg/jpeg/png/webp), jumlah bebas; upload baru tidak menghapus foto lama.
- Logo perusahaan: disk `public`, maks. 5 MB (jpg/jpeg/png/webp), diakses lewat `logo_url`.
- Tanda tangan admin: PNG transparan, disk `public`, maks. 2 MB, disimpan di `company/signatures`, diakses lewat `admin_signature_url`; tidak pernah dikirim di `GET /public/company`.
- Dokumen kendaraan/crew: disk `private`, maks. 10 MB (jpg/jpeg/png/webp/pdf), diakses via signed URL 30 menit.
- Gallery membaca tabel `attachments`; file liar di disk tidak ditampilkan.

## Test

```bash
php artisan test
```

Test memakai SQLite in-memory (`phpunit.xml`).
