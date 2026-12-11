<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>SPJ {{ $spj_number }}</title>
    <style>
        @page { size: A4 portrait; margin: 14mm 14mm 12mm 14mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 11.5px; color: #1f2937; line-height: 1.5; }
        .doc-header { width: 100%; border-collapse: collapse; }
        .doc-header-logo { width: 24mm; padding-right: 4mm; vertical-align: middle; }
        .doc-header-logo img { max-width: 22mm; max-height: 22mm; }
        .doc-header-company { vertical-align: middle; text-align: center; }
        .doc-company-name { font-size: 19px; font-weight: bold; letter-spacing: 0.5px; color: #111827; }
        .doc-company-tagline { font-size: 11.5px; color: #4b5563; }
        .doc-company-address { font-size: 10.5px; color: #4b5563; }
        .doc-header-rule { border-top: 2px solid #111827; margin: 3mm 0 4mm; }
        .doc-title { text-align: center; font-size: 18px; font-weight: bold; letter-spacing: 1px; margin-bottom: 1mm; }
        .doc-subtitle { text-align: center; font-size: 11.5px; color: #4b5563; margin-bottom: 3mm; }
        table { width: 100%; border-collapse: collapse; }
        .meta { margin-bottom: 2mm; }
        .meta td { padding: 1.1mm 0; vertical-align: top; }
        .meta .label { width: 34mm; color: #6b7280; }
        .meta .value { font-weight: bold; }
        .section-title { font-size: 11px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.5px; margin: 3.5mm 0 1.5mm; padding-bottom: 1mm; border-bottom: 1px solid #d1d5db; }
        .grid td { border: 1px solid #d1d5db; padding: 2.4mm; vertical-align: top; }
        .grid .label { width: 34mm; background: #f9fafb; color: #374151; font-weight: bold; }
        .facilities { margin: 0; padding-left: 5mm; }
        .facilities li { margin-bottom: 1mm; }
        .notes { border: 1px solid #d1d5db; background: #f9fafb; padding: 3.5mm; margin-top: 2mm; min-height: 12mm; font-size: 10.5px; }
        .signature { margin-top: 7mm; width: 100%; }
        .signature td { vertical-align: top; }
        .signature .box { width: 60mm; text-align: center; }
        .signature .space { height: 18mm; }
        .signature .sig-img { max-height: 18mm; max-width: 50mm; }
        .signature .name { font-weight: bold; border-top: 1px solid #111827; padding-top: 1.5mm; }
        .doc-footer { margin-top: 8mm; padding-top: 2mm; border-top: 1px solid #d1d5db; text-align: center; font-size: 8px; color: #6b7280; }
    </style>
</head>
<body>
    @include('pdf.partials.header', ['company' => $company, 'logo_data_uri' => $logo_data_uri])

    <div class="doc-title">SURAT PERJALANAN (SPJ)</div>
    <div class="doc-subtitle">No. {{ $spj_number }}</div>

    <table class="meta">
        <tr>
            <td class="label">Kode Booking</td>
            <td class="value">: {{ $booking_code }}</td>
            <td class="label">Tanggal Jadwal</td>
            <td class="value">: {{ $schedule_date ?: '-' }}</td>
        </tr>
        <tr>
            <td class="label">Tanggal Mulai</td>
            <td class="value">: {{ $start_date ?: '-' }}</td>
            <td class="label">Tanggal Selesai</td>
            <td class="value">: {{ $end_date ?: '-' }}</td>
        </tr>
        <tr>
            <td class="label">Jam Berangkat</td>
            <td class="value">: {{ $departure_time ?: '-' }}</td>
            <td class="label">Marketing</td>
            <td class="value">: {{ $marketing['name'] ?? '-' }}</td>
        </tr>
    </table>

    <div class="section-title">Data Customer</div>
    <table class="meta">
        <tr>
            <td class="label">Nama</td>
            <td class="value">: {{ $customer_name }}</td>
            <td class="label">Telepon</td>
            <td class="value">: {{ $customer_phone ?: '-' }}</td>
        </tr>
        <tr>
            <td class="label">Alamat</td>
            <td class="value" colspan="3">: {{ $customer_address ?: '-' }}</td>
        </tr>
        <tr>
            <td class="label">Titik Jemput</td>
            <td class="value">: {{ $pickup_point ?: '-' }}</td>
            <td class="label">Tujuan</td>
            <td class="value">: {{ $destination ?: '-' }}</td>
        </tr>
        <tr>
            <td class="label">Jumlah Penumpang</td>
            <td class="value">: {{ $passenger_count ?: '-' }}</td>
            <td class="label">Fasilitas</td>
            <td class="value">: {{ $facilities->isNotEmpty() ? $facilities->pluck('name')->implode(', ') : '-' }}</td>
        </tr>
    </table>

    <div class="section-title">Data Armada &amp; Crew</div>
    <table class="grid">
        <tr>
            <td class="label">Unit</td>
            <td>{{ $vehicle['name'] }} ({{ $vehicle['code'] }})</td>
            <td class="label">Nomor Polisi</td>
            <td>{{ $vehicle['plate_number'] ?: '-' }}</td>
        </tr>
        <tr>
            <td class="label">Driver</td>
            <td>{{ $driver['name'] ?? '-' }}</td>
            <td class="label">Kondektur</td>
            <td>{{ $kondektur['name'] ?? '-' }}</td>
        </tr>
    </table>

    <div class="section-title">Catatan</div>
    <div class="notes">{{ $notes ?: '-' }}</div>

    <table class="signature">
        <tr>
            <td></td>
            <td class="box">
                <div>Diterima oleh,</div>
                <div>Admin</div>
                <div class="space">
                    @if (! empty($admin_signature_data_uri))
                        <img src="{{ $admin_signature_data_uri }}" class="sig-img" alt="Tanda tangan admin">
                    @endif
                </div>
                <div class="name">{{ $received_by_name ?: '-' }}</div>
            </td>
        </tr>
    </table>

</body>
</html>
