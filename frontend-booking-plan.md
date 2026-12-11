# Frontend Booking Changes — TransManagement

Dokumen ini adalah **delta plan** untuk frontend engineer. Dokumen utama tetap
[frontend-plan.md](frontend-plan.md); fokus di sini hanya perubahan untuk fitur booking.

Status backend: **implemented, 146 test hijau**. Base URL production:
`http://43.157.197.42:8090/api/v1`.

## 1. Konsep

- `bookings` = transaksi booking.
- `schedules` = kalender per bus per tanggal.
- Satu booking punya satu header (customer, marketing, tanggal) dan banyak bus dengan harga + DP + pelunasan masing-masing.
- Setiap bus punya driver dan kondektur **opsional**; marketing **wajib** di level booking.
- Booking membuat satu schedule per bus per tanggal, status `booked`, dan langsung mengunci schedule.
- Edit booking lewat `PUT` bisa mengubah tanggal, bus, crew, dan harga/DP per bus sekaligus; schedule dibangun ulang secara atomik tanpa cancel/rebook. Booking ID tetap, schedule ID boleh berubah. Riwayat `settlement_amount` per bus dipertahankan.
- Cancel booking membatalkan seluruh booking dan menghapus semua schedule-nya.
- Harga, DP, dan pelunasan adalah angka rupiah bulat di level bus (`vehicles[].price`, `vehicles[].dp_amount`, `vehicles[].settlement_amount`). `total_price`, `dp_amount`, dan `settlement_amount` booking adalah jumlah dari nilai per bus; `paid_amount = dp_amount + settlement_amount`.

## 2. Permission

| Permission | superadmin | admin | crew |
| :--- | :--- | :--- | :--- |
| `bookings.view` | ✅ | ✅ | ❌ |
| `bookings.create` | ✅ | ✅ | ❌ |
| `bookings.update` | ✅ | ✅ | ❌ |
| `bookings.delete` | ✅ | ✅ | ❌ |
| `facilities.view` | ✅ | ✅ | ❌ |
| `facilities.create/update/delete` | ✅ | ✅ | ❌ |
| `schedules.view` | ✅ | ✅ | ✅ |
| `schedules.create/update/delete` | ✅ | ✅ | ❌ |

Crew hanya bisa melihat jadwal. Schedule yang sudah terikat booking tidak bisa
diubah/dihapus oleh siapa pun lewat endpoint schedule.

Tandai lunas (`POST /bookings/{id}/settle`) memakai permission `bookings.update`;
tidak ada permission baru.

## 3. Halaman dan navigasi

Tambahkan menu **Booking** untuk admin/superadmin.

| Route | Isi |
| :--- | :--- |
| `/bookings` | List booking, filter, pagination, tombol buat |
| `/bookings/new` | Form booking multi-bus |
| `/bookings/[id]` | Detail booking, edit header, cancel |
| `/schedules` | Kalender tetap ada; baris `booked` diberi badge dan link ke booking |
| `/schedules/daily` | Sama; status `booked` muncul |

Booking tidak menggantikan halaman jadwal. Booking adalah transaksi; jadwal adalah
kalender operasional per bus.

## 4. Tipe data

```ts
type BookingStatus = "confirmed" | "cancelled";
type PaymentStatus = "unpaid" | "dp_paid" | "paid";

interface Booking {
  id: number;
  booking_code: string;            // "BK-20261209-0001"
  customer_name: string;
  customer_phone: string;
  customer_email: string | null;
  customer_address: string | null;
  marketing: { id: number; name: string } | null;
  start_date: string;              // "2026-12-10"
  end_date: string;                // "2026-12-12"
  departure_time: string | null;   // "08:00"
  destination: string | null;
  pickup_point: string | null;     // free text
  passenger_count: number | null;  // jumlah penumpang, >= 1
  total_price: number;             // rupiah bulat; jumlah server dari price semua bus
  dp_amount: number;               // rupiah bulat; jumlah server dari dp_amount semua bus (riwayat DP)
  settlement_amount: number;       // rupiah bulat; jumlah server dari pelunasan semua bus
  paid_amount: number;             // dp_amount + settlement_amount
  remaining_amount: number;        // max(total_price - paid_amount, 0)
  payment_status: PaymentStatus;
  status: BookingStatus;
  notes: string | null;
  vehicles: BookingVehicle[];
  facilities: { id: number; name: string }[];
  schedules: BookingSchedule[];
}

interface BookingVehicle {
  id: number;
  price: number;                   // harga per armada (rupiah)
  dp_amount: number;               // DP per armada (rupiah); <= price; tidak berubah saat settle
  settlement_amount: number;       // pelunasan per armada (rupiah); 0 sebelum settle
  vehicle: {
    id: number;
    code: string;
    name: string;
    plate_number: string;
    thumbnail_url: string | null;
  };
  driver: { id: number; name: string } | null;
  kondektur: { id: number; name: string } | null;
}

interface BookingSchedule {
  id: number;
  schedule_date: string;           // "2026-12-10"
  status: "booked";
}
```

