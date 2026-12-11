# TransManagement — Rencana Backend Manajemen Armada

Status: **implementasi selesai (M1-M5)** - 165 test hijau. Catatan operasional ada di bagian 11.

## 1. Tujuan & Scope

Backend API untuk mengelola armada kendaraan (bukan hanya bus), crew, jadwal ketersediaan armada per hari, booking multi-bus, plus role & permission.

**In scope**
- Auth token (Sanctum), user admin/operator/crew.
- Master tipe kendaraan (bus, elf, hiace, MPV, dll).
- CRUD kendaraan, crew, jadwal.
- Booking multi-bus: customer inline, marketing wajib, harga + DP + pelunasan per bus, total/DP/settlement booking dihitung server, riwayat DP tidak ditimpa saat settle.
- Upload thumbnail kendaraan + dokumen penting (STNK/KIR) dan dokumen crew (foto SIM).
- Gallery media: lihat/cari semua gambar & dokumen, ganti file, edit label, hapus.
- Tampilan jadwal per kendaraan (kalender) dan per hari (kendaraan mana yang ready).
- Role & permission dinamis (admin bisa buat role + atur permission).
- Seeder role/permission + akun superadmin.
- Feature test untuk aturan bisnis utama.

**Out of scope (bisa menyusul)**
Frontend, tiket penumpang, payment gateway, GPS tracking, work order maintenance, multi-tenant.

## 2. Stack & Konvensi

Mengikuti format LandingPage:

- Laravel 12, PHP 8.2, **PostgreSQL 14+ untuk production; SQLite untuk lokal & test**.
- `laravel/sanctum` untuk token API.
- `spatie/laravel-permission` untuk role & permission.
- `barryvdh/laravel-dompdf:^3.1` untuk PDF kwitansi/SPJ; runtime butuh ekstensi PHP `gd` (logo), `dom`, dan `mbstring`.
- PHPUnit + Pint.
- API-only, prefix `/api/v1`.
- Pencarian teks pakai `whereLike(..., caseSensitive: false)` supaya portable SQLite & PostgreSQL.
- Tipe kolom migrasi portable (tanpa `unsigned`/`year` MySQL-specific).
- File upload: thumbnail di disk `public`; dokumen sensitif (STNK/KIR/SIM) di disk `private`, diakses lewat signed URL sementara. Butuh `php artisan storage:link` untuk thumbnail.
- Controller di `app/Http/Controllers/Api/V1` (tanpa subfolder `Admin`, karena semua endpoint memang management; akses dibatasi permission).
- Model di `app/Models`, validasi inline di controller (konvensi LandingPage).
- Response wrapper konsisten:
  - Sukses: `{ "success": true, "message": "...", "data": ... }`
  - List: `{ "success": true, "data": [...], "meta": { current_page, last_page, per_page, total } }`
  - Error validasi: `{ "success": false, "message": "...", "errors": { ... } }`

## 3. Role & Permission

| Role | Hak |
| :--- | :--- |
| **superadmin** | Semua permission, termasuk kelola role & user. |
| **admin** | CRUD kendaraan, tipe kendaraan, crew, jadwal, booking, fasilitas, kelola user, lihat daftar role (untuk assign), kelola gallery media, profil perusahaan. Tidak bisa CRUD role/permission. |
| **crew** | `vehicles.view`, `schedules.view` saja (read-only). Satu akun global untuk crew. |

Daftar permission:

```
vehicles.view          vehicles.create          vehicles.update          vehicles.delete
vehicle-types.view     vehicle-types.create     vehicle-types.update     vehicle-types.delete
crews.view             crews.create             crews.update             crews.delete
schedules.view         schedules.create         schedules.update         schedules.delete
bookings.view          bookings.create          bookings.update          bookings.delete
users.view             users.create             users.update             users.delete
roles.view             roles.create             roles.update             roles.delete
media.view             media.update             media.delete
settings.update
analytics.view
```

Catatan:
- Akun crew dibuat admin, bukan register publik.
- Permission dicek di server (middleware `permission:`), bukan hanya disembunyikan di frontend.

## 4. Data Model

### users
Tabel bawaan Laravel (`name`, `email`, `password`) + tabel Spatie (`roles`, `permissions`, pivot).

### vehicle_types
| Kolom | Tipe | Aturan |
| :--- | :--- | :--- |
| id | bigint | PK |
| name | string(50) | unik — mis. Bus, Elf, Hiace, MPV |
| description | string(255), nullable | keterangan |
| timestamps | | |

### vehicles
| Kolom | Tipe | Aturan |
| :--- | :--- | :--- |
| id | bigint | PK |
| vehicle_type_id | FK vehicle_types | restrict on delete |
| code | string(30) | unik — kode/nomor lambung |
| name | string(100) | nama kendaraan |
| plate_number | string(20) | unik — plat nomor |
| seat_capacity | unsignedSmallInteger | kapasitas kursi |
| year | smallInteger, nullable | tahun |
| status | string | `active` / `inactive`, default `active` |
| notes | text, nullable | catatan |
| timestamps | | |

### crews
| Kolom | Tipe | Aturan |
| :--- | :--- | :--- |
| id | bigint | PK |
| name | string(100) | |
| nik | string(16), nullable | unik |
| phone | string(30), nullable | |
| sim_number | string(30), nullable | inventaris opsional; tidak wajib saat penugasan |
| sim_type | string(10), nullable | A / B1 / B2 / C; opsional di master |
| sim_expires_at | date, nullable | opsional di master |
| address | text, nullable | |
| status | string | `active` / `inactive`, default `active` |
| timestamps | | |

### schedules
| Kolom | Tipe | Aturan |
| :--- | :--- | :--- |
| id | bigint | PK |
| vehicle_id | FK vehicles | restrict on delete |
| booking_id | FK bookings, nullable | null on delete; diisi untuk schedule booking |
| booking_vehicle_id | FK booking_vehicles, nullable | null on delete |
| schedule_date | date | |
| status | string | `ready` / `in_use` / `maintenance` / `off` / `booked`, default `ready` |
| departure_time | time, nullable | jam/trip |
| destination | string(150), nullable | tujuan pemakaian |
| driver_id | FK crews, nullable | crew aktif; SIM tidak wajib |
| kondektur_id | FK crews, nullable | crew aktif |
| notes | text, nullable | alasan/keluhan |
| timestamps | | |

Constraint & index:
- **Unik `(vehicle_id, schedule_date)`** — satu record per kendaraan per hari.
- Index `(schedule_date, status)` untuk tampilan harian; index `booking_id`.
- `driver_id != kondektur_id`.
- Schedule `booked` dibuat oleh booking dan tidak bisa diedit/dihapus lewat endpoint schedule.

