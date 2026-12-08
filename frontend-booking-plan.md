# Frontend Booking Changes — TransManagement

Dokumen ini adalah **delta plan** untuk frontend engineer. Dokumen utama tetap
[frontend-plan.md](frontend-plan.md); fokus di sini hanya perubahan untuk fitur booking.

Status backend: **implemented, 121 test hijau**. Base URL production:
`http://43.157.197.42:8090/api/v1`.

## 1. Konsep

- `bookings` = transaksi booking.
- `schedules` = kalender per bus per tanggal.
- Satu booking punya satu header (customer, marketing, tanggal, harga, DP) dan banyak bus.
- Setiap bus punya driver dan kondektur **opsional**; marketing **wajib** di level booking.
- Booking membuat satu schedule per bus per tanggal, status `booked`, dan langsung mengunci schedule.
- Edit booking lewat `PUT` bisa mengubah tanggal, bus, dan crew per bus sekaligus; schedule dibangun ulang secara atomik tanpa cancel/rebook. Booking ID tetap, schedule ID boleh berubah.
- Cancel booking membatalkan seluruh booking dan menghapus semua schedule-nya.
- Harga dan DP adalah angka rupiah bulat di level booking, bukan per bus.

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
  total_price: number;             // rupiah bulat
  dp_amount: number;
  remaining_amount: number;
  payment_status: PaymentStatus;
  status: BookingStatus;
  notes: string | null;
  vehicles: BookingVehicle[];
  facilities: { id: number; name: string }[];
  schedules: BookingSchedule[];
}

interface BookingVehicle {
  id: number;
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
- Harga/DP integer rupiah; jangan pakai float.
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
    "remaining_amount": 4000000,
    "payment_status": "dp_paid",
    "status": "confirmed",
    "notes": "Trip keluarga",
    "vehicles": [
      {
        "id": 1,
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
  "total_price": 5000000,
  "dp_amount": 1000000,
  "notes": "Trip keluarga",
  "vehicles": [
    { "vehicle_id": 1, "driver_id": 2, "kondektur_id": 3 },
    { "vehicle_id": 2, "driver_id": null, "kondektur_id": null }
  ],
  "facility_ids": [1, 2]
}
```

Validasi penting:
- `customer_name` dan `customer_phone` wajib.
- `marketing_id` wajib, crew aktif, tanpa tipe khusus.
- `start_date`, `end_date` wajib; `end_date >= start_date`.
- `total_price` wajib integer >= 0.
- `passenger_count` opsional, integer >= 1.
- `facility_ids` opsional, array id fasilitas unik; hanya fasilitas `is_active` yang diterima. Fasilitas per booking, bukan per bus.
- `dp_amount` opsional, default 0, tidak boleh melebihi `total_price`.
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
- `total_price`, `dp_amount`
- `vehicles`: array `{ vehicle_id, driver_id?, kondektur_id? }` (validasi sama dengan create)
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
- `facility_ids` hanya disinkronkan jika field dikirim. Tanpa `facility_ids`, fasilitas booking lama dipertahankan. Mengirim array kosong menghapus semua fasilitas booking.

Tidak perlu cancel/rebook untuk mengubah tanggal/bus/crew. `dp_amount` divalidasi terhadap `total_price` hasil gabungan (nilai baru atau lama).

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
     - driver (opsional; `GET /crews?status=active`; `has_sim` hanya badge informasi)
     - kondektur (opsional; `GET /crews?status=active`)
   - Tampilkan thumbnail kendaraan di baris terpilih.
   - Cegah pilih kendaraan yang sama dua kali.
   - Cegah crew yang sama dipakai di dua baris.
5. **Fasilitas**
   - Multi-select/checkbox fasilitas booking (opsional; berlaku untuk seluruh booking, bukan per bus).
   - Load dari `GET /facilities?active=1` (urut nama).
   - Kirim `facility_ids` berisi id terpilih; array kosong = tanpa fasilitas.
6. **Harga**
   - Total harga (wajib; integer rupiah)
   - DP (default 0; tidak boleh > total)
   - Preview sisa pembayaran dan status:
     - DP 0 -> `unpaid`
     - 0 < DP < total -> `dp_paid`
     - DP >= total -> `paid`
7. **Catatan** (opsional)

UX:
- Tampilkan ringkasan jumlah schedule yang akan dibuat: `jumlah bus x jumlah hari`.
- Konfirmasi sebelum submit.
- Setelah sukses, redirect ke `/bookings/[id]`.
- Jika `422`, map `errors` ke field; error konflik bus/crew biasanya di key `vehicles` atau `vehicles.0.driver_id`.

## 7. Detail/edit booking

Tampilkan:
- Badge status booking (`confirmed`/`cancelled`) dan payment status.
- Customer + marketing.
- Tanggal, jam, tujuan.
- Jumlah penumpang (`passenger_count`, null jika tidak diisi).
- Total, DP, sisa.
- Daftar bus + driver/kondektur + thumbnail.
- Daftar fasilitas booking (`facilities`), kosongkan state jika tidak ada.
- Daftar schedule yang dihasilkan (tanggal + status).
- Tombol Edit (header + tanggal/bus/crew), Cancel (konfirmasi), dan link ke jadwal per bus.

Edit:
- Form edit bisa mengirim field header, tanggal, `vehicles` (bus + driver/kondektur per bus), dan `facility_ids` (multi-select fasilitas; kosongkan untuk menghapus semua).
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

- Foto bus: gunakan `vehicle.thumbnail_url`; kalau null, tampilkan placeholder.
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
- Buat booking multi-bus dengan driver/kondektur berbeda.
- DP parsial dan DP penuh; cek badge/payment status.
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
- Harga/DP integer rupiah; belum ada payment gateway/riwayat pembayaran.
- Reschedule/perubahan bus/crew lewat PUT atomik; booking ID stabil, schedule ID boleh berubah. Cancel tetap seluruh booking.
- Cancel = seluruh booking, bukan per bus.
- Setelah full reset production, data operasional kosong; akun admin/crew dipertahankan.
- Booking list/detail memakai bentuk data yang sama; jangan membuat wrapper berbeda.