Catatan:
- `id` selalu number.
- Tanggal booking memakai `YYYY-MM-DD`.
- `departure_time` memakai `HH:mm` atau null.
- Harga/DP/pelunasan integer rupiah; jangan pakai float. Harga dan DP diisi per bus (`vehicles[].price`, `vehicles[].dp_amount`); `total_price`/`dp_amount`/`settlement_amount` booking adalah hasil jumlah server, bukan input. `settlement_amount` hanya diisi lewat settle (tidak client-writable).
- `payment_status` dihitung dari `paid_amount` (`dp_amount + settlement_amount`): `unpaid` jika 0, `paid` jika >= `total_price`, selain itu `dp_paid` (termasuk pelunasan parsial).
- `passenger_count` integer >= 1 atau null; tidak memengaruhi jumlah schedule.
- `facilities` array `{ id, name }` per booking (bukan per bus), hanya fasilitas yang dipilih.
- `marketing` boleh crew aktif mana pun.

## 5. API booking

Semua endpoint butuh `Authorization: Bearer <token>`.

### 5.1 List

`GET /bookings`

Query:
- `status`: `confirmed` | `cancelled`
- `from`, `to`: filter tanggal booking
- `q`: cari customer name/phone
- `vehicle_id`
- `marketing_id`
- `sort`: `start_date` | `created_at` (default `start_date`)
- `direction`: `asc` | `desc` (default `desc`)
- `per_page`: 1..100, default 20

Response:

```json
{
  "success": true,
  "data": [ { "id": 1, "customer_name": "...", "...": "..." } ],
  "meta": { "current_page": 1, "last_page": 1, "per_page": 20, "total": 1 }
}
```

`data` memakai bentuk `Booking` yang sama dengan detail.

### 5.2 Detail

`GET /bookings/{id}`

Response:

```json
{
  "success": true,
  "data": {
    "id": 1,
    "booking_code": "BK-20261210-0001",
    "customer_name": "Rina",
    "customer_phone": "081211112222",
    "customer_email": "rina@example.com",
    "customer_address": "Jl. Contoh No. 1",
    "marketing": { "id": 2, "name": "Marketing 01" },
    "start_date": "2026-12-10",
    "end_date": "2026-12-12",
    "departure_time": "08:00",
    "destination": "Bandung",
    "pickup_point": "Terminal Kampung Rambutan",
    "passenger_count": 35,
    "total_price": 5000000,
    "dp_amount": 1000000,
    "settlement_amount": 0,
    "paid_amount": 1000000,
    "remaining_amount": 4000000,
    "payment_status": "dp_paid",
    "status": "confirmed",
    "notes": "Trip keluarga",
    "vehicles": [
      {
        "id": 1,
        "price": 5000000,
        "dp_amount": 1000000,
        "settlement_amount": 0,
        "vehicle": {
          "id": 1,
          "code": "BUS-01",
          "name": "Bus 01",
          "plate_number": "B 1234 XY",
          "thumbnail_url": "http://.../storage/vehicles/1/foto.png"
        },
        "driver": { "id": 2, "name": "Budi" },
        "kondektur": { "id": 3, "name": "Siti" }
      }
    ],
    "facilities": [
      { "id": 1, "name": "Bantal" },
      { "id": 2, "name": "Selimut" }
    ],
    "schedules": [
      { "id": 10, "schedule_date": "2026-12-10", "status": "booked" },
      { "id": 11, "schedule_date": "2026-12-11", "status": "booked" },
      { "id": 12, "schedule_date": "2026-12-12", "status": "booked" }
    ]
  }
}
```

### 5.3 Create

`POST /bookings`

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

Validasi penting:
- `customer_name` dan `customer_phone` wajib.
- `marketing_id` wajib, crew aktif, tanpa tipe khusus.
- `start_date`, `end_date` wajib; `end_date >= start_date`.
- `vehicles.*.price` wajib integer >= 0 per bus; `vehicles.*.dp_amount` opsional integer >= 0 (default 0). `total_price`/`dp_amount` booking dihitung server dari jumlah per bus (jangan kirim keduanya di level booking). `settlement_amount` tidak diterima di create/update (hanya lewat settle).
- `vehicles.*.dp_amount` tidak boleh melebihi `price` bus tersebut (error `vehicles.{index}.dp_amount`).
- `passenger_count` opsional, integer >= 1.
- `facility_ids` opsional, array id fasilitas unik; hanya fasilitas `is_active` yang diterima. Fasilitas per booking, bukan per bus.
- `vehicles` minimal 1; `vehicle_id` tidak boleh duplikat dan harus aktif.
- `driver_id` opsional, cukup crew aktif; SIM tidak wajib (`has_sim` hanya informasi).
- `kondektur_id` opsional, harus crew aktif.
- Driver dan kondektur dalam satu bus tidak boleh orang yang sama.
- Crew tidak boleh dipakai di dua bus pada tanggal yang sama.
- Kalau ada konflik bus/crew, seluruh booking rollback (tidak ada partial).