### bookings
| Kolom | Tipe | Aturan |
| :--- | :--- | :--- |
| id | bigint | PK |
| booking_code | string(30), nullable, unik | `BK-{Ymd start_date}-{id 4 digit}` |
| customer_name | string(100) | wajib |
| customer_phone | string(30) | wajib |
| customer_email | string(100), nullable | |
| customer_address | text, nullable | |
| marketing_id | FK crews | wajib; crew aktif mana pun |
| start_date | date | wajib |
| end_date | date | wajib; >= start_date |
| departure_time | time, nullable | |
| destination | string(150), nullable | |
| pickup_point | string(150), nullable | titik penjemputan (free text) |
| passenger_count | unsignedInteger, nullable | jumlah penumpang; >= 1 |
| total_price | unsignedBigInteger | rupiah bulat; dihitung dari jumlah `booking_vehicles.price` |
| dp_amount | unsignedBigInteger | default 0; hasil jumlah `booking_vehicles.dp_amount` |
| settlement_amount | unsignedBigInteger | default 0; hasil jumlah `booking_vehicles.settlement_amount` (pelunasan, bukan DP) |
| status | string | `confirmed` / `cancelled` |
| notes | text, nullable | |
| created_by | FK users, nullable | null on delete |
| timestamps | | |

Accessor: `remaining_amount` (`max(total_price - dp_amount - settlement_amount, 0)`), `paid_amount` (`dp_amount + settlement_amount`), `payment_status` (`unpaid` / `dp_paid` / `paid`).

### booking_vehicles
| Kolom | Tipe | Aturan |
| :--- | :--- | :--- |
| id | bigint | PK |
| booking_id | FK bookings | cascade on delete |
| vehicle_id | FK vehicles | restrict on delete |
| driver_id | FK crews, nullable | crew aktif; SIM tidak wajib |
| kondektur_id | FK crews, nullable | crew aktif |
| price | unsignedBigInteger | default 0; harga per armada (rupiah) |
| dp_amount | unsignedBigInteger | default 0; DP per armada (rupiah); <= price |
| settlement_amount | unsignedBigInteger | default 0; pelunasan per armada (rupiah); hanya diisi lewat settle |
| timestamps | | |

Constraint: unik `(booking_id, vehicle_id)`.

### facilities
| Kolom | Tipe | Aturan |
| :--- | :--- | :--- |
| id | bigint | PK |
| name | string(50) | unik - mis. Bantal, Selimut, Leg-Rest, Dispenser |
| description | string(255), nullable | keterangan |
| is_active | boolean | default `true`, index |
| timestamps | | |

### booking_facilities
| Kolom | Tipe | Aturan |
| :--- | :--- | :--- |
| id | bigint | PK |
| booking_id | FK bookings | cascade on delete |
| facility_id | FK facilities | restrict on delete |
| timestamps | | |

Constraint: unik `(booking_id, facility_id)`. Fasilitas dipilih per booking (bukan per bus).

### attachments (polymorphic)
| Kolom | Tipe | Aturan |
| :--- | :--- | :--- |
| id | bigint | PK |
| attachable_type | string | morph map: `vehicle` / `crew` |
| attachable_id | bigint | |
| category | string | `thumbnail` / `document` / `photo` |
| label | string(50), nullable | mis. STNK, KIR, SIM A |
| path | string | path di disk `public` |
| original_name | string(255) | nama file asli |
| mime_type | string(100) | |
| size | bigInteger | bytes |
| expires_at | date, nullable | masa berlaku dokumen |
| timestamps | | |

- Index `(attachable_type, attachable_id)`.
- Maksimal 1 `thumbnail` per kendaraan sebagai cover (upload baru mengganti yang lama).
- `photo` bebas jumlah per kendaraan; upload baru tidak menghapus foto lama.
- Crew hanya punya `document` (foto SIM), tanpa thumbnail profil maupun foto.
- `thumbnail` dan `photo` disimpan di disk `public`; `document` di disk `private` dan diakses lewat signed URL (30 menit).

### public_schedule_settings
| Kolom | Tipe | Aturan |
| :--- | :--- | :--- |
| id | bigint | PK |
| show_crew | boolean | default `false` — tampilkan nama driver/kondektur di jadwal publik |
| timestamps | | |

Satu baris global (`PublicScheduleSetting::current()`), dibuat otomatis saat pertama diakses.

### company_settings
| Kolom | Tipe | Aturan |
| :--- | :--- | :--- |
| id | bigint | PK |
| name | string(150), nullable | nama perusahaan |
| tagline | string(100), nullable | tagline perusahaan |
| phone | string(30), nullable | nomor telepon perusahaan |
| admin_name | string(100), nullable | nama admin penanda tangan kwitansi/SPJ |
| logo_path | string, nullable | path logo di disk `public` |
| admin_signature_path | string, nullable | path tanda tangan admin (PNG) di disk `public` |
| bank_name | string(100), nullable | nama bank |
| bank_account_number | string(50), nullable | nomor rekening |
| bank_account_name | string(150), nullable | nama pemilik rekening |
| office_address | text, nullable | alamat kantor |
| timestamps | | |

Satu baris global (`CompanySetting::current()`), dibuat otomatis saat pertama diakses. `logo_path` dan `admin_signature_path` selalu hidden dan diganti `logo_url`/`admin_signature_url` di response. `bank_name`, `bank_account_number`, `bank_account_name`, dan `office_address` adalah info kontak bisnis (bukan rahasia), ikut dikirim di endpoint publik. `admin_name`/`admin_signature_url` hanya dikirim di endpoint admin, tidak pernah di `GET /public/company`.

## 5. API Endpoints

### Auth
| Method | Path | Permission |
| :--- | :--- | :--- |
| POST | `/auth/login` | publik |
| GET | `/auth/me` | auth |
| POST | `/auth/logout` | auth |

### Tipe Kendaraan
| Method | Path | Permission |
| :--- | :--- | :--- |
| GET | `/vehicle-types` | `vehicle-types.view` |
| POST | `/vehicle-types` | `vehicle-types.create` |
| GET | `/vehicle-types/{id}` | `vehicle-types.view` |
| PUT | `/vehicle-types/{id}` | `vehicle-types.update` |
| DELETE | `/vehicle-types/{id}` | `vehicle-types.delete` |

### Kendaraan
| Method | Path | Permission |
| :--- | :--- | :--- |
| GET | `/vehicles?search=&status=&vehicle_type_id=&per_page=` | `vehicles.view` |
| POST | `/vehicles` | `vehicles.create` |
| GET | `/vehicles/{id}` | `vehicles.view` |
| PUT | `/vehicles/{id}` | `vehicles.update` |
| DELETE | `/vehicles/{id}` | `vehicles.delete` |

### Crew
| Method | Path | Permission |
| :--- | :--- | :--- |
| GET | `/crews?q=&status=&per_page=` | `crews.view` |
| POST | `/crews` | `crews.create` |
| GET | `/crews/{id}` | `crews.view` |
| PUT | `/crews/{id}` | `crews.update` |
| DELETE | `/crews/{id}` | `crews.delete` |

