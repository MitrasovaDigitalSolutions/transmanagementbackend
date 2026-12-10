<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Schedule;
use App\Models\Vehicle;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AnalyticsController extends Controller
{
    private const TZ = 'Asia/Jakarta';

    public function overview(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'granularity' => ['nullable', Rule::in(['day', 'week', 'month'])],
            'date_basis' => ['nullable', Rule::in(['start_date', 'created_at'])],
            'marketing_id' => ['nullable', 'integer', 'exists:crews,id'],
            'vehicle_type_id' => ['nullable', 'integer', 'exists:vehicle_types,id'],
            'status' => ['nullable', Rule::in(['confirmed', 'cancelled'])],
        ]);

        $from = isset($validated['from'])
            ? Carbon::parse($validated['from'], self::TZ)->startOfDay()
            : Carbon::now(self::TZ)->startOfMonth();
        $to = isset($validated['to'])
            ? Carbon::parse($validated['to'], self::TZ)->startOfDay()
            : Carbon::now(self::TZ)->endOfMonth()->startOfDay();

        if ($to->lt($from)) {
            throw ValidationException::withMessages([
                'to' => ['The to field must be a date after or equal to from.'],
            ]);
        }

        $granularity = $validated['granularity'] ?? 'day';
        $dateBasis = $validated['date_basis'] ?? 'start_date';

        $bookings = Booking::query()
            ->with(['marketing:id,name', 'vehicles.vehicle.vehicleType:id,name', 'facilities:id,name'])
            ->when($dateBasis === 'start_date', fn ($query) => $query->whereBetween('start_date', [$from->toDateString(), $to->toDateString()]))
            ->when($dateBasis === 'created_at', fn ($query) => $query->whereBetween('created_at', [
                $from->copy()->startOfDay()->utc()->format('Y-m-d H:i:s'),
                $to->copy()->endOfDay()->utc()->format('Y-m-d H:i:s'),
            ]))
            ->when($validated['marketing_id'] ?? null, fn ($query, $id) => $query->where('marketing_id', $id))
            ->when($validated['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($validated['vehicle_type_id'] ?? null, fn ($query, $id) => $query
                ->whereHas('vehicles.vehicle', fn ($query) => $query->where('vehicle_type_id', $id)))
            ->orderBy('id')
            ->get();

        $confirmed = $bookings->where('status', 'confirmed');
        $cancelled = $bookings->where('status', 'cancelled');

        $daysInPeriod = (int) $from->diffInDays($to) + 1;

        $activeVehicles = Vehicle::query()
            ->with('vehicleType:id,name')
            ->where('status', 'active')
            ->when($validated['vehicle_type_id'] ?? null, fn ($query, $id) => $query->where('vehicle_type_id', $id))
            ->orderBy('code')
            ->get();

        $bookedSchedules = Schedule::query()
            ->where('status', 'booked')
            ->whereBetween('schedule_date', [$from->toDateString(), $to->toDateString()])
            ->whereIn('vehicle_id', $activeVehicles->pluck('id'))
            ->get(['vehicle_id', 'schedule_date']);

        $bookedDaysByVehicle = $bookedSchedules
            ->groupBy('vehicle_id')
            ->map(fn ($rows) => $rows->pluck('schedule_date')->map(fn ($date) => $date->toDateString())->unique()->count());

        $gross = (int) $confirmed->sum('total_price');
        $revenue = (int) $confirmed->sum('paid_amount');
        $outstanding = (int) $confirmed->sum('remaining_amount');
        $fleetDenominator = $activeVehicles->count() * $daysInPeriod;

        return response()->json([
            'success' => true,
            'data' => [
                'period' => [
                    'from' => $from->toDateString(),
                    'to' => $to->toDateString(),
                    'granularity' => $granularity,
                    'date_basis' => $dateBasis,
                ],
                'kpi' => [
                    'bookings_total' => $bookings->count(),
                    'bookings_confirmed' => $confirmed->count(),
                    'bookings_cancelled' => $cancelled->count(),
                    'gross_booking_value' => $gross,
                    'revenue' => $revenue,
                    'outstanding' => $outstanding,
                    'average_booking_value' => $confirmed->isEmpty() ? 0 : (int) round($gross / $confirmed->count()),
                    'passengers' => (int) $confirmed->sum('passenger_count'),
                    'fleet_utilization_pct' => $this->percentage($bookedDaysByVehicle->sum(), $fleetDenominator),
                ],
                'trend' => $this->trend($bookings, $from, $to, $granularity, $dateBasis),
                'marketing' => $this->marketing($bookings),
                'vehicle_types' => $this->vehicleTypes($confirmed),
                'vehicles' => $this->vehicles($activeVehicles, $confirmed, $bookedDaysByVehicle, $daysInPeriod),
                'payments' => $this->payments($confirmed),
                'destinations' => $this->destinations($confirmed),
                'facilities' => $this->facilities($confirmed),
            ],
        ]);
    }

    private function trend($bookings, Carbon $from, Carbon $to, string $granularity, string $dateBasis): array
    {
        $buckets = [];
        $cursor = $from->copy();
        while ($cursor->lte($to)) {
            $buckets[$this->bucketLabel($cursor, $granularity)] = [
                'period' => $this->bucketLabel($cursor, $granularity),
                'bookings' => 0,
                'cancelled' => 0,
                'gross_booking_value' => 0,
                'revenue' => 0,
                'outstanding' => 0,
            ];
            $cursor->addDay();
        }

        foreach ($bookings as $booking) {
            $date = $dateBasis === 'created_at'
                ? $booking->created_at->copy()->setTimezone(self::TZ)
                : $booking->start_date->copy();
            $key = $this->bucketLabel($date, $granularity);

            if (! isset($buckets[$key])) {
                continue;
            }

            if ($booking->status === 'cancelled') {
                $buckets[$key]['cancelled']++;

                continue;
            }

            $buckets[$key]['bookings']++;
            $buckets[$key]['gross_booking_value'] += (int) $booking->total_price;
            $buckets[$key]['revenue'] += $booking->paid_amount;
            $buckets[$key]['outstanding'] += $booking->remaining_amount;
        }

        return array_values($buckets);
    }

    private function marketing($bookings): array
    {
        $rows = [];

        foreach ($bookings as $booking) {
            $id = $booking->marketing_id;
            $rows[$id] ??= [
                'id' => $id,
                'name' => $booking->marketing?->name,
                'bookings' => 0,
                'cancelled' => 0,
                'gross_booking_value' => 0,
                'revenue' => 0,
                'outstanding' => 0,
                'avg_booking_value' => 0,
            ];

            $rows[$id]['bookings']++;

            if ($booking->status === 'cancelled') {
                $rows[$id]['cancelled']++;

                continue;
            }

            $rows[$id]['gross_booking_value'] += (int) $booking->total_price;
            $rows[$id]['revenue'] += $booking->paid_amount;
            $rows[$id]['outstanding'] += $booking->remaining_amount;
        }

        foreach ($rows as &$row) {
            $confirmedCount = $row['bookings'] - $row['cancelled'];
            $row['avg_booking_value'] = $confirmedCount > 0 ? (int) round($row['gross_booking_value'] / $confirmedCount) : 0;
        }
        unset($row);

        return array_values($rows);
    }

    private function vehicleTypes($confirmed): array
    {
        $rows = [];

        foreach ($confirmed as $booking) {
            $vehicleTotal = (int) $booking->vehicles->sum('price') ?: (int) $booking->total_price;

            foreach ($booking->vehicles as $bookingVehicle) {
                $type = $bookingVehicle->vehicle?->vehicleType;

                if ($type === null) {
                    continue;
                }

                $rows[$type->id] ??= [
                    'id' => $type->id,
                    'name' => $type->name,
                    'bookings' => 0,
                    'gross_booking_value' => 0,
                    'revenue' => 0,
                    '_booking_ids' => [],
                ];

                $rows[$type->id]['_booking_ids'][$booking->id] = true;
                $rows[$type->id]['gross_booking_value'] += (int) $bookingVehicle->price;
                $rows[$type->id]['revenue'] += $vehicleTotal > 0
                    ? (int) round($booking->paid_amount * $bookingVehicle->price / $vehicleTotal)
                    : 0;
            }
        }

        return array_values(array_map(function (array $row) {
            $row['bookings'] = count($row['_booking_ids']);
            unset($row['_booking_ids']);

            return $row;
        }, $rows));
    }

    private function vehicles($activeVehicles, $confirmed, $bookedDaysByVehicle, int $daysInPeriod): array
    {
        $bookingVehicles = $confirmed->flatMap(fn (Booking $booking) => $booking->vehicles->map(fn ($bookingVehicle) => [
            'booking_id' => $booking->id,
            'vehicle_id' => $bookingVehicle->vehicle_id,
            'price' => (int) $bookingVehicle->price,
        ]));

        return $activeVehicles->map(function (Vehicle $vehicle) use ($bookingVehicles, $bookedDaysByVehicle, $daysInPeriod) {
            $rows = $bookingVehicles->where('vehicle_id', $vehicle->id);
            $bookedDays = (int) ($bookedDaysByVehicle[$vehicle->id] ?? 0);

            return [
                'id' => $vehicle->id,
                'code' => $vehicle->code,
                'name' => $vehicle->name,
                'vehicle_type' => $vehicle->vehicleType?->name,
                'bookings' => $rows->pluck('booking_id')->unique()->count(),
                'gross_booking_value' => (int) $rows->sum('price'),
                'booked_days' => $bookedDays,
                'utilization_pct' => $this->percentage($bookedDays, $daysInPeriod),
            ];
        })->values()->all();
    }

    private function payments($confirmed): array
    {
        $rows = [];

        foreach (['unpaid', 'dp_paid', 'paid'] as $status) {
            $rows[$status] = [
                'status' => $status,
                'count' => 0,
                'paid_amount' => 0,
                'outstanding' => 0,
            ];
        }

        foreach ($confirmed as $booking) {
            $status = $booking->payment_status;
            $rows[$status]['count']++;
            $rows[$status]['paid_amount'] += $booking->paid_amount;
            $rows[$status]['outstanding'] += $booking->remaining_amount;
        }

        return array_values($rows);
    }

    private function destinations($confirmed): array
    {
        $rows = [];

        foreach ($confirmed as $booking) {
            $destination = trim((string) $booking->destination);

            if ($destination === '') {
                continue;
            }

            $rows[$destination] ??= [
                'destination' => $destination,
                'bookings' => 0,
                'gross_booking_value' => 0,
                'revenue' => 0,
            ];

            $rows[$destination]['bookings']++;
            $rows[$destination]['gross_booking_value'] += (int) $booking->total_price;
            $rows[$destination]['revenue'] += $booking->paid_amount;
        }

        return array_values($rows);
    }

    private function facilities($confirmed): array
    {
        $rows = [];

        foreach ($confirmed as $booking) {
            foreach ($booking->facilities as $facility) {
                $rows[$facility->id] ??= [
                    'id' => $facility->id,
                    'name' => $facility->name,
                    'bookings' => 0,
                ];
                $rows[$facility->id]['bookings']++;
            }
        }

        return array_values($rows);
    }

    private function bucketLabel(Carbon $date, string $granularity): string
    {
        return match ($granularity) {
            'week' => $date->format('o-\WW'),
            'month' => $date->format('Y-m'),
            default => $date->format('Y-m-d'),
        };
    }

    private function percentage(int $numerator, int $denominator): float
    {
        return $denominator > 0 ? round($numerator / $denominator * 100, 2) : 0.0;
    }
}