Response `201` dengan `success`, `message`, `data` (bentuk detail).

### 5.4 Update

`PUT /bookings/{id}` — semua field opsional (`sometimes`).

Boleh dikirim:
- `customer_name`, `customer_phone`, `customer_email`, `customer_address`
- `marketing_id`
- `start_date`, `end_date`
- `departure_time`, `destination`, `pickup_point`, `notes`
- `passenger_count`: integer >= 1 atau null
- `vehicles`: array `{ vehicle_id, price, dp_amount?, driver_id?, kondektur_id? }` (validasi sama dengan create; `price` wajib per bus, `dp_amount` opsional)
- `facility_ids`: array id fasilitas aktif (opsional; jika dikirim, fasilitas disinkronkan)

Perilaku:
- Booking `cancelled` tidak bisa diedit; backend membalas `422`.
- Crew per bus berlaku untuk semua tanggal bus tersebut, bukan per tanggal.
- Jika `start_date`/`end_date` atau `vehicles`/crew berubah, backend menghapus semua schedule booking lalu membuat ulang dalam satu transaksi:
  - Booking ID tetap; schedule ID boleh berubah.
  - Schedule `ready` yang belum dipakai boleh dipakai ulang.
  - Konflik bus/crew (dengan booking lain, atau crew yang sama di dua bus pada tanggal yang sama) membalas `422` dan seluruh perubahan di-rollback. Data lama (tanggal, bus, crew, schedule) tetap.
  - Bus yang dihapus dari `vehicles` dilepas schedule-nya dan kembali bebas.
- Jika tanggal dan bus/crew tidak berubah, hanya header yang diupdate; `departure_time`, `destination`, dan `notes` ikut disinkronkan ke semua schedule.
- Jika `vehicles` dikirim, setiap bus wajib `price` dan boleh `dp_amount`; `total_price` dan `dp_amount` booking dihitung ulang dari semua bus. Item lama tanpa `dp_amount` mempertahankan DP lama; item baru default 0. `settlement_amount` per bus dipertahankan sebagai riwayat (bus baru default 0) dan `settlement_amount` booking selalu jumlah nilai per bus. Jika `vehicles` tidak dikirim, harga/DP/pelunasan/total lama tidak berubah dan `dp_amount`/`settlement_amount` di level booking diabaikan.
- `facility_ids` hanya disinkronkan jika field dikirim. Tanpa `facility_ids`, fasilitas booking lama dipertahankan. Mengirim array kosong menghapus semua fasilitas booking.

Tidak perlu cancel/rebook untuk mengubah tanggal/bus/crew/harga/DP. DP divalidasi per bus (tidak boleh melebihi harga bus). `total_price`, `dp_amount`, dan `settlement_amount` bukan input; kirim harga/DP lewat `vehicles[].price` dan `vehicles[].dp_amount`.

### 5.5 Cancel

`DELETE /bookings/{id}`

- Membatalkan seluruh booking.
- Semua schedule booking dihapus; bus kembali bebas.
- Booking tetap tersimpan dengan status `cancelled` (history).
- Cancel kedua kali mengembalikan `422`.

Response:

```json
{ "success": true, "message": "Booking berhasil dibatalkan." }
```

### 5.6 Tandai Lunas (Pelunasan)

`POST /bookings/{id}/settle` — permission `bookings.update`; crew `403`.

Tombol **Tandai Lunas** di detail booking (muncul saat `payment_status` belum `paid` dan booking `confirmed`).

- Tanpa body.
- Sukses `200`: `message: "Booking berhasil dilunasi."`, `data` = detail booking (bentuk sama dengan `GET /bookings/{id}`) dengan `payment_status: "paid"`, `remaining_amount: 0`, `paid_amount = total_price`, dan `settlement_amount` tiap bus = `max(price - dp_amount, 0)`. `dp_amount` tidak berubah (riwayat DP tetap).
- Booking sudah `paid`: tetap `200`, `message: "Booking sudah lunas."` (idempoten; aman diklik ulang).
- Booking `cancelled`: `422` `"Booking sudah dibatalkan."`
- Booking tanpa harga (`total_price <= 0`): `422` `"Harga armada belum diisi."`
- Schedule dan status booking tidak berubah.