Detail kendaraan & crew menyertakan `attachments`, dan kendaraan menyertakan `thumbnail_url` (cover) serta `photos` (beberapa foto).

### Lampiran (File)
| Method | Path | Permission | Fungsi |
| :--- | :--- | :--- | :--- |
| POST | `/vehicles/{id}/attachments` | `vehicles.update` | Upload thumbnail, foto, atau dokumen kendaraan |
| POST | `/crews/{id}/attachments` | `crews.update` | Upload dokumen crew (foto SIM) |

Payload multipart:

```
category: thumbnail | photo | document
label: STNK / KIR / SIM A / ...
expires_at: 2027-01-31 (opsional)
file: <file>
```

Validasi file:
- `thumbnail`: jpg/jpeg/png/webp, maks. 5 MB.
- `photo`: jpg/jpeg/png/webp, maks. 5 MB, jumlah bebas.
- `document`: jpg/jpeg/png/webp/pdf, maks. 10 MB.

Perilaku:
- File disimpan dengan nama acak: thumbnail & foto di `storage/app/public/vehicles/{id}`, dokumen di `storage/app/private/vehicles/{id}` atau `crews/{id}`.
- Upload `thumbnail` baru otomatis menghapus thumbnail lama (file + row).
- Upload `photo` baru tidak menghapus thumbnail maupun foto sebelumnya.
- Hapus kendaraan/crew ikut menghapus seluruh file & row attachment-nya.
- Response attachment berisi `id`, `category`, `label`, `url`, `original_name`, `mime_type`, `size`, `expires_at`.
- Crew hanya menerima thumbnail dan foto kendaraan (bukan dokumen); daftar dokumen disembunyikan kecuali user punya `media.view`.

### Gallery Media
| Method | Path | Permission | Fungsi |
| :--- | :--- | :--- | :--- |
| GET | `/media?q=&category=&attachable_type=&per_page=` | `media.view` | List + cari semua thumbnail/foto/dokumen |
| PUT | `/media/{id}` | `media.update` | Edit `label` / `expires_at` |
| POST | `/media/{id}/replace` | `media.update` | Ganti isi file (metadata & owner tetap) |
| DELETE | `/media/{id}` | `media.delete` | Hapus file + row |
| GET | `/attachments/{id}/file` | signed URL | Akses file dokumen (tanpa bearer token) |

Perilaku gallery:
- Setiap item menyertakan `owner` (`vehicle`/`crew` + id + nama), `category`, `label`, `url`, `original_name`, `mime_type`, `size`, `expires_at`.
- `q` mencari di `label` dan `original_name`.
- `url` thumbnail & foto = URL publik; `url` dokumen = signed URL berlaku 30 menit.
- `replace` memakai aturan tipe & ukuran yang sama dengan upload; file lama dihapus.
- Gallery hanya menampilkan lampiran yang terdaftar di DB (bukan scan file liar di disk).

### Jadwal
| Method | Path | Permission | Fungsi |
| :--- | :--- | :--- | :--- |
| GET | `/schedules?vehicle_id=&from=&to=&status=` | `schedules.view` | Kalender per kendaraan (list record) |
| GET | `/schedules/daily?date=YYYY-MM-DD` | `schedules.view` | Fokus 1 hari: semua kendaraan + status ready |
| POST | `/schedules` | `schedules.create` | Input 1 tanggal atau rentang |
| GET | `/schedules/{id}` | `schedules.view` | Detail |
| GET | `/schedules/{id}/spj` | `bookings.view` | JSON SPJ per bus/tanggal; 422 jika jadwal manual tanpa booking |
| GET | `/schedules/{id}/spj/pdf` | `bookings.view` | Download PDF SPJ per bus/tanggal; 422 jika jadwal manual tanpa booking |
| PUT | `/schedules/{id}` | `schedules.update` | Edit 1 record |
| DELETE | `/schedules/{id}` | `schedules.delete` | Hapus 1 record |

**POST `/schedules`** menerima salah satu:
- `schedule_date` (satu hari), atau
- `start_date` + `end_date` (rentang; backend membuat satu row per tanggal).

Contoh:

```json
{
  "vehicle_id": 1,
  "start_date": "2026-12-01",
  "end_date": "2026-12-03",
  "status": "in_use",
  "departure_time": "08:00",
  "destination": "Bandung",
  "driver_id": 2,
  "kondektur_id": 3,
  "notes": "Trip reguler"
}
```

Perilaku:
- Rentang disimpan per tanggal (`updateOrCreate`), jadi input ulang bersifat idempotent (tanggal yang sudah ada di-update).
- Semua tanggal diproses dalam satu transaksi; kalau satu tanggal bentrok, seluruh request di-rollback.
- Bentrok yang dicek: driver/kondektur sudah bertugas di kendaraan lain pada tanggal yang sama.

**GET `/schedules/daily`** mengembalikan semua kendaraan (termasuk yang belum punya record), dengan:

```json
{
  "vehicle": { "id": 1, "code": "B-01", "plate_number": "...", "vehicle_type": {...} },
  "schedule": null,
  "status": "ready",
  "is_recorded": false
}
```

Kendaraan tanpa record dianggap `ready` tapi `is_recorded=false`, supaya frontend bisa membedakan "sudah dicek ready" vs "belum diisi".

### Booking
| Method | Path | Permission | Fungsi |
| :--- | :--- | :--- | :--- |
| GET | `/bookings?status=&from=&to=&q=&vehicle_id=&marketing_id=&sort=&direction=&per_page=` | `bookings.view` | List booking + relasi; `sort=start_date\|created_at`, `direction=asc\|desc` |
| POST | `/bookings` | `bookings.create` | Buat booking multi-bus (harga + DP per bus) + schedule + `booking_code` |
| GET | `/bookings/{id}` | `bookings.view` | Detail booking, bus (termasuk harga/DP/pelunasan), crew, schedule |
| GET | `/bookings/{id}/kwitansi` | `bookings.view` | JSON kwitansi (perusahaan, customer, bus + harga/DP/pelunasan, total/DP/pelunasan/sisa) |
| GET | `/bookings/{id}/kwitansi/pdf` | `bookings.view` | Download PDF kwitansi dari data yang sama |
| POST | `/bookings/{id}/settle` | `bookings.update` | Catat pelunasan: settlement tiap bus = max(harga - DP, 0), settlement booking = jumlah; DP tidak berubah (transaksi) |
| POST | `/bookings/bulk-settle` | `bookings.update` | Lunasi beberapa booking sekaligus; atomik, maks. 100 ID |
| PUT | `/bookings/{id}` | `bookings.update` | Edit booking termasuk tanggal/bus/harga/DP/crew per bus (atomik) |
| DELETE | `/bookings/{id}` | `bookings.delete` | Cancel seluruh booking |

