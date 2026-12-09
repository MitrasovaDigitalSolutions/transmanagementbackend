<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Kwitansi {{ $booking_code }}</title>
    <style>
        @page { size: A4 portrait; margin: 22mm 16mm 18mm 16mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 10px; color: #1f2937; line-height: 1.45; }
        .doc-header { width: 100%; border-collapse: collapse; }
        .doc-header-logo { width: 22mm; padding-right: 4mm; vertical-align: middle; }
        .doc-header-logo img { max-width: 20mm; max-height: 20mm; }
        .doc-header-company { vertical-align: middle; text-align: center; }
        .doc-company-name { font-size: 16px; font-weight: bold; letter-spacing: 0.5px; color: #111827; }
        .doc-company-tagline { font-size: 10px; color: #4b5563; }
        .doc-company-address { font-size: 9px; color: #4b5563; }
        .doc-header-rule { border-top: 2px solid #111827; margin: 3mm 0 5mm; }
        .doc-title { text-align: center; font-size: 15px; font-weight: bold; letter-spacing: 1px; margin-bottom: 1mm; }
        .doc-subtitle { text-align: center; font-size: 10px; color: #4b5563; margin-bottom: 5mm; }
        table { width: 100%; border-collapse: collapse; }
        .meta { margin-bottom: 4mm; }
        .meta td { padding: 0.8mm 0; vertical-align: top; }
        .meta .label { width: 32mm; color: #6b7280; }
        .meta .value { font-weight: bold; }
        .section-title { font-size: 10px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.5px; margin: 4mm 0 2mm; padding-bottom: 1mm; border-bottom: 1px solid #d1d5db; }
        .items th { background: #f3f4f6; border: 1px solid #d1d5db; padding: 2mm; font-size: 9px; text-align: left; }
        .items td { border: 1px solid #d1d5db; padding: 2mm; vertical-align: top; }
        .items .num { text-align: right; white-space: nowrap; }
        .items .center { text-align: center; }
        .totals { margin-top: 2mm; }
        .totals td { padding: 1mm 2mm; }
        .totals .label { text-align: right; width: 120mm; color: #374151; }
        .totals .value { text-align: right; width: 45mm; font-weight: bold; white-space: nowrap; }
        .totals .grand td { border-top: 1px solid #111827; font-size: 11px; }
        .facilities { margin: 0; padding-left: 5mm; }
        .facilities li { margin-bottom: 0.8mm; }
        .note-box { border: 1px solid #d1d5db; background: #f9fafb; padding: 3mm; margin-top: 4mm; font-size: 9px; }
        .signature { margin-top: 10mm; width: 100%; }
        .signature td { vertical-align: top; }
        .signature .box { width: 60mm; text-align: center; }
        .signature .space { height: 20mm; }
        .signature .name { font-weight: bold; border-top: 1px solid #111827; padding-top: 1.5mm; }
        .doc-footer { margin-top: 8mm; padding-top: 2mm; border-top: 1px solid #d1d5db; text-align: center; font-size: 8px; color: #6b7280; }
    </style>
</head>
<body>
    @include('pdf.partials.header', ['company' => $company, 'logo_data_uri' => $logo_data_uri])

    <div class="doc-title">KWITANSI PEMESANAN BUS</div>
    <div class="doc-subtitle">No. {{ $booking_code }}</div>

    <table class="meta">
        <tr>
            <td class="label">Nama Customer</td>
            <td class="value">: {{ $customer_name }}</td>
            <td class="label">Telepon</td>
            <td class="value">: {{ $customer_phone ?: '-' }}</td>
        </tr>
        <tr>
            <td class="label">Tanggal Berangkat</td>
            <td class="value">: {{ $start_date ?: '-' }}</td>
            <td class="label">Tanggal Kembali</td>
            <td class="value">: {{ $end_date ?: '-' }}</td>
        </tr>
        <tr>
            <td class="label">Jam Berangkat</td>
            <td class="value">: {{ $departure_time ?: '-' }}</td>
            <td class="label">Marketing</td>
            <td class="value">: {{ $marketing['name'] ?? '-' }}</td>
        </tr>
        <tr>
            <td class="label">Jumlah Bus</td>
            <td class="value">: {{ $vehicles->count() }}</td>
            <td class="label">Jumlah Penumpang</td>
            <td class="value">: {{ $passenger_count ?: '-' }}</td>
        </tr>
        <tr>
            <td class="label">Titik Jemput</td>
            <td class="value">: {{ $pickup_point ?: '-' }}</td>
            <td class="label">Tujuan</td>
            <td class="value">: {{ $destination ?: '-' }}</td>
        </tr>
    </table>

    <div class="section-title">Rincian Armada</div>
    <table class="items">
        <thead>
            <tr>
                <th class="center" style="width: 10mm;">No</th>
                <th>Unit / Kode</th>
                <th style="width: 40mm;">Nomor Polisi</th>
                <th class="num" style="width: 38mm;">Harga</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($vehicles as $index => $vehicle)
                <tr>
                    <td class="center">{{ $index + 1 }}</td>
                    <td>{{ $vehicle['name'] }} ({{ $vehicle['code'] }})</td>
                    <td>{{ $vehicle['plate_number'] ?: '-' }}</td>
                    <td class="num">Rp {{ number_format((int) $vehicle['price'], 0, ',', '.') }}</td>
                </tr>
            @empty
                <tr>
                    <td class="center" colspan="4">Tidak ada armada.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <table class="totals">
        <tr>
            <td class="label">Total Harga</td>
            <td class="value">Rp {{ number_format((int) $total_price, 0, ',', '.') }}</td>
        </tr>
        <tr>
            <td class="label">DP</td>
            <td class="value">Rp {{ number_format((int) $dp_amount, 0, ',', '.') }}</td>
        </tr>
        <tr class="grand">
            <td class="label">Sisa Pembayaran</td>
            <td class="value">Rp {{ number_format((int) $remaining_amount, 0, ',', '.') }}</td>
        </tr>
    </table>

    <div class="section-title">Fasilitas</div>
    @if ($facilities->isNotEmpty())
        <ul class="facilities">
            @foreach ($facilities as $facility)
                <li>{{ $facility['name'] }}</li>
            @endforeach
        </ul>
    @else
        <div>-</div>
    @endif

    <div class="note-box">
        <strong>Pembayaran</strong><br>
        @if ($company['bank_name'])
            Transfer ke {{ $company['bank_name'] }}
            @if ($company['bank_account_number']) &middot; No. Rek. {{ $company['bank_account_number'] }}@endif
            @if ($company['bank_account_name']) &middot; a.n. {{ $company['bank_account_name'] }}@endif
        @else
            Pembayaran dilakukan sesuai kesepakatan dengan marketing.
        @endif
        @if ($company['office_address'])
            <br>Kantor: {{ $company['office_address'] }}
        @endif
    </div>

    <table class="signature">
        <tr>
            <td></td>
            <td class="box">
                <div>Diterima oleh,</div>
                <div>Marketing</div>
                <div class="space"></div>
                <div class="name">{{ $received_by_name ?: '-' }}</div>
            </td>
        </tr>
    </table>

    @include('pdf.partials.footer', ['company' => $company])
</body>
</html>