UX: konfirmasi dulu ("Tandai booking ini lunas? DP tetap tercatat, pelunasan dihitung dari sisa harga."), lalu setelah sukses invalidate cache/detail + list booking dan tampilkan badge `paid`.

### 5.6.1 Bulk Tandai Lunas

`POST /bookings/bulk-settle` — permission `bookings.update`; crew `403`.

Body:
```json
{ "booking_ids": [12, 13, 14] }
```

Aturan:
- maksimal 100 ID, unik, harus ada.
- Booking `paid` dilewati; booking `cancelled` atau `total_price <= 0` membuat seluruh proses rollback `422`.
- Response:
```json
{
  "success": true,
  "message": "2 booking berhasil dilunasi.",
  "data": [{ "id": 12, "booking_code": "BK-...", "payment_status": "paid" }],
  "meta": { "settled": 2, "already_paid": 1 }
}
```
- Jika semua sudah paid: `message: "Semua booking sudah lunas."`, `meta.settled=0`.

UI: checkbox di list booking, tombol **Tandai Lunas** untuk selected rows, konfirmasi jumlah booking, lalu invalidate list/detail. Tampilkan error 422 jika ada booking cancelled/tanpa harga.

### 5.7 Kwitansi & SPJ (JSON & PDF)

Keduanya butuh permission `bookings.view`; crew mendapat `403`. Tidak mengubah schedule.

Versi PDF: `GET /bookings/{id}/kwitansi/pdf` dan `GET /schedules/{id}/spj/pdf`. Respons `application/pdf` sebagai download (`kwitansi-{booking_code}.pdf`, `spj-{booking_code}-{vehicle_code}.pdf`). Endpoint JSON di bawah tetap tersedia sebagai fallback dan bentuk datanya sama.

`GET /bookings/{id}/kwitansi`:

```json
{
  "success": true,
  "data": {
    "company": { "name": "...", "tagline": "...", "phone": "...", "logo_url": "...", "office_address": "...", "bank_name": "...", "bank_account_number": "...", "bank_account_name": "..." },
    "admin": { "name": "Admin Utama", "signature_url": "..." },
    "booking_code": "BK-20261210-0001",
    "customer_name": "Rina", "customer_phone": "0812...", "customer_email": "...", "customer_address": "...",
    "marketing": { "id": 2, "name": "Marketing 01" },
    "start_date": "2026-12-10", "end_date": "2026-12-12", "departure_time": "08:00",
    "destination": "Bandung", "pickup_point": "Terminal Kampung Rambutan", "passenger_count": 35,
    "vehicles": [ { "id": 1, "code": "B-01", "name": "Bus B-01", "plate_number": "B 01 XY", "price": 5000000, "dp_amount": 1000000, "settlement_amount": 0 } ],
    "facilities": [ { "id": 1, "name": "Bantal" } ],
    "total_price": 5000000, "dp_amount": 1000000, "settlement_amount": 0, "paid_amount": 1000000, "remaining_amount": 4000000, "payment_status": "dp_paid",
    "received_by_name": "Admin Utama",
    "generated_at": "2026-12-09T10:00:00+07:00"
  }
}
```

`GET /schedules/{id}/spj` (per bus/tanggal):

```json
{
  "success": true,
  "data": {
    "company": { "name": "...", "tagline": "...", "phone": "...", "logo_url": "...", "office_address": "...", "bank_name": "...", "bank_account_number": "...", "bank_account_name": "..." },
    "admin": { "name": "Admin Utama", "signature_url": "..." },
    "spj_number": "BK-20261210-0001-B-01",
    "booking_code": "BK-20261210-0001",
    "schedule_date": "2026-12-10",
    "start_date": "2026-12-10", "end_date": "2026-12-12", "departure_time": "08:00",
    "destination": "Bandung", "pickup_point": "Terminal Kampung Rambutan", "passenger_count": 35,
    "customer_name": "Rina", "customer_phone": "0812...", "customer_address": "...",
    "marketing": { "id": 2, "name": "Marketing 01" },
    "vehicle": { "id": 1, "code": "B-01", "name": "Bus B-01", "plate_number": "B 01 XY" },
    "driver": { "id": 3, "name": "Budi" },
    "kondektur": { "id": 4, "name": "Siti" },
    "facilities": [ { "id": 1, "name": "Bantal" } ],
    "notes": "Trip keluarga",
    "received_by_name": "Admin Utama",
    "generated_at": "2026-12-09T10:00:00+07:00"
  }
}
```