### Analitik
| Method | Path | Permission | Fungsi |
| :--- | :--- | :--- | :--- |
| GET | `/analytics/overview?from=&to=&granularity=&date_basis=&marketing_id=&vehicle_type_id=&status=` | `analytics.view` | KPI, trend, dan breakdown booking untuk dashboard |

- `from`/`to` inklusif, default awal/akhir bulan berjalan Asia/Jakarta; `to` wajib >= `from` (422).
- `granularity`: `day` (`Y-m-d`), `week` (`o-\WW`, mis. `2026-W49`), `month` (`Y-m`); default `day`.
- `date_basis`: `start_date` (default) atau `created_at`. Utilisasi selalu memakai `schedules.schedule_date` dalam rentang.
- `status` filter `confirmed|cancelled`; `marketing_id` dan `vehicle_type_id` memfilter booking terkait.
- Revenue = `paid_amount` (`dp_amount + settlement_amount`) booking confirmed; gross = `total_price`; outstanding = `remaining_amount`. Booking cancelled hanya menambah hitungan cancelled.
- `vehicle_types.revenue` dialokasikan proporsional terhadap harga bus dalam booking (dibulatkan); revenue per kendaraan tidak dihitung.
- Utilisasi = pasangan unik kendaraan/tanggal berstatus `booked` / (jumlah kendaraan `active` x jumlah hari kalender) x 100, dibulatkan 2 desimal. Kendaraan nonaktif tidak masuk pembilang/penyebut.
- Respons: `period`, `kpi`, `trend`, `marketing`, `vehicle_types`, `vehicles`, `payments`, `destinations`, `facilities`. Tanpa data: nol/array kosong (bucket trend tetap nol), bukan error.

### Laporan
| Method | Path | Permission | Fungsi |
| :--- | :--- | :--- | :--- |
| GET | `/reports/vehicles?from=&to=&status=&include_bookings=&vehicle_id=&vehicle_type_id=` | `analytics.view` | Laporan per kendaraan: booking, hari booked, utilisasi, nilai, hari driver/kondektur, detail booking per bus |
| GET | `/reports/marketing?from=&to=&status=&include_bookings=&marketing_id=` | `analytics.view` | Laporan per marketing: booking, revenue, penumpang, customer unik, detail booking |

- Permission memakai `analytics.view` (admin/superadmin; crew 403). Tidak ada permission baru.
- Query umum: `from`/`to` inklusif, default awal/akhir bulan berjalan Asia/Jakarta, `to >= from` (422); `status` (`confirmed|cancelled`) memfilter booking pada baris/detail dan total; `include_bookings` boolean default `true`, `false` menghilangkan `bookings_detail`. Basis tanggal tetap `start_date` booking (`period.date_basis = "start_date"`).
- Laporan kendaraan memakai semua kendaraan `active` urut `code` (kecuali `vehicle_id`), termasuk kendaraan tanpa booking (nol). Filter `vehicle_id`/`vehicle_type_id` membatasi booking terkait.
- Baris kendaraan: `vehicle { id, code, name, plate_number, vehicle_type{id,name}, seat_capacity }`, `bookings`/`cancelled` (booking distinct), `booked_days` (tanggal schedule `booked` unik dalam periode), `utilization_pct` (`booked_days / jumlah hari kalender x 100`, 2 desimal, semua hari), `gross_booking_value` (jumlah `booking_vehicles.price` confirmed), `dp_amount`, `settlement_amount`, `paid_amount` (DP+settlement), `outstanding` (`max(gross-paid,0)`), `driver_days`/`kondektur_days` (tanggal schedule unik booking confirmed dengan crew terisi), `bookings_detail` (opsional).
- Detail booking kendaraan: `id, booking_code, customer_name, customer_phone, marketing{id,name}, start_date, end_date, destination, pickup_point, status, price, dp_amount, settlement_amount, paid_amount, remaining_amount, schedule_dates[]`. Booking cancelled boleh muncul sesuai filter `status`, tapi tidak menambah revenue/gross/paid/outstanding/booked_days.
- Total kendaraan: `vehicles` (jumlah kendaraan dalam scope), `bookings`/`cancelled` distinct di level booking (bukan jumlah baris, agar multi-bus tidak dobel), dan nominal uang dari nilai per bus.
- Laporan marketing hanya memuat marketing dengan minimal satu booking di periode, urut nama. Baris: `marketing{id,name}`, `bookings`, `cancelled`, `gross_booking_value` (`bookings.total_price` confirmed), `dp_amount`, `settlement_amount`, `paid_amount`, `outstanding`, `average_booking_value` (gross / booking confirmed, 0 jika kosong), `passengers` (jumlah `passenger_count` confirmed), `unique_customers` (telepon unik confirmed; trim, abaikan null/`''`/`-`), `bookings_detail`.
- Detail booking marketing: `id, booking_code, customer_name, customer_phone, start_date, end_date, destination, pickup_point, status, total_price, dp_amount, settlement_amount, paid_amount, remaining_amount, passenger_count, vehicles[{id,code,name,plate_number,price,dp_amount,settlement_amount}], facilities[{id,name}]`.
- Respons: `{ success, data: { period{from,to,date_basis}, totals, rows } }`; integer rupiah, persentase 2 desimal. Tanpa data: `rows []` (marketing) atau baris kendaraan nol, total nol, tetap `success: true`.
- Tidak ada jumlah penumpang per kendaraan. Tidak ada PDF/migrasi; query builder/Eloquent + grouping PHP, portable SQLite/PostgreSQL, eager load.

### Fasilitas
| Method | Path | Permission | Fungsi |
| :--- | :--- | :--- | :--- |
| GET | `/facilities?active=` | `facilities.view` | Semua fasilitas urut nama; `active=1` filter aktif |
| POST | `/facilities` | `facilities.create` | Buat fasilitas |
| GET | `/facilities/{id}` | `facilities.view` | Detail fasilitas |
| PUT | `/facilities/{id}` | `facilities.update` | Edit parsial fasilitas |
| DELETE | `/facilities/{id}` | `facilities.delete` | Hapus; 422 jika dipakai booking |

**POST `/bookings`**:
```json
{
  "customer_name": "Rina",
  "customer_phone": "081211112222",
  "customer_email": "rina@example.com",
  "customer_address": "Jl. Contoh No. 1",
  "marketing_id": 2,
  "start_date": "2026-12-10",
  "end_date": "2026-12-12",
  "departure_time": "08:00",
  "destination": "Bandung",
  "pickup_point": "Terminal Kampung Rambutan",
  "passenger_count": 35,
  "notes": "Trip keluarga",
  "vehicles": [
    { "vehicle_id": 1, "price": 5000000, "dp_amount": 1000000, "driver_id": 2, "kondektur_id": 3 },
    { "vehicle_id": 2, "price": 3000000, "dp_amount": 500000, "driver_id": null, "kondektur_id": null }
  ],
  "facility_ids": [1, 2]
}
```

