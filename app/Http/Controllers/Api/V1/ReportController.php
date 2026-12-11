<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingVehicle;
use App\Models\Schedule;
use App\Models\Vehicle;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReportController extends Controller
{
    private const TZ = 'Asia/Jakarta';

    public function vehicles(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'status' => ['nullable', Rule::in(['confirmed', 'cancelled'])],
            'include_bookings' => ['nullable', Rule::in([true, false, 1, 0, '1', '0', 'true', 'false'])],
            'vehicle_id' => ['nullable', 'integer', 'exists:vehicles,id'],
            'vehicle_type_id' => ['nullable', 'integer', 'exists:vehicle_types,id'],
        ]);

        [$from, $to] = $this->period($validated);
        $includeBookings = $request->boolean('include_bookings', true);
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();
        $daysInPeriod = (int) $from->diffInDays($to) + 1;

        $vehicles = Vehicle::query()
            ->with('vehicleType:id,name')
            ->when(
                $validated['vehicle_id'] ?? null,
                fn ($query, $id) => $query->where('id', $id),
                fn ($query) => $query->where('status', 'active'),
            )
            ->when($validated['vehicle_type_id'] ?? null, fn ($query, $id) => $query->where('vehicle_type_id', $id))
            ->orderBy('code')
            ->get();

        $bookings = Booking::query()
            ->with([
                'marketing:id,name',
                'vehicles.vehicle:id,vehicle_type_id',
                'facilities:id,name',
                'schedules:id,booking_id,vehicle_id,schedule_date,status',
            ])
            ->whereBetween('start_date', [$fromDate, $toDate])
            ->when($validated['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($validated['vehicle_id'] ?? null, fn ($query, $id) => $query
                ->whereHas('vehicles', fn ($query) => $query->where('vehicle_id', $id)))
            ->when($validated['vehicle_type_id'] ?? null, fn ($query, $id) => $query
                ->whereHas('vehicles.vehicle', fn ($query) => $query->where('vehicle_type_id', $id)))
            ->orderBy('start_date')
            ->orderBy('id')
            ->get();

        $confirmed = $bookings->where('status', 'confirmed');
        $cancelled = $bookings->where('status', 'cancelled');
        $confirmedIds = $confirmed->pluck('id')->all();

        $links = $bookings
            ->flatMap(fn (Booking $booking) => $booking->vehicles->map(
                fn (BookingVehicle $bookingVehicle) => ['booking' => $booking, 'booking_vehicle' => $bookingVehicle]
            ))
            ->groupBy(fn (array $link) => $link['booking_vehicle']->vehicle_id);

        $schedules = Schedule::query()
            ->where('status', 'booked')
            ->whereBetween('schedule_date', [$fromDate, $toDate])
            ->whereIn('vehicle_id', $vehicles->pluck('id'))
            ->get(['vehicle_id', 'schedule_date', 'driver_id', 'kondektur_id', 'booking_id']);

        $bookedDays = $this->distinctScheduleDates($schedules, fn ($row) => true);
        $driverDays = $this->distinctScheduleDates(
            $schedules->filter(fn ($row) => $row->driver_id !== null && in_array($row->booking_id, $confirmedIds, true)),
            fn ($row) => true,
        );
        $kondekturDays = $this->distinctScheduleDates(
            $schedules->filter(fn ($row) => $row->kondektur_id !== null && in_array($row->booking_id, $confirmedIds, true)),
            fn ($row) => true,
        );

        $rows = $vehicles->map(function (Vehicle $vehicle) use ($links, $bookedDays, $driverDays, $kondekturDays, $daysInPeriod, $includeBookings) {
            $vehicleLinks = $links->get($vehicle->id, collect());
            $confirmedLinks = $vehicleLinks->filter(fn (array $link) => $link['booking']->status === 'confirmed');

            $gross = (int) $confirmedLinks->sum(fn (array $link) => (int) $link['booking_vehicle']->price);
            $dp = (int) $confirmedLinks->sum(fn (array $link) => (int) $link['booking_vehicle']->dp_amount);
            $settlement = (int) $confirmedLinks->sum(fn (array $link) => (int) $link['booking_vehicle']->settlement_amount);
            $paid = $dp + $settlement;
            $bookedDayCount = (int) ($bookedDays[$vehicle->id] ?? 0);

            $row = [
                'vehicle' => [
                    'id' => $vehicle->id,
                    'code' => $vehicle->code,
                    'name' => $vehicle->name,
                    'plate_number' => $vehicle->plate_number,
                    'vehicle_type' => [
                        'id' => $vehicle->vehicleType?->id,
                        'name' => $vehicle->vehicleType?->name,
                    ],
                    'seat_capacity' => $vehicle->seat_capacity,
                ],
                'bookings' => $confirmedLinks->pluck('booking.id')->unique()->count(),
                'cancelled' => $vehicleLinks->filter(fn (array $link) => $link['booking']->status === 'cancelled')->pluck('booking.id')->unique()->count(),
                'booked_days' => $bookedDayCount,
                'utilization_pct' => $this->percentage($bookedDayCount, $daysInPeriod),
                'gross_booking_value' => $gross,
                'dp_amount' => $dp,
                'settlement_amount' => $settlement,
                'paid_amount' => $paid,
                'outstanding' => max($gross - $paid, 0),
                'driver_days' => (int) ($driverDays[$vehicle->id] ?? 0),
                'kondektur_days' => (int) ($kondekturDays[$vehicle->id] ?? 0),
            ];

            if ($includeBookings) {
                $row['bookings_detail'] = $vehicleLinks
                    ->map(fn (array $link) => $this->vehicleBookingDetail($link['booking'], $link['booking_vehicle'], $vehicle))
                    ->values()
                    ->all();
            }

            return $row;
        });

        return response()->json([
            'success' => true,
            'data' => [
                'period' => $this->periodPayload($from, $to),
                'totals' => [
                    'vehicles' => $vehicles->count(),
                    'bookings' => $confirmed->count(),
                    'cancelled' => $cancelled->count(),
                    'gross_booking_value' => (int) $rows->sum('gross_booking_value'),
                    'dp_amount' => (int) $rows->sum('dp_amount'),
                    'settlement_amount' => (int) $rows->sum('settlement_amount'),
                    'paid_amount' => (int) $rows->sum('paid_amount'),
                    'outstanding' => (int) $rows->sum('outstanding'),
                ],
                'rows' => $rows->values()->all(),
            ],
        ]);
    }

    public function marketing(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'status' => ['nullable', Rule::in(['confirmed', 'cancelled'])],
            'include_bookings' => ['nullable', Rule::in([true, false, 1, 0, '1', '0', 'true', 'false'])],
            'marketing_id' => ['nullable', 'integer', 'exists:crews,id'],
        ]);

        [$from, $to] = $this->period($validated);
        $includeBookings = $request->boolean('include_bookings', true);

        $bookings = Booking::query()
            ->with([
                'marketing:id,name',
                'vehicles.vehicle:id,code,name,plate_number',
                'facilities:id,name',
            ])
            ->whereBetween('start_date', [$from->toDateString(), $to->toDateString()])
            ->when($validated['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($validated['marketing_id'] ?? null, fn ($query, $id) => $query->where('marketing_id', $id))
            ->orderBy('start_date')
            ->orderBy('id')
            ->get();

        $confirmed = $bookings->where('status', 'confirmed');
        $cancelled = $bookings->where('status', 'cancelled');

        $rows = $bookings
            ->groupBy('marketing_id')
            ->map(function ($group) use ($includeBookings) {
                $marketing = $group->first()->marketing;
                $confirmedGroup = $group->where('status', 'confirmed');
                $gross = (int) $confirmedGroup->sum('total_price');
                $dp = (int) $confirmedGroup->sum('dp_amount');
                $settlement = (int) $confirmedGroup->sum('settlement_amount');
                $paid = $dp + $settlement;
                $uniqueCustomers = $confirmedGroup
                    ->map(fn (Booking $booking) => trim((string) $booking->customer_phone))
                    ->filter(fn (string $phone) => $phone !== '' && $phone !== '-')
                    ->unique()
                    ->count();

                $row = [
                    'marketing' => [
                        'id' => $marketing?->id,
                        'name' => $marketing?->name,
                    ],
                    'bookings' => $confirmedGroup->count(),
                    'cancelled' => $group->where('status', 'cancelled')->count(),
                    'gross_booking_value' => $gross,
                    'dp_amount' => $dp,
                    'settlement_amount' => $settlement,
                    'paid_amount' => $paid,
                    'outstanding' => $confirmedGroup->sum(fn (Booking $booking) => $this->remaining($booking)),
                    'average_booking_value' => $confirmedGroup->isEmpty() ? 0 : (int) round($gross / $confirmedGroup->count()),
                    'passengers' => (int) $confirmedGroup->sum('passenger_count'),
                    'unique_customers' => $uniqueCustomers,
                ];

                if ($includeBookings) {
                    $row['bookings_detail'] = $group
                        ->map(fn (Booking $booking) => $this->marketingBookingDetail($booking))
                        ->values()
                        ->all();
                }

                return $row;
            })
            ->sortBy(fn (array $row) => (string) $row['marketing']['name'])
            ->values();

        return response()->json([
            'success' => true,
            'data' => [
                'period' => $this->periodPayload($from, $to),
                'totals' => [
                    'bookings' => $confirmed->count(),
                    'cancelled' => $cancelled->count(),
                    'gross_booking_value' => (int) $confirmed->sum('total_price'),
                    'dp_amount' => (int) $confirmed->sum('dp_amount'),
                    'settlement_amount' => (int) $confirmed->sum('settlement_amount'),
                    'paid_amount' => (int) $confirmed->sum('dp_amount') + (int) $confirmed->sum('settlement_amount'),
                    'outstanding' => (int) $confirmed->sum(fn (Booking $booking) => $this->remaining($booking)),
                    'passengers' => (int) $confirmed->sum('passenger_count'),
                ],
                'rows' => $rows->all(),
            ],
        ]);
    }

    private function vehicleBookingDetail(Booking $booking, BookingVehicle $bookingVehicle, Vehicle $vehicle): array
    {
        $price = (int) $bookingVehicle->price;
        $paid = (int) $bookingVehicle->dp_amount + (int) $bookingVehicle->settlement_amount;

        return [
            'id' => $booking->id,
            'booking_code' => $booking->booking_code,
            'customer_name' => $booking->customer_name,
            'customer_phone' => $booking->customer_phone,
            'marketing' => [
                'id' => $booking->marketing?->id,
                'name' => $booking->marketing?->name,
            ],
            'start_date' => $booking->start_date->toDateString(),
            'end_date' => $booking->end_date->toDateString(),
            'destination' => $booking->destination,
            'pickup_point' => $booking->pickup_point,
            'status' => $booking->status,
            'price' => $price,
            'dp_amount' => (int) $bookingVehicle->dp_amount,
            'settlement_amount' => (int) $bookingVehicle->settlement_amount,
            'paid_amount' => $paid,
            'remaining_amount' => max($price - $paid, 0),
            'schedule_dates' => $booking->schedules
                ->filter(fn (Schedule $schedule) => $schedule->vehicle_id === $vehicle->id && $schedule->status === 'booked')
                ->pluck('schedule_date')
                ->map(fn (Carbon $date) => $date->toDateString())
                ->unique()
                ->sort()
                ->values()
                ->all(),
        ];
    }

    private function marketingBookingDetail(Booking $booking): array
    {
        $paid = (int) $booking->dp_amount + (int) $booking->settlement_amount;

        return [
            'id' => $booking->id,
            'booking_code' => $booking->booking_code,
            'customer_name' => $booking->customer_name,
            'customer_phone' => $booking->customer_phone,
            'start_date' => $booking->start_date->toDateString(),
            'end_date' => $booking->end_date->toDateString(),
            'destination' => $booking->destination,
            'pickup_point' => $booking->pickup_point,
            'status' => $booking->status,
            'total_price' => (int) $booking->total_price,
            'dp_amount' => (int) $booking->dp_amount,
            'settlement_amount' => (int) $booking->settlement_amount,
            'paid_amount' => $paid,
            'remaining_amount' => max((int) $booking->total_price - $paid, 0),
            'passenger_count' => (int) $booking->passenger_count,
            'vehicles' => $booking->vehicles->map(fn (BookingVehicle $bookingVehicle) => [
                'id' => $bookingVehicle->vehicle?->id,
                'code' => $bookingVehicle->vehicle?->code,
                'name' => $bookingVehicle->vehicle?->name,
                'plate_number' => $bookingVehicle->vehicle?->plate_number,
                'price' => (int) $bookingVehicle->price,
                'dp_amount' => (int) $bookingVehicle->dp_amount,
                'settlement_amount' => (int) $bookingVehicle->settlement_amount,
            ])->values()->all(),
            'facilities' => $booking->facilities
                ->map(fn ($facility) => ['id' => $facility->id, 'name' => $facility->name])
                ->values()
                ->all(),
        ];
    }

    private function distinctScheduleDates($schedules, callable $filter): array
    {
        return $schedules
            ->filter($filter)
            ->groupBy('vehicle_id')
            ->map(fn ($rows) => $rows->pluck('schedule_date')->map(fn (Carbon $date) => $date->toDateString())->unique()->count())
            ->all();
    }

    private function period(array $validated): array
    {
        $from = isset($validated['from'])
            ? Carbon::parse($validated['from'], self::TZ)->startOfDay()
            : Carbon::now(self::TZ)->startOfMonth()->startOfDay();
        $to = isset($validated['to'])
            ? Carbon::parse($validated['to'], self::TZ)->startOfDay()
            : Carbon::now(self::TZ)->endOfMonth()->startOfDay();

        if ($to->lt($from)) {
            throw ValidationException::withMessages([
                'to' => ['The to field must be a date after or equal to from.'],
            ]);
        }

        return [$from, $to];
    }

    private function periodPayload(Carbon $from, Carbon $to): array
    {
        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'date_basis' => 'start_date',
        ];
    }

    private function remaining(Booking $booking): int
    {
        $paid = (int) $booking->dp_amount + (int) $booking->settlement_amount;

        return max((int) $booking->total_price - $paid, 0);
    }

    private function percentage(int $numerator, int $denominator): float
    {
        return $denominator > 0 ? round($numerator / $denominator * 100, 2) : 0.0;
    }
}