Jadwal manual tanpa `booking_id` membalas `422` dengan pesan ramah (JSON maupun PDF). Gunakan tombol "Cetak Kwitansi" di detail booking dan "Cetak SPJ" di baris schedule/timeline per bus; arahkan tombol ke endpoint `/pdf` untuk download langsung, atau tetap render dari JSON jika butuh tampilan kustom.

### 5.8 Analytics overview

`GET /api/v1/analytics/overview` (permission `analytics.view`; crew 403) untuk dashboard/chart booking.

Query: `from`, `to` (YYYY-MM-DD, inklusif, default awal/akhir bulan berjalan Asia/Jakarta), `granularity=day|week|month` (default `day`), `date_basis=start_date|created_at` (default `start_date`), `marketing_id`, `vehicle_type_id`, `status=confirmed|cancelled`. `to < from` → 422.

```json
{
  "success": true,
  "data": {
    "period": { "from": "2026-12-01", "to": "2026-12-31", "granularity": "day", "date_basis": "start_date" },
    "kpi": {
      "bookings_total": 10, "bookings_confirmed": 9, "bookings_cancelled": 1,
      "gross_booking_value": 45000000, "revenue": 22000000, "outstanding": 23000000,
      "average_booking_value": 5000000, "passengers": 180, "fleet_utilization_pct": 42.15
    },
    "trend": [ { "period": "2026-12-01", "bookings": 2, "cancelled": 0, "gross_booking_value": 9000000, "revenue": 4000000, "outstanding": 5000000 } ],
    "marketing": [ { "id": 1, "name": "Mita", "bookings": 4, "cancelled": 0, "gross_booking_value": 20000000, "revenue": 9000000, "outstanding": 11000000, "avg_booking_value": 5000000 } ],
    "vehicle_types": [ { "id": 1, "name": "Bus", "bookings": 6, "gross_booking_value": 30000000, "revenue": 15000000 } ],
    "vehicles": [ { "id": 1, "code": "B-01", "name": "Bus B-01", "vehicle_type": "Bus", "bookings": 3, "gross_booking_value": 15000000, "booked_days": 8, "utilization_pct": 25.81 } ],
    "payments": [ { "status": "unpaid", "count": 1, "paid_amount": 0, "outstanding": 5000000 } ],
    "destinations": [ { "destination": "Bandung", "bookings": 3, "gross_booking_value": 15000000, "revenue": 7000000 } ],
    "facilities": [ { "id": 1, "name": "AC", "bookings": 4 } ]
  }
}
```

- Revenue = `paid_amount` (`dp_amount + settlement_amount`) booking **confirmed**; gross = `total_price` confirmed; outstanding = `remaining_amount` confirmed. Cancelled hanya menambah `bookings_cancelled`/`cancelled` di trend & marketing. Status bayar dari accessor `paid`/`dp_paid`/`unpaid`.
- `trend.period`: `Y-m-d`, ISO week `YYYY-Www` (mis. `2026-W49`), atau `Y-m`. Bucket kosong bernilai nol; breakdown tanpa data = array kosong.
- Utilisasi memakai semua hari kalender dan kendaraan `active` saja; `vehicles[].utilization_pct` = booked_days / jumlah hari.
- Revenue `vehicle_types` dialokasikan proporsional terhadap harga bus dalam booking (bisa selisih pembulatan beberapa rupiah); revenue per kendaraan tidak dihitung (pakai gross per kendaraan).
- Chart yang disarankan: line revenue vs gross di `trend`, bar `bookings`/`cancelled`; donut `payments` dan `vehicle_types`; bar horizontal `marketing` dan `destinations`; bar `vehicles.utilization_pct`; KPI cards revenue/outstanding/avg/passengers/utilization.
- **Batasan**: belum ada riwayat tanggal pembayaran, jadi revenue adalah posisi terbayar saat ini dan ditempatkan pada periode `date_basis`, bukan arus kas per tanggal bayar. Jangan totalkan revenue per booking/tipe kendaraan sebagai kas aktual.

### 5.9 Laporan kendaraan & marketing

Dua endpoint JSON (permission `analytics.view`; crew 403; tampilkan menu **Laporan** hanya untuk admin/superadmin). Query umum: `from`, `to` (YYYY-MM-DD inklusif, default awal/akhir bulan berjalan Asia/Jakarta), `status=confirmed|cancelled`, `include_bookings=true|false` (default `true`). `to < from` → 422. Basis tanggal tetap `start_date` booking.

**`GET /reports/vehicles`** — filter `vehicle_id`, `vehicle_type_id`. Semua kendaraan `active` urut `code` (kecuali `vehicle_id`); kendaraan tanpa booking bernilai nol.