Perilaku:
- Customer disimpan inline; marketing wajib, boleh crew aktif mana pun.
- `passenger_count` opsional (integer >= 1), ikut di response booking dan tidak memengaruhi lock/rebuild schedule.
- `facility_ids` opsional (array id fasilitas aktif, unik); disinkronkan ke `booking_facilities` dalam transaksi yang sama. Fasilitas per booking, bukan per bus. Response booking memuat `facilities: [{ id, name }]`; `PUT` tanpa `facility_ids` mempertahankan fasilitas lama.
- Harga dan DP diisi per bus (`vehicles[].price`, `vehicles[].dp_amount`); harga wajib, DP opsional default 0. `total_price` dan `dp_amount` booking dihitung server sebagai jumlah nilai per bus dan tidak diterima sebagai input. `settlement_amount` tidak bisa ditulis klien (hanya lewat settle).
- DP per bus tidak boleh melebihi harga bus tersebut (error `vehicles.{index}.dp_amount`). DP total boleh 0 atau parsial. `payment_status` memakai `paid_amount` (`dp_amount + settlement_amount`); `remaining_amount` = `max(total_price - paid_amount, 0)`.
- Driver/kondektur per bus opsional; keduanya cukup crew aktif. SIM hanya inventaris opsional.
- Satu schedule dibuat per bus per tanggal dengan status `booked` dan `booking_id`.
- Cek bentrok bus/crew dalam transaksi; jika gagal, seluruh booking rollback.
- Schedule `booked` tidak bisa diubah/dihapus lewat `/schedules`.
- `PUT /bookings/{id}` bisa mengubah header (customer/marketing/jam/tujuan/catatan) dan juga tanggal, bus, harga/DP per bus, serta driver/kondektur per bus. Jika `vehicles` dikirim, `total_price`/`dp_amount` dihitung ulang dari per bus dan item lama tanpa `dp_amount` mempertahankan DP-nya (item baru default 0); `settlement_amount` per bus dipertahankan sebagai riwayat (bus baru default 0) dan `settlement_amount` booking = jumlah nilai per bus. Jika tanggal atau bus/crew berubah, semua schedule booking dihapus lalu dibuat ulang dalam satu transaksi; booking ID tetap. Schedule `ready` yang belum terpakai boleh dipakai ulang; konflik bus/crew 422 dan me-rollback ke data lama.
- `DELETE /bookings/{id}` cancel seluruh booking, menghapus semua schedule-nya, dan menyimpan history booking `cancelled`.
- `POST /bookings/{id}/settle` mencatat pelunasan tanpa menimpa DP: setiap `booking_vehicles.settlement_amount` = `max(price - dp_amount, 0)` dan `bookings.settlement_amount` = jumlah nilai per bus dalam satu transaksi, tanpa mengubah schedule atau status `confirmed`. Booking `cancelled` dan booking tanpa harga (`total_price <= 0`) dibalas 422; booking yang sudah `paid` tetap 200 idempoten dengan pesan `Booking sudah lunas.` Response memuat DP + pelunasan + `paid_amount` per booking dan per bus.
- `POST /bookings/bulk-settle` body `{booking_ids:[...]}` (maks. 100) memproses banyak booking atomik dengan aturan settle yang sama; booking `paid` dilewati, booking cancelled/tanpa harga membatalkan seluruh proses. Response `meta.settled` dan `meta.already_paid`.
- Customer/harga/DP/pelunasan/marketing tidak diekspos di endpoint publik.

### Jadwal Publik & Pengaturan
| Method | Path | Permission | Fungsi |
| :--- | :--- | :--- | :--- |
| GET | `/public/schedules?date=&from=&to=&per_page=` | publik (throttle 60/menit) | Jadwal untuk landing page |
| GET | `/settings/public-schedule` | `schedules.update` | Baca toggle `show_crew` |
| PUT | `/settings/public-schedule` | `schedules.update` | Ubah toggle `show_crew` |

- Filter: `date` (tanggal tunggal) **atau** `from` + `to` (inklusif); tanpa filter = hari ini (Asia/Jakarta). `date` dan rentang tidak boleh digabung.
- Hanya membaca record `schedules` (tidak membuat kendaraan kosong), eager load `vehicle.vehicleType`, `vehicle.thumbnail`, `driver`, `kondektur`.
- Urut `schedule_date`, `departure_time`, `id`; pagination default 50 (maks. 100).
- `show_crew=false` (default): key `driver`/`kondektur` dihilangkan. `true`: hanya `{ id, name }` (null jika kosong). Field sensitif crew & `notes` tidak pernah dikirim.
- Response memuat `meta.show_crew` + echo filter `date`/`from`/`to`.

### Kendaraan Publik
| Method | Path | Permission | Fungsi |
| :--- | :--- | :--- | :--- |
| GET | `/public/vehicles` | publik (throttle 60/menit) | Daftar kendaraan aktif untuk landing page |

- Hanya `status = active`, eager load `vehicleType`, `thumbnail`, dan `photos`, urut `code` ascending, tanpa pagination.
- Field: `id`, `code`, `name`, `plate_number`, `seat_capacity`, `year`, `vehicle_type { id, name }`, `thumbnail_url` (cover), `photos: [{ id, url }]`. `year` dan `thumbnail_url` bisa null; `photos` bisa array kosong.
- `notes`, status internal, dan dokumen tidak pernah dikirim. Response memuat `meta.total`.

### Profil Perusahaan
| Method | Path | Permission | Fungsi |
| :--- | :--- | :--- | :--- |
| GET | `/settings/company` | `settings.update` | Baca nama, tagline, admin, logo, tanda tangan admin, bank, alamat kantor |
| PUT | `/settings/company` | `settings.update` | Ubah `name`/`tagline`/`phone`/`admin_name`/`bank_name`/`bank_account_number`/`bank_account_name`/`office_address` (semua opsional) |
| POST | `/settings/company/logo` | `settings.update` | Upload logo (multipart `logo`) |
| DELETE | `/settings/company/logo` | `settings.update` | Hapus logo |
| POST | `/settings/company/admin-signature` | `settings.update` | Upload tanda tangan admin (multipart `signature`, PNG, maks. 2 MB) |
| DELETE | `/settings/company/admin-signature` | `settings.update` | Hapus tanda tangan admin |
| GET | `/public/company` | publik (throttle 60/menit) | Nama, tagline, logo, bank, alamat kantor untuk landing page (tanpa data admin) |