```json
{
  "success": true,
  "data": {
    "period": { "from": "2026-12-01", "to": "2026-12-31", "date_basis": "start_date" },
    "totals": { "vehicles": 3, "bookings": 4, "cancelled": 1, "gross_booking_value": 16000000, "dp_amount": 6500000, "settlement_amount": 1000000, "paid_amount": 7500000, "outstanding": 8500000 },
    "rows": [
      {
        "vehicle": { "id": 1, "code": "B-01", "name": "Bus B-01", "plate_number": "B B01 XY", "vehicle_type": { "id": 1, "name": "Bus" }, "seat_capacity": 40 },
        "bookings": 3, "cancelled": 0,
        "booked_days": 5, "utilization_pct": 16.13,
        "gross_booking_value": 12000000, "dp_amount": 3500000, "settlement_amount": 1000000,
        "paid_amount": 4500000, "outstanding": 7500000,
        "driver_days": 5, "kondektur_days": 4,
        "bookings_detail": [
          {
            "id": 1, "booking_code": "BK-20261201-0001", "customer_name": "Andi", "customer_phone": "0811",
            "marketing": { "id": 1, "name": "Mita" },
            "start_date": "2026-12-01", "end_date": "2026-12-02", "destination": "Bandung", "pickup_point": "Kantor",
            "status": "confirmed", "price": 5000000, "dp_amount": 2000000, "settlement_amount": 1000000,
            "paid_amount": 3000000, "remaining_amount": 2000000, "schedule_dates": ["2026-12-01", "2026-12-02"]
          }
        ]
      }
    ]
  }
}
```

**`GET /reports/marketing`** — filter `marketing_id`. Hanya marketing yang punya booking pada periode, urut nama.

```json
{
  "success": true,
  "data": {
    "period": { "from": "2026-12-01", "to": "2026-12-31", "date_basis": "start_date" },
    "totals": { "bookings": 4, "cancelled": 1, "gross_booking_value": 16000000, "dp_amount": 6500000, "settlement_amount": 1000000, "paid_amount": 7500000, "outstanding": 8500000, "passengers": 65 },
    "rows": [
      {
        "marketing": { "id": 1, "name": "Mita" },
        "bookings": 3, "cancelled": 0,
        "gross_booking_value": 14000000, "dp_amount": 4500000, "settlement_amount": 1000000,
        "paid_amount": 5500000, "outstanding": 8500000,
        "average_booking_value": 4666667, "passengers": 60, "unique_customers": 1,
        "bookings_detail": [
          {
            "id": 5, "booking_code": "BK-20261220-0005", "customer_name": "Eka", "customer_phone": "",
            "start_date": "2026-12-20", "end_date": "2026-12-21", "destination": "Yogyakarta", "pickup_point": "Terminal",
            "status": "confirmed", "total_price": 6000000, "dp_amount": 2000000, "settlement_amount": 0,
            "paid_amount": 2000000, "remaining_amount": 4000000, "passenger_count": 20,
            "vehicles": [ { "id": 1, "code": "B-01", "name": "Bus B-01", "plate_number": "B B01 XY", "price": 4000000, "dp_amount": 1000000, "settlement_amount": 0 } ],
            "facilities": [ { "id": 1, "name": "AC" }, { "id": 2, "name": "WiFi" } ]
          }
        ]
      }
    ]
  }
}
```

- Definisi: gross = harga booking/bus **confirmed**; DP/settlement = nilai tersimpan; paid = DP + settlement; outstanding = `max(gross - paid, 0)`; booking cancelled hanya menambah `cancelled`. `utilization_pct` = booked day / jumlah hari kalender periode x 100 (2 desimal). `average_booking_value` = gross / booking confirmed.
- `unique_customers` = jumlah telepon customer unik confirmed (trim; null/`''`/`-` diabaikan). **Tidak ada jumlah penumpang per kendaraan.**
- Total dihitung di level booking (distinct), bukan menjumlahkan `rows[].bookings`. `include_bookings=false` menghilangkan `bookings_detail` dan mempercepat respons.
- Menu yang disarankan: **Laporan** di sidebar admin/superadmin, halaman dengan tab Kendaraan/Marketing, tabel + filter bar, kartu total, dan expandable detail booking. Export PDF/Excel belum ada; bila dibutuhkan nanti, buat di frontend dari JSON ini.

## 6. Form booking

Urutan field yang disarankan:

1. **Customer**
   - Nama (wajib)
   - Telepon (wajib)
   - Email (opsional)
   - Alamat (opsional)
2. **Marketing**
   - Select marketing (wajib).
   - Load dari `GET /crews?status=active&per_page=100`; semua crew aktif boleh.
3. **Trip**
   - Tanggal mulai (wajib)
   - Tanggal selesai (wajib; default sama dengan tanggal mulai)
   - Jam berangkat (opsional)
   - Tujuan (opsional)
   - Titik penjemputan (opsional, free text)
   - Jumlah penumpang (opsional; integer >= 1, boleh kosong/null)
4. **Bus**
   - Tombol tambah bus; setiap baris:
     - kendaraan (wajib, hanya `active`)
     - harga armada (wajib; integer rupiah >= 0) — total booking dihitung dari jumlah baris
     - DP armada (opsional; integer rupiah >= 0, default 0, tidak boleh > harga armada) — DP booking dihitung dari jumlah baris
     - driver (opsional; `GET /crews?status=active`; `has_sim` hanya badge informasi)
     - kondektur (opsional; `GET /crews?status=active`)
   - Tampilkan thumbnail kendaraan di baris terpilih.
   - Cegah pilih kendaraan yang sama dua kali.
   - Cegah crew yang sama dipakai di dua baris.
5. **Fasilitas**
   - Multi-select/checkbox fasilitas booking (opsional; berlaku untuk seluruh booking, bukan per bus).
   - Load dari `GET /facilities?active=1` (urut nama).
   - Kirim `facility_ids` berisi id terpilih; array kosong = tanpa fasilitas.
6. **Harga & DP**
   - Harga dan DP per bus diisi di baris bus (lihat bagian 4).
   - Total harga dan total DP read-only, dihitung dari jumlah nilai semua bus.
   - Pelunasan (`settlement_amount`) hanya berasal dari tombol Tandai Lunas, tidak diisi di form create/edit.
   - Preview sisa pembayaran dan status memakai `paid_amount` (`DP + pelunasan`):
     - Total DP + pelunasan 0 -> `unpaid`
     - 0 < Total DP + pelunasan < Total harga -> `dp_paid`
     - Total DP + pelunasan >= Total harga -> `paid`
7. **Catatan** (opsional)

UX:
- Tampilkan ringkasan jumlah schedule yang akan dibuat: `jumlah bus x jumlah hari`.
- Konfirmasi sebelum submit.
- Setelah sukses, redirect ke `/bookings/[id]`.
- Jika `422`, map `errors` ke field; error konflik bus/crew biasanya di key `vehicles` atau `vehicles.0.driver_id`.

## 7. Detail/edit booking

Tampilkan:
- Badge status booking (`confirmed`/`cancelled`) dan payment status.
- `booking_code` (monospace, bisa dicopy).
- Customer + marketing.
- Tanggal, jam, tujuan.
- Jumlah penumpang (`passenger_count`, null jika tidak diisi).
- Total (hasil jumlah), DP (hasil jumlah), pelunasan (hasil jumlah), `paid_amount`, sisa.
- Daftar bus + harga, DP, dan pelunasan per bus + driver/kondektur + thumbnail. DP tetap tampil setelah settle (riwayat).
- Daftar fasilitas booking (`facilities`), kosongkan state jika tidak ada.
- Daftar schedule yang dihasilkan sebagai timeline (tanggal + status, urut `schedule_date`), plus tombol cetak SPJ per bus.
- Tombol Edit (header + tanggal/bus/harga/DP/crew), Tandai Lunas (jika belum `paid`, konfirmasi lalu `POST /bookings/{id}/settle`), Cancel (konfirmasi), dan link ke jadwal per bus.

Edit:
- Form edit bisa mengirim field header, tanggal, `vehicles` (bus + harga + DP + driver/kondektur per bus), dan `facility_ids` (multi-select fasilitas; kosongkan untuk menghapus semua).
- Crew per bus berlaku untuk semua tanggal bus tersebut.
- Booking ID tetap setelah edit; schedule ID boleh berubah.
- Konflik reschedule/bus/crew membalas `422` dan me-rollback; data lama tetap tampil.
- Cancel tetap membatalkan seluruh booking, bukan per bus.

## 8. Dampak ke halaman jadwal yang sudah ada

- `GET /schedules` dan `GET /schedules/daily` sekarang bisa mengembalikan status `booked`.
- Schedule `booked` diberi badge **Booked** dan tombol edit/delete harus disembunyikan/disabled.
- `booking` pada response schedule hanya berisi ringkasan:
  `{ id, status, start_date, end_date }`; jangan mengandalkan customer/harga di situ.
- Untuk detail customer/harga, buka `GET /bookings/{id}`.
- `PUT /schedules/{id}` dan `DELETE /schedules/{id}` pada schedule `booked` akan `422`:
  `"Jadwal sudah terikat booking. Batalkan booking terlebih dahulu."`