- Response admin memuat `name`, `tagline`, `phone`, `admin_name`, `logo_url`, `admin_signature_url`, `bank_name`, `bank_account_number`, `bank_account_name`, `office_address`. Response publik hanya memuat field non-admin. `logo_path` dan `admin_signature_path` tidak pernah dikirim.
- `PUT` menerima field mana pun (semua `sometimes`): `name` (jika ada wajib, maks. 150), `tagline` (maks. 100), `phone` (maks. 30), `admin_name` (maks. 100), `bank_name` (maks. 100), `bank_account_number` (maks. 50), `bank_account_name` (maks. 150), `office_address` (text). Nullable.
- Logo: jpg/jpeg/png/webp, maks. 5 MB, disimpan di `storage/app/public/company`. Upload baru menghapus file lama.
- Hapus logo menghapus file fisik dan mengosongkan `logo_path`.
- Tanda tangan admin: hanya PNG transparan, maks. 2 MB, disimpan di `storage/app/public/company/signatures`. Upload baru menghapus file lama; hapus menghapus file fisik dan mengosongkan `admin_signature_path`.

### User & Role
| Method | Path | Permission |
| :--- | :--- | :--- |
| GET | `/users` | `users.view` |
| POST | `/users` | `users.create` |
| GET | `/users/{id}` | `users.view` |
| PUT | `/users/{id}` | `users.update` |
| DELETE | `/users/{id}` | `users.delete` |
| GET | `/roles` | `roles.view` |
| POST | `/roles` | `roles.create` |
| GET | `/roles/{id}` | `roles.view` |
| PUT | `/roles/{id}` | `roles.update` |
| DELETE | `/roles/{id}` | `roles.delete` |
| GET | `/permissions` | `roles.view` |

- User dibuat admin; payload `roles: ["admin"]` (nama role).
- Role dibuat dengan `name` + `permissions: ["vehicles.view", ...]`.

## 6. Aturan Bisnis

1. Tipe kendaraan tidak bisa dihapus jika masih dipakai kendaraan (422).
2. Kendaraan/crew tidak bisa dihapus jika sudah dipakai di jadwal (422) — menjaga histori.
3. Role tidak bisa dihapus jika masih dipakai user (422).
4. User tidak bisa menghapus akunnya sendiri.
5. Crew generik tanpa tipe; role ditentukan saat booking/jadwal. SIM hanya inventaris opsional, tidak menjadi syarat penugasan.
6. Satu crew tidak boleh ditugaskan ke dua kendaraan pada tanggal yang sama.
7. Driver dan kondektur dalam satu record jadwal tidak boleh orang yang sama.
8. Perubahan `vehicle_id`/`schedule_date` lewat PUT tetap dicek unik.
9. `status` jadwal tidak otomatis berubah saat crew diisi — admin yang menentukan.
10. Password tidak pernah dikembalikan di response.
11. Tipe & ukuran file divalidasi di server; file disimpan dengan nama acak, bukan nama asli.
12. Hapus attachment menghapus file fisik; hapus kendaraan/crew menghapus semua lampirannya.
13. Role crew (read-only) tidak bisa upload/hapus lampiran dan tidak bisa membuka gallery/dokumen.
14. Dokumen sensitif hanya bisa diakses lewat signed URL sementara; thumbnail boleh publik.
15. Gallery hanya menampilkan lampiran yang terdaftar di DB (bukan scan file liar).
16. Hanya superadmin yang boleh memberi role `superadmin` atau mengubah/menghapus akun superadmin. Role `superadmin` sendiri tidak bisa diubah/dihapus, dan minimal satu akun superadmin harus tetap ada.
17. Admin hanya boleh melihat daftar role (`roles.view`), tidak boleh CRUD role/permission.
18. Booking wajib punya customer (nama + telepon), marketing aktif, tanggal, minimal satu bus, dan harga per bus (`vehicles.*.price`, integer >= 0). `total_price`, `dp_amount`, dan `settlement_amount` booking dihitung server dari jumlah nilai per bus; input keduanya/tiga diabaikan.
19. DP per bus opsional (default 0) dan tidak boleh melebihi harga bus tersebut (`vehicles.{index}.dp_amount`). `payment_status` dihitung dari `paid_amount` (`dp_amount + settlement_amount`) terhadap total harga: `unpaid` jika 0, `paid` jika >= total, selain itu `dp_paid`.
20. Booking membuat schedule `booked` dan langsung mengunci schedule tersebut; edit/hapus schedule booking ditolak 422.
21. Cancel booking membatalkan seluruh bus dan menghapus semua schedule terkait; booking tetap tersimpan sebagai history `cancelled`.
22. Perubahan tanggal/bus/crew booking dilakukan lewat PUT dan membangun ulang schedule secara atomik; booking ID stabil, schedule ID boleh berubah, dan konflik me-rollback tanpa cancel/rebook.
23. Fasilitas master bisa dihapus hanya jika belum dipakai booking (422). Fasilitas nonaktif tidak bisa dipilih saat create/update booking.
24. Setiap booking punya `booking_code` unik `BK-{Ymd start_date}-{id 4 digit}` yang dibuat setelah insert dalam transaksi yang sama. Baris lama boleh null.
25. `PUT /bookings/{id}`: jika `vehicles` dikirim, tiap bus wajib `price` dan menerima `dp_amount` opsional; total/DP booking dihitung ulang. Item lama tanpa `dp_amount` mempertahankan DP-nya, item baru default 0; `settlement_amount` per bus dipertahankan (bus baru default 0) dan `settlement_amount` booking = jumlah nilai per bus. Jika `vehicles` tidak dikirim, harga/DP/total tidak berubah; `dp_amount`/`settlement_amount` di level booking diabaikan. Perubahan tanggal/bus/crew tetap rebuild schedule secara atomik.
26. Kwitansi dan SPJ adalah endpoint JSON read-only (permission `bookings.view`), tidak mengubah lock schedule. Kwitansi per booking (memuat DP + pelunasan per bus dan total); SPJ per schedule (bus/tanggal). Crew tidak boleh mengakses karena tidak punya `bookings.view`.
27. `GET /bookings` mendukung `sort=start_date|created_at` (default `start_date`) dan `direction=asc|desc` (default `desc`), divalidasi; filter lain tetap berlaku.
28. `POST /bookings/{id}/settle` (permission `bookings.update`) mencatat pelunasan dalam satu transaksi: setiap `booking_vehicles.settlement_amount` = `max(price - dp_amount, 0)` dan `bookings.settlement_amount` = jumlah nilai per bus; `dp_amount` tidak pernah diubah, schedule dan status booking tidak berubah. Booking `cancelled` atau `total_price <= 0` dibalas 422; booking `paid` idempoten 200.
29. `POST /bookings/bulk-settle` memakai aturan settle yang sama untuk maksimal 100 booking; proses atomik dan rollback seluruhnya jika ada booking cancelled/tanpa harga. Booking yang sudah paid dilewati.
30. `GET /analytics/overview` hanya untuk `analytics.view` (superadmin/admin; crew 403). Revenue/gross/outstanding hanya dari booking confirmed dengan `paid_amount = dp_amount + settlement_amount`; cancelled hanya dihitung. Tidak ada riwayat tanggal bayar, jadi revenue adalah posisi terbayar saat ini pada periode `date_basis`. Utilisasi memakai hari kalender penuh dan kendaraan active; revenue tipe kendaraan dialokasikan proporsional terhadap harga bus.