- Schedule manual (non-booking) tetap bisa dibuat untuk maintenance/off/ready.

## 9. Jadwal publik

`GET /public/schedules` tidak berubah bentuknya, tetapi sekarang bisa berisi
schedule dengan `status: "booked"`.

- Foto bus: gunakan `vehicle.thumbnail_url` sebagai cover; kalau null, tampilkan placeholder. Foto tambahan tersedia dari `GET /vehicles/{id}` (`attachments` category `photo`) atau `GET /public/vehicles` (`photos`).
- Crew: `driver`/`kondektur` hanya muncul jika setting `show_crew` aktif.
- Marketing, customer, harga, dan DP **tidak** pernah dikirim ke publik.
- Tangani `429` dari throttle 60/menit.

## 10. Error yang perlu ditangani

| Status | Arti |
| :--- | :--- |
| 401 | Token tidak ada/expired; redirect login |
| 403 | Role tidak punya permission |
| 404 | Booking/schedule tidak ditemukan |
| 422 | Validasi atau konflik booking/crew/schedule |
| 429 | Throttle endpoint publik |

Bentuk error validasi:

```json
{
  "success": false,
  "message": "The given data was invalid.",
  "errors": {
    "vehicles": ["Kendaraan sudah terpakai pada tanggal 2026-12-10."]
  }
}
```

Konflik booking/crew membatalkan seluruh transaksi. Jangan menampilkan booking
sebagai berhasil jika response bukan `201`.

## 11. Test plan frontend

- Buat booking 1 bus tanpa driver/kondektur, DP 0.
- Buat booking multi-bus dengan driver/kondektur berbeda dan DP per armada; cek total DP = jumlah DP armada.
- DP parsial dan DP penuh; cek badge/payment status.
- DP per armada > harga armada ditolak 422 (`vehicles.{index}.dp_amount`).
- Edit DP per armada; total DP dan status dihitung ulang.
- Tandai Lunas pada booking DP parsial: DP bus tidak berubah, `settlement_amount` tiap bus = harga - DP, `paid_amount` = total, status `paid`, sisa 0, schedule tetap.
- Tandai Lunas pada booking yang sudah `paid`: 200 idempoten ("Booking sudah lunas.").
- Edit harga/DP setelah settle: riwayat `settlement_amount` per bus tetap; sisa/status dihitung ulang.
- Tandai Lunas booking cancelled / tanpa harga: 422 dengan pesan sesuai.
- Bulk Tandai Lunas: pilih beberapa booking, yang paid dilewati, `meta.settled`/`already_paid` benar.
- Bulk Tandai Lunas dengan salah satu cancelled/tanpa harga: 422 dan semua booking lain tidak berubah.
- Bulk Tandai Lunas tanpa pilihan / ID duplikat / ID tidak ada: 422 validasi.
- Buat/edit booking dengan `passenger_count`; nilai 0 atau negatif ditolak 422.
- Customer/marketing wajib; marketing dari crew aktif mana pun.
- Duplikat bus dan crew bentrok.
- Edit header, tanggal, bus, dan crew per bus berhasil; crew satu bus berlaku semua tanggal.
- Reschedule konflik (bus/crew bentrok atau crew dobel di dua bus) 422 dan rollback; data lama tetap.
- Edit booking `cancelled` 422.
- Cancel booking; schedule hilang dari kalender; cancel kedua 422.
- Schedule `booked` tidak bisa edit/delete.
- List filter status/from/to/q/vehicle/marketing + pagination.
- Public schedule menampilkan thumbnail dan status booked; crew mengikuti toggle.
- Crew role tidak bisa membuka `/bookings`.

## 12. Asumsi dan batasan

- Tidak ada master customer; customer disimpan inline di booking.
- Satu marketing per booking; marketing boleh crew aktif mana pun.
- Satu driver dan satu kondektur per bus, keduanya opsional.
- Harga/DP/pelunasan integer rupiah per bus; belum ada payment gateway/riwayat transaksi pembayaran. "Tandai Lunas" mencatat nominal pelunasan (`settlement_amount`) tanpa menimpa DP, bukan mencatat pembayaran.
- Analytics memakai `paid_amount` saat ini (bukan arus kas per tanggal bayar) dan ditempatkan pada periode `date_basis`; belum ada riwayat tanggal pembayaran.
- Reschedule/perubahan bus/crew lewat PUT atomik; booking ID stabil, schedule ID boleh berubah. Cancel tetap seluruh booking.
- Cancel = seluruh booking, bukan per bus.
- Setelah full reset production, data operasional kosong; akun admin/crew dipertahankan.
- Booking list/detail memakai bentuk data yang sama; jangan membuat wrapper berbeda.