## 7. Struktur Folder

```
app/Models/               User, VehicleType, Vehicle, Crew, Schedule, Attachment, PublicScheduleSetting, CompanySetting, Booking, BookingVehicle, Facility
app/Http/Controllers/Api/V1/
                          AuthController, VehicleTypeController, VehicleController,
                          CrewController, ScheduleController, PublicScheduleController, UserController, RoleController,
                          AttachmentController, MediaController, CompanySettingController, BookingController, AnalyticsController
database/migrations/      vehicle_types, vehicles, crews, schedules, attachments, public_schedule_settings, company_settings,
                          bookings, booking_vehicles, permission tables
database/seeders/         RolePermissionSeeder, SuperadminSeeder
routes/api.php
tests/Feature/            Auth, VehicleType, Vehicle, Crew, Schedule, PublicSchedule, PublicVehicle, Attachment, Media, UserRole, CompanySetting, Booking, Print, Facility, Docs, Analytics, Report
```

## 8. Rencana Test

- Auth: login/logout/me; token invalid.
- Permission: crew hanya boleh GET kendaraan & jadwal (POST/PUT/DELETE 403); admin tidak bisa kelola role.
- Tipe kendaraan: CRUD, nama unik, delete ditolak jika dipakai kendaraan.
- Kendaraan: CRUD, validasi unik code/plate, filter search/status/tipe, delete ditolak jika ada jadwal.
- Crew: CRUD, SIM opsional, filter status/q, `has_sim` di response, delete ditolak jika dipakai jadwal.
- Jadwal:
  - Input satu tanggal.
  - Input rentang → jumlah row sesuai, input ulang meng-update bukan duplikat.
  - Driver/kondektur bentrok → 422 dan tidak ada row yang tersimpan (rollback).
  - Driver/kondektur tanpa SIM diterima (SIM inventaris opsional).
  - Unique kendaraan+tanggal.
  - Daily view: kendaraan tanpa record muncul `ready` + `is_recorded=false`; record `maintenance` menimpa.
- Lampiran: upload thumbnail, foto (multi, tidak menghapus lama), & dokumen (fake Storage), thumbnail baru menggantikan lama, file non-image ditolak untuk thumbnail/foto, PDF diterima untuk dokumen, hapus attachment menghapus file, crew read-only 403 & crew tidak bisa upload foto.
- Gallery: list + search `q` & filter category, foto (thumbnail & photo) tampil dengan URL publik, replace file (file lama hilang; photo menolak PDF), edit label/expires_at, hapus, signed URL dokumen bisa diakses tanpa token dan expired setelah 30 menit.
- User & role: CRUD, assign role, role dipakai tidak bisa dihapus, tidak bisa hapus diri sendiri.
- Booking: create single/multi bus dengan harga + DP per armada, total/DP dihitung server, customer/marketing wajib, driver/kondektur opsional, DP 0/parsial/penuh + validasi DP per armada <= harga armada, konflik bus/crew rollback, update header (DP booking diabaikan), update harga/DP via `vehicles`, DP lama dipertahankan bila item tidak mengirim `dp_amount`, settlement per bus dipertahankan saat edit, edit tanggal/bus/crew atomik + rollback konflik, crew per bus berlaku semua tanggal, booking ID stabil, `booking_code` format & unik, sort list, cancel seluruh booking, schedule lock, public schedule hanya thumbnail + crew toggle, crew 403, settle/pelunasan idempoten tanpa menimpa DP (422 cancelled/zero-price, schedule tetap), bulk settle atomik + hitungan settled/already_paid.
- Print: kwitansi JSON (shape, harga + DP + pelunasan per bus, total/DP/pelunasan/`paid_amount`/sisa, objek `admin`, `received_by_name` dari admin, permission admin 200/crew 403), SPJ JSON (shape, `spj_number`, objek `admin`, driver/kondektur, permission admin 200/crew 403, jadwal manual tanpa booking 422), kwitansi PDF (kolom Harga/DP/Pelunasan per bus, tanda tangan admin base64, A4 satu halaman) & SPJ PDF (`application/pdf`, body `%PDF`, nama file aman, permission crew 403, jadwal manual tanpa booking 422).
- Company setting: tagline default null, update, tampil di admin & publik, maks. 100 ditolak; phone default null, update, tampil di admin & publik, maks. 30 ditolak; `admin_name` default null, update, tampil di admin, maks. 100 ditolak; endpoint publik tidak memuat `admin_name`/`admin_signature_url`; upload tanda tangan PNG (URL non-null, file ada), ganti menghapus file lama, hapus mengosongkan path, non-PNG ditolak, crew 403/guest 401.
- Fasilitas: CRUD, nama unik, filter `active`, delete ditolak jika dipakai booking, crew 403; booking create/update dengan `facility_ids`, update tanpa `facility_ids` mempertahankan, fasilitas invalid/nonaktif ditolak, response memuat `facilities`.
- Analytics: KPI revenue/gross/outstanding dari booking confirmed + cancelled count/passenger/avg, trend day/week/month + `date_basis=created_at`, breakdown marketing/tipe kendaraan/alokasi revenue/kendaraan/payments/destinasi/fasilitas, utilisasi hari kalender dengan kendaraan aktif/nonaktif, filter marketing/tipe/status, default bulan berjalan Asia/Jakarta, validasi `to >= from`/granularity/date_basis, crew 403, guest 401.
- Laporan: laporan kendaraan multi-bus confirmed + cancelled (nilai per bus price/DP/settlement, paid/outstanding, booked days, utilisasi, driver/kondektur days, detail booking + schedule dates, total distinct), laporan marketing (booking/cancelled, gross/DP/settlement/paid/outstanding, average, penumpang, customer unik ternormalisasi, detail vehicle/fasilitas), `include_bookings=false` menghilangkan detail, filter `vehicle_id`/`vehicle_type_id`/`marketing_id`/`status`, periode kosong nol/baris kosong, validasi `to >= from` & ID tidak ada, crew 403, guest 401.

## 9. Milestone

| Tahap | Isi | Selesai jika |
| :--- | :--- | :--- |
| M1 | Scaffold Laravel 12 + Sanctum + Spatie (SQLite lokal, PostgreSQL production), auth, role/permission, user CRUD | Login & permission test hijau |
| M2 | CRUD tipe kendaraan + kendaraan + crew + upload lampiran + gallery media | CRUD, validasi, upload & gallery test hijau |
| M3 | Jadwal single/range + daily view + aturan konflik | Test jadwal hijau |
| M4 | Seeder, `storage:link`, README endpoint, Pint, full test run | `php artisan test` hijau |
| M5 | Booking multi-bus, customer/marketing, harga/DP, schedule lock + public photo | Test booking & lock hijau |

## 10. Asumsi (perlu dikoreksi kalau salah)

- **Satu kendaraan = satu jadwal per hari.** Kalau nanti butuh beberapa trip per hari, unique diganti `(vehicle_id, schedule_date, departure_time)` atau dibuat tabel `trips` terpisah.
- Kendaraan tanpa record di daily view dianggap `ready` (ditandai `is_recorded=false`).
- Master tipe kendaraan hanya `name` + `description`; belum ada tarif/default kapasitas per tipe.
- Hanya superadmin yang bisa kelola role/permission; admin mengelola operasional + user.
- Database: SQLite untuk lokal & test, PostgreSQL untuk production. Migrasi dibuat portable; tidak ada raw SQL spesifik database.
- File disimpan di disk `public`; `storage:link` wajib dijalankan saat deploy.
- Thumbnail kendaraan maksimal 1 (cover); foto (`photo`) bebas jumlahnya. Dokumen bebas jumlahnya. Crew hanya dokumen (foto SIM), tanpa foto profil.
- Crew master generik (tanpa tipe); role driver/kondektur/marketing hanya ditentukan saat penugasan di booking atau jadwal manual. SIM opsional sebagai inventaris.
- Gallery berbasis tabel `attachments` (bukan scan disk seperti LandingPage), jadi file di luar DB tidak muncul.
- Thumbnail & foto disajikan publik; dokumen lewat signed URL 30 menit. Belum ada virus scan/watermark.
- Booking memakai customer inline (belum ada master customer), satu marketing per booking, dan satu driver + satu kondektur opsional per bus.
- Booking mengunci schedule segera saat dibuat; edit tanggal/bus/crew memakai PUT atomik (rebuild schedule), cancel = seluruh booking. Belum ada partial cancel.
- Harga/DP/pelunasan integer rupiah; belum ada payment gateway/riwayat pembayaran (settle hanya mencatat nominal pelunasan, bukan transaksi pembayaran).

## 11. Status Implementasi

- Auth Sanctum, role/permission Spatie, CRUD user & role: selesai.
- Master tipe kendaraan, CRUD kendaraan, crew: selesai.
- Crew master generik tanpa tipe; role driver/kondektur/marketing hanya ditentukan saat booking/jadwal; `has_sim` di crew API: selesai.
- Jadwal single/range, daily view, aturan konflik & rollback: selesai.
- Lampiran (thumbnail cover kendaraan, foto kendaraan multi, dokumen STNK/KIR, SIM crew) + gallery media: selesai.
- Jadwal publik (`GET /public/schedules`) + toggle `show_crew` (`GET/PUT /settings/public-schedule`): selesai.
- Kendaraan publik (`GET /public/vehicles`): selesai.
- Profil perusahaan (`GET/PUT /settings/company`, `POST/DELETE /settings/company/logo`, `POST/DELETE /settings/company/admin-signature`, `GET /public/company`), termasuk nama admin, tanda tangan admin, bank & alamat kantor (data admin tidak diekspos ke publik): selesai.
- Booking (`GET/POST /bookings`, `GET/PUT/DELETE /bookings/{id}`), schedule lock, customer inline, marketing wajib, multi-bus, harga + DP per armada dengan total/DP dihitung, `passenger_count`, edit tanggal/bus/harga/DP/crew atomik, `booking_code`, sort list: selesai.
- Kwitansi JSON (`GET /bookings/{id}/kwitansi`) dan SPJ JSON (`GET /schedules/{id}/spj`) dengan permission `bookings.view`: selesai.
- Kwitansi PDF (`GET /bookings/{id}/kwitansi/pdf`) dan SPJ PDF (`GET /schedules/{id}/spj/pdf`) memakai data builder yang sama dengan JSON, template Blade A4, logo base64, blok tanda tangan admin (label "Admin", PNG transparan maks. 18mm, nama admin di bawah garis), dan `received_by_name` dari admin: selesai.
- Settle/pelunasan booking (`POST /bookings/{id}/settle`, permission `bookings.update`) mencatat `settlement_amount` tanpa menimpa `dp_amount`, idempoten, schedule/status tetap; `paid_amount`/`remaining_amount`/`payment_status` dihitung dari DP + pelunasan: selesai.
- Bulk settle (`POST /bookings/bulk-settle`, maks. 100, atomik): selesai.
- Analytics overview (`GET /analytics/overview`, permission `analytics.view`) KPI/trend/breakdown booking, revenue dari `paid_amount` confirmed, utilisasi kendaraan active: selesai.
- Laporan kendaraan & marketing (`GET /reports/vehicles`, `GET /reports/marketing`, permission `analytics.view`) JSON per kendaraan dan per marketing, termasuk detail booking opsional: selesai.
- Dependensi PDF: `barryvdh/laravel-dompdf:^3.1`; image Docker & CI memasang ekstensi `gd`.
- Tagline perusahaan (`company_settings.tagline`) di admin & publik: selesai.
- Master fasilitas (`GET/POST /facilities`, `GET/PUT/DELETE /facilities/{id}`) + `facility_ids` per booking (`booking_facilities`): selesai.
- Migrasi baru: `booking_vehicles.price`, `booking_vehicles.dp_amount`, `booking_vehicles.settlement_amount`, `bookings.settlement_amount`, `bookings.booking_code` (unik), `company_settings.tagline`, `company_settings.admin_name`, `company_settings.admin_signature_path`.
- Seeder role + superadmin (password production wajib diisi): selesai.
- Test: `php artisan test` → 180 passed.
- Full reset production 8 Des 2026 dan reset ulang 9 Des 2026: akun `admin@mitratrans.com` (superadmin) + `crew@mitratrans.com` (crew); kendaraan, tipe kendaraan, crew, jadwal, booking, lampiran/file dihapus; role/permission, company settings, public-schedule settings, dan 4 master fasilitas dipertahankan. Backup terbaru `db-20261209-095359.dump`; restore check OK.
- Deviasi/penyesuaian saat implementasi:
  - Admin diberi `roles.view` agar bisa memilih role saat membuat user; CRUD role tetap hanya superadmin.
  - Hanya superadmin yang boleh memberi role `superadmin` atau mengubah/menghapus akun superadmin.
  - Dokumen crew hanya dimuat untuk user dengan `media.view`.
- PostgreSQL production belum diuji koneksi runtime (belum ada kredensial); migrasi memakai tipe portable dan test berjalan di SQLite.
