<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingVehicle;
use App\Models\CompanySetting;
use App\Models\Crew;
use App\Models\Facility;
use App\Models\Schedule;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BookingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['confirmed', 'cancelled'])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:100'],
            'vehicle_id' => ['nullable', 'integer', 'exists:vehicles,id'],
            'marketing_id' => ['nullable', 'integer', 'exists:crews,id'],
            'sort' => ['nullable', Rule::in(['start_date', 'created_at'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);

        $perPage = max(1, min((int) $request->input('per_page', 20), 100));
        $sort = $validated['sort'] ?? 'start_date';
        $direction = $validated['direction'] ?? 'desc';

        $bookings = Booking::query()
            ->with(['marketing', 'vehicles.vehicle', 'vehicles.driver', 'vehicles.kondektur', 'schedules', 'facilities'])
            ->when($validated['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($validated['from'] ?? null, fn ($query, $from) => $query->whereDate('start_date', '>=', $from))
            ->when($validated['to'] ?? null, fn ($query, $to) => $query->whereDate('end_date', '<=', $to))
            ->when($validated['q'] ?? null, function ($query, string $q) {
                $query->where(function ($query) use ($q) {
                    $query->whereLike('customer_name', "%{$q}%", caseSensitive: false)
                        ->orWhereLike('customer_phone', "%{$q}%", caseSensitive: false);
                });
            })
            ->when($validated['vehicle_id'] ?? null, fn ($query, $vehicleId) => $query
                ->whereHas('vehicles', fn ($query) => $query->where('vehicle_id', $vehicleId)))
            ->when($validated['marketing_id'] ?? null, fn ($query, $marketingId) => $query->where('marketing_id', $marketingId))
            ->orderBy($sort, $direction)
            ->orderBy('id', $direction)
            ->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => collect($bookings->items())
                ->map(fn (Booking $booking) => $this->format($booking))
                ->values(),
            'meta' => [
                'current_page' => $bookings->currentPage(),
                'last_page' => $bookings->lastPage(),
                'per_page' => $bookings->perPage(),
                'total' => $bookings->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_name' => ['required', 'string', 'max:100'],
            'customer_phone' => ['required', 'string', 'max:30'],
            'customer_email' => ['nullable', 'email', 'max:100'],
            'customer_address' => ['nullable', 'string'],
            'marketing_id' => ['required', 'integer', Rule::exists('crews', 'id')->where('status', 'active')],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'departure_time' => ['nullable', 'date_format:H:i'],
            'destination' => ['nullable', 'string', 'max:150'],
            'pickup_point' => ['nullable', 'string', 'max:150'],
            'passenger_count' => ['nullable', 'integer', 'min:1'],
            'notes' => ['nullable', 'string'],
            'vehicles' => ['required', 'array', 'min:1'],
            'vehicles.*.vehicle_id' => ['required', 'integer', 'distinct', Rule::exists('vehicles', 'id')->where('status', 'active')],
            'vehicles.*.price' => ['required', 'integer', 'min:0'],
            'vehicles.*.dp_amount' => ['nullable', 'integer', 'min:0'],
            'vehicles.*.driver_id' => ['nullable', 'integer', 'exists:crews,id'],
            'vehicles.*.kondektur_id' => ['nullable', 'integer', 'exists:crews,id'],
            'facility_ids' => ['nullable', 'array'],
            'facility_ids.*' => ['integer', 'distinct', Rule::exists('facilities', 'id')->where('is_active', true)],
        ]);

        $this->validateVehicles($validated['vehicles']);

        $totalPrice = array_sum(array_map(fn (array $item) => (int) $item['price'], $validated['vehicles']));
        $dpAmount = array_sum(array_map(fn (array $item) => (int) ($item['dp_amount'] ?? 0), $validated['vehicles']));

        $start = Carbon::parse($validated['start_date']);
        $end = Carbon::parse($validated['end_date']);

        $booking = DB::transaction(function () use ($request, $validated, $start, $end, $totalPrice, $dpAmount) {
            $booking = Booking::create([
                'customer_name' => $validated['customer_name'],
                'customer_phone' => $validated['customer_phone'],
                'customer_email' => $validated['customer_email'] ?? null,
                'customer_address' => $validated['customer_address'] ?? null,
                'marketing_id' => $validated['marketing_id'],
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
                'departure_time' => $validated['departure_time'] ?? null,
                'destination' => $validated['destination'] ?? null,
                'pickup_point' => $validated['pickup_point'] ?? null,
                'passenger_count' => $validated['passenger_count'] ?? null,
                'total_price' => $totalPrice,
                'dp_amount' => $dpAmount,
                'status' => 'confirmed',
                'notes' => $validated['notes'] ?? null,
                'created_by' => $request->user()->id,
            ]);

            $booking->update([
                'booking_code' => 'BK-'.$start->format('Ymd').'-'.str_pad((string) $booking->id, 4, '0', STR_PAD_LEFT),
            ]);

            $booking->facilities()->sync($validated['facility_ids'] ?? []);

            $crewByDate = [];

            foreach ($validated['vehicles'] as $item) {
                $bookingVehicle = $booking->vehicles()->create([
                    'vehicle_id' => $item['vehicle_id'],
                    'driver_id' => $item['driver_id'] ?? null,
                    'kondektur_id' => $item['kondektur_id'] ?? null,
                    'price' => (int) $item['price'],
                    'dp_amount' => (int) ($item['dp_amount'] ?? 0),
                ]);

                $crewIds = array_values(array_filter([$bookingVehicle->driver_id, $bookingVehicle->kondektur_id]));

                foreach (CarbonPeriod::create($start, $end) as $date) {
                    $dateString = $date->toDateString();

                    $schedule = Schedule::query()
                        ->where('vehicle_id', $bookingVehicle->vehicle_id)
                        ->whereDate('schedule_date', $dateString)
                        ->first();

                    if ($schedule && ($schedule->booking_id !== null || $schedule->status !== 'ready')) {
                        throw ValidationException::withMessages([
                            'vehicles' => "Kendaraan sudah terpakai pada tanggal {$dateString}.",
                        ]);
                    }

                    foreach ($crewIds as $crewId) {
                        if (isset($crewByDate[$dateString][$crewId])) {
                            throw ValidationException::withMessages([
                                'vehicles' => "Crew yang sama tidak boleh ditugaskan ke lebih dari satu kendaraan pada tanggal {$dateString}.",
                            ]);
                        }
                    }

                    if ($crewIds) {
                        $conflict = Schedule::query()
                            ->where('vehicle_id', '!=', $bookingVehicle->vehicle_id)
                            ->whereDate('schedule_date', $dateString)
                            ->where(function ($query) use ($crewIds) {
                                $query->whereIn('driver_id', $crewIds)
                                    ->orWhereIn('kondektur_id', $crewIds);
                            })
                            ->exists();

                        if ($conflict) {
                            throw ValidationException::withMessages([
                                'vehicles' => "Crew sudah bertugas di kendaraan lain pada tanggal {$dateString}.",
                            ]);
                        }
                    }

                    foreach ($crewIds as $crewId) {
                        $crewByDate[$dateString][$crewId] = true;
                    }

                    $attributes = [
                        'booking_id' => $booking->id,
                        'booking_vehicle_id' => $bookingVehicle->id,
                        'status' => 'booked',
                        'departure_time' => $validated['departure_time'] ?? null,
                        'destination' => $validated['destination'] ?? null,
                        'driver_id' => $bookingVehicle->driver_id,
                        'kondektur_id' => $bookingVehicle->kondektur_id,
                        'notes' => $validated['notes'] ?? null,
                    ];

                    if ($schedule) {
                        $schedule->update($attributes);
                    } else {
                        Schedule::create($attributes + [
                            'vehicle_id' => $bookingVehicle->vehicle_id,
                            'schedule_date' => $dateString,
                        ]);
                    }
                }
            }

            return $booking;
        }, 3);

        return response()->json([
            'success' => true,
            'message' => 'Booking berhasil dibuat.',
            'data' => $this->format($booking),
        ], 201);
    }

    public function show(Booking $booking): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->format($booking),
        ]);
    }

    public function kwitansi(Booking $booking): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->kwitansiData($booking),
        ]);
    }

    public function kwitansiPdf(Booking $booking)
    {
        $data = $this->kwitansiData($booking);
        $setting = CompanySetting::current();
        $data['logo_data_uri'] = $setting->logoDataUri();
        $data['admin_signature_data_uri'] = $setting->adminSignatureDataUri();

        $filename = 'kwitansi-'.preg_replace('/[^A-Za-z0-9._-]+/', '-', $booking->booking_code ?: (string) $booking->id).'.pdf';

        return Pdf::loadView('pdf.kwitansi', $data)->download($filename);
    }

    public function settle(Booking $booking): JsonResponse
    {
        if ($booking->status === 'cancelled') {
            return response()->json([
                'success' => false,
                'message' => 'Booking sudah dibatalkan.',
            ], 422);
        }

        if ((int) $booking->total_price <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'Harga armada belum diisi.',
            ], 422);
        }

        if ($booking->payment_status === 'paid') {
            return response()->json([
                'success' => true,
                'message' => 'Booking sudah lunas.',
                'data' => $this->format($booking),
            ]);
        }

        DB::transaction(function () use ($booking) {
            foreach ($booking->vehicles as $bookingVehicle) {
                $bookingVehicle->update([
                    'settlement_amount' => max((int) $bookingVehicle->price - (int) $bookingVehicle->dp_amount, 0),
                ]);
            }

            $booking->update([
                'settlement_amount' => (int) $booking->vehicles()->sum('settlement_amount'),
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => 'Booking berhasil dilunasi.',
            'data' => $this->format($booking->fresh()),
        ]);
    }

    public function bulkSettle(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'booking_ids' => ['required', 'array', 'min:1', 'max:100'],
            'booking_ids.*' => ['integer', 'distinct', 'exists:bookings,id'],
        ]);

        $bookings = Booking::query()
            ->with('vehicles')
            ->whereIn('id', $validated['booking_ids'])
            ->get();

        $settled = 0;
        $alreadyPaid = 0;

        DB::transaction(function () use ($bookings, &$settled, &$alreadyPaid) {
            foreach ($bookings as $booking) {
                if ($booking->status === 'cancelled') {
                    throw ValidationException::withMessages([
                        'booking_ids' => "Booking {$booking->booking_code} sudah dibatalkan.",
                    ]);
                }

                if ((int) $booking->total_price <= 0) {
                    throw ValidationException::withMessages([
                        'booking_ids' => "Harga armada booking {$booking->booking_code} belum diisi.",
                    ]);
                }

                if ($booking->payment_status === 'paid') {
                    $alreadyPaid++;

                    continue;
                }

                foreach ($booking->vehicles as $bookingVehicle) {
                    $bookingVehicle->update([
                        'settlement_amount' => max((int) $bookingVehicle->price - (int) $bookingVehicle->dp_amount, 0),
                    ]);
                }

                $booking->update([
                    'settlement_amount' => (int) $booking->vehicles()->sum('settlement_amount'),
                ]);
                $settled++;
            }
        });

        return response()->json([
            'success' => true,
            'message' => $settled > 0
                ? "{$settled} booking berhasil dilunasi."
                : 'Semua booking sudah lunas.',
            'data' => $bookings->map(fn (Booking $booking) => [
                'id' => $booking->id,
                'booking_code' => $booking->booking_code,
                'payment_status' => $booking->fresh()->payment_status,
            ])->values(),
            'meta' => [
                'settled' => $settled,
                'already_paid' => $alreadyPaid,
            ],
        ]);
    }

    public function update(Request $request, Booking $booking): JsonResponse
    {
        if ($booking->status === 'cancelled') {
            return response()->json([
                'success' => false,
                'message' => 'Booking sudah dibatalkan.',
            ], 422);
        }

        $validated = $request->validate([
            'customer_name' => ['sometimes', 'required', 'string', 'max:100'],
            'customer_phone' => ['sometimes', 'required', 'string', 'max:30'],
            'customer_email' => ['sometimes', 'nullable', 'email', 'max:100'],
            'customer_address' => ['sometimes', 'nullable', 'string'],
            'marketing_id' => ['sometimes', 'required', 'integer', Rule::exists('crews', 'id')->where('status', 'active')],
            'start_date' => ['sometimes', 'required', 'date'],
            'end_date' => ['sometimes', 'required', 'date'],
            'departure_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'destination' => ['sometimes', 'nullable', 'string', 'max:150'],
            'pickup_point' => ['sometimes', 'nullable', 'string', 'max:150'],
            'passenger_count' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'notes' => ['sometimes', 'nullable', 'string'],
            'vehicles' => ['sometimes', 'required', 'array', 'min:1'],
            'vehicles.*.vehicle_id' => ['required', 'integer', 'distinct', Rule::exists('vehicles', 'id')->where('status', 'active')],
            'vehicles.*.price' => ['required', 'integer', 'min:0'],
            'vehicles.*.dp_amount' => ['nullable', 'integer', 'min:0'],
            'vehicles.*.driver_id' => ['nullable', 'integer', 'exists:crews,id'],
            'vehicles.*.kondektur_id' => ['nullable', 'integer', 'exists:crews,id'],
            'facility_ids' => ['nullable', 'array'],
            'facility_ids.*' => ['integer', 'distinct', Rule::exists('facilities', 'id')->where('is_active', true)],
        ]);

        $start = Carbon::parse($validated['start_date'] ?? $booking->start_date);
        $end = Carbon::parse($validated['end_date'] ?? $booking->end_date);

        if ($end->lt($start)) {
            throw ValidationException::withMessages([
                'end_date' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.',
            ]);
        }

        $vehiclesProvided = array_key_exists('vehicles', $validated);

        $currentDpByVehicle = $booking->vehicles
            ->mapWithKeys(fn (BookingVehicle $bookingVehicle) => [(string) $bookingVehicle->vehicle_id => (int) $bookingVehicle->dp_amount]);

        $effectiveVehicles = $vehiclesProvided
            ? array_map(function (array $item) use ($currentDpByVehicle) {
                $item['dp_amount'] = array_key_exists('dp_amount', $item)
                    ? (int) ($item['dp_amount'] ?? 0)
                    : (int) ($currentDpByVehicle[(string) $item['vehicle_id']] ?? 0);

                return $item;
            }, $validated['vehicles'])
            : $booking->vehicles->map(fn (BookingVehicle $bookingVehicle) => [
                'vehicle_id' => $bookingVehicle->vehicle_id,
                'driver_id' => $bookingVehicle->driver_id,
                'kondektur_id' => $bookingVehicle->kondektur_id,
                'price' => $bookingVehicle->price,
                'dp_amount' => (int) $bookingVehicle->dp_amount,
            ])->all();

        if ($vehiclesProvided) {
            $this->validateVehicles($effectiveVehicles);
        }

        $totalPrice = $vehiclesProvided
            ? array_sum(array_map(fn (array $item) => (int) $item['price'], $effectiveVehicles))
            : (int) $booking->total_price;
        $dpAmount = $vehiclesProvided
            ? array_sum(array_map(fn (array $item) => (int) $item['dp_amount'], $effectiveVehicles))
            : (int) $booking->dp_amount;

        $normalize = fn (array $item) => [
            'vehicle_id' => (int) $item['vehicle_id'],
            'driver_id' => isset($item['driver_id']) ? (int) $item['driver_id'] : null,
            'kondektur_id' => isset($item['kondektur_id']) ? (int) $item['kondektur_id'] : null,
        ];

        $currentVehicles = $booking->vehicles
            ->map(fn (BookingVehicle $bookingVehicle) => $normalize([
                'vehicle_id' => $bookingVehicle->vehicle_id,
                'driver_id' => $bookingVehicle->driver_id,
                'kondektur_id' => $bookingVehicle->kondektur_id,
            ]))
            ->sortBy('vehicle_id')
            ->values()
            ->all();

        $requestedVehicles = collect($effectiveVehicles)
            ->map(fn (array $item) => $normalize($item))
            ->sortBy('vehicle_id')
            ->values()
            ->all();

        $datesChanged = $start->toDateString() !== $booking->start_date->toDateString()
            || $end->toDateString() !== $booking->end_date->toDateString();
        $vehiclesChanged = $requestedVehicles !== $currentVehicles;
        $rebuild = $datesChanged || $vehiclesChanged;

        $departureTime = array_key_exists('departure_time', $validated)
            ? $validated['departure_time']
            : ($booking->departure_time ? Carbon::parse($booking->departure_time)->format('H:i') : null);
        $destination = array_key_exists('destination', $validated) ? $validated['destination'] : $booking->destination;
        $notes = array_key_exists('notes', $validated) ? $validated['notes'] : $booking->notes;

        DB::transaction(function () use ($booking, $validated, $start, $end, $dpAmount, $totalPrice, $vehiclesProvided, $effectiveVehicles, $rebuild, $departureTime, $destination, $notes) {
            if (array_key_exists('facility_ids', $validated)) {
                $booking->facilities()->sync($validated['facility_ids'] ?? []);
            }

            $data = $validated;
            unset($data['vehicles'], $data['facility_ids']);
            $data['start_date'] = $start->toDateString();
            $data['end_date'] = $end->toDateString();

            if ($vehiclesProvided) {
                $data['total_price'] = $totalPrice;
                $data['dp_amount'] = $dpAmount;
            }

            if (! $rebuild) {
                if ($vehiclesProvided) {
                    foreach ($effectiveVehicles as $item) {
                        $booking->vehicles()
                            ->where('vehicle_id', (int) $item['vehicle_id'])
                            ->update([
                                'price' => (int) $item['price'],
                                'dp_amount' => (int) $item['dp_amount'],
                            ]);
                    }
                }

                $booking->update($data);

                $scheduleData = array_intersect_key($data, array_flip(['departure_time', 'destination', 'notes']));

                if ($scheduleData) {
                    $booking->schedules()->update($scheduleData);
                }

                return;
            }

            $booking->schedules()->delete();
            $booking->update($data);

            $existingVehicles = $booking->vehicles()->get()
                ->keyBy(fn (BookingVehicle $bookingVehicle) => (string) $bookingVehicle->vehicle_id);
            $desiredVehicleIds = [];

            foreach ($effectiveVehicles as $item) {
                $vehicleId = (int) $item['vehicle_id'];
                $desiredVehicleIds[] = $vehicleId;

                $crew = [
                    'driver_id' => isset($item['driver_id']) ? (int) $item['driver_id'] : null,
                    'kondektur_id' => isset($item['kondektur_id']) ? (int) $item['kondektur_id'] : null,
                    'price' => (int) $item['price'],
                    'dp_amount' => (int) $item['dp_amount'],
                ];

                if ($existingVehicles->has((string) $vehicleId)) {
                    $existingVehicles->get((string) $vehicleId)->update($crew);
                } else {
                    $booking->vehicles()->create($crew + ['vehicle_id' => $vehicleId]);
                }
            }

            foreach ($existingVehicles as $bookingVehicle) {
                if (! in_array((int) $bookingVehicle->vehicle_id, $desiredVehicleIds, true)) {
                    $bookingVehicle->delete();
                }
            }

            $booking->update([
                'settlement_amount' => (int) $booking->vehicles()->sum('settlement_amount'),
            ]);

            $bookingVehicles = $booking->vehicles()->get()
                ->keyBy(fn (BookingVehicle $bookingVehicle) => (string) $bookingVehicle->vehicle_id);
            $crewByDate = [];

            foreach ($effectiveVehicles as $item) {
                $bookingVehicle = $bookingVehicles->get((string) $item['vehicle_id']);
                $crewIds = array_values(array_filter([$bookingVehicle->driver_id, $bookingVehicle->kondektur_id]));

                foreach (CarbonPeriod::create($start, $end) as $date) {
                    $dateString = $date->toDateString();

                    $schedule = Schedule::query()
                        ->where('vehicle_id', $bookingVehicle->vehicle_id)
                        ->whereDate('schedule_date', $dateString)
                        ->first();

                    if ($schedule && ($schedule->booking_id !== null || $schedule->status !== 'ready')) {
                        throw ValidationException::withMessages([
                            'vehicles' => "Kendaraan sudah terpakai pada tanggal {$dateString}.",
                        ]);
                    }

                    foreach ($crewIds as $crewId) {
                        if (isset($crewByDate[$dateString][$crewId])) {
                            throw ValidationException::withMessages([
                                'vehicles' => "Crew yang sama tidak boleh ditugaskan ke lebih dari satu kendaraan pada tanggal {$dateString}.",
                            ]);
                        }
                    }

                    if ($crewIds) {
                        $conflict = Schedule::query()
                            ->where('vehicle_id', '!=', $bookingVehicle->vehicle_id)
                            ->whereDate('schedule_date', $dateString)
                            ->where(function ($query) use ($crewIds) {
                                $query->whereIn('driver_id', $crewIds)
                                    ->orWhereIn('kondektur_id', $crewIds);
                            })
                            ->exists();

                        if ($conflict) {
                            throw ValidationException::withMessages([
                                'vehicles' => "Crew sudah bertugas di kendaraan lain pada tanggal {$dateString}.",
                            ]);
                        }
                    }

                    foreach ($crewIds as $crewId) {
                        $crewByDate[$dateString][$crewId] = true;
                    }

                    $attributes = [
                        'booking_id' => $booking->id,
                        'booking_vehicle_id' => $bookingVehicle->id,
                        'status' => 'booked',
                        'departure_time' => $departureTime,
                        'destination' => $destination,
                        'driver_id' => $bookingVehicle->driver_id,
                        'kondektur_id' => $bookingVehicle->kondektur_id,
                        'notes' => $notes,
                    ];

                    if ($schedule) {
                        $schedule->update($attributes);
                    } else {
                        Schedule::create($attributes + [
                            'vehicle_id' => $bookingVehicle->vehicle_id,
                            'schedule_date' => $dateString,
                        ]);
                    }
                }
            }
        }, 3);

        return response()->json([
            'success' => true,
            'message' => 'Booking berhasil diperbarui.',
            'data' => $this->format($booking->fresh()),
        ]);
    }

    public function destroy(Booking $booking): JsonResponse
    {
        if ($booking->status === 'cancelled') {
            return response()->json([
                'success' => false,
                'message' => 'Booking sudah dibatalkan.',
            ], 422);
        }

        DB::transaction(function () use ($booking) {
            $booking->schedules()->delete();
            $booking->update(['status' => 'cancelled']);
        });

        return response()->json([
            'success' => true,
            'message' => 'Booking berhasil dibatalkan.',
        ]);
    }

    private function kwitansiData(Booking $booking): array
    {
        $booking->load(['marketing', 'vehicles.vehicle', 'facilities']);

        $company = CompanySetting::current();

        return [
            'company' => [
                'name' => $company->name,
                'tagline' => $company->tagline,
                'logo_url' => $company->logo_url,
                'office_address' => $company->office_address,
                'bank_name' => $company->bank_name,
                'bank_account_number' => $company->bank_account_number,
                'bank_account_name' => $company->bank_account_name,
            ],
            'admin' => [
                'name' => $company->admin_name,
                'signature_url' => $company->admin_signature_url,
            ],
            'booking_code' => $booking->booking_code,
            'customer_name' => $booking->customer_name,
            'customer_phone' => $booking->customer_phone,
            'customer_email' => $booking->customer_email,
            'customer_address' => $booking->customer_address,
            'marketing' => $booking->marketing ? [
                'id' => $booking->marketing->id,
                'name' => $booking->marketing->name,
            ] : null,
            'start_date' => $booking->start_date?->format('Y-m-d'),
            'end_date' => $booking->end_date?->format('Y-m-d'),
            'departure_time' => $booking->departure_time ? Carbon::parse($booking->departure_time)->format('H:i') : null,
            'destination' => $booking->destination,
            'pickup_point' => $booking->pickup_point,
            'passenger_count' => $booking->passenger_count,
            'vehicles' => $booking->vehicles->map(fn (BookingVehicle $bookingVehicle) => [
                'id' => $bookingVehicle->id,
                'code' => $bookingVehicle->vehicle->code,
                'name' => $bookingVehicle->vehicle->name,
                'plate_number' => $bookingVehicle->vehicle->plate_number,
                'price' => $bookingVehicle->price,
                'dp_amount' => (int) $bookingVehicle->dp_amount,
                'settlement_amount' => (int) $bookingVehicle->settlement_amount,
            ])->values(),
            'facilities' => $booking->facilities->sortBy('name')->values()
                ->map(fn (Facility $facility) => [
                    'id' => $facility->id,
                    'name' => $facility->name,
                ])->values(),
            'total_price' => $booking->total_price,
            'dp_amount' => $booking->dp_amount,
            'settlement_amount' => (int) $booking->settlement_amount,
            'paid_amount' => $booking->paid_amount,
            'remaining_amount' => $booking->remaining_amount,
            'payment_status' => $booking->payment_status,
            'received_by_name' => $company->admin_name ?: null,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    private function validateVehicles(array $vehicles): void
    {
        $errors = [];

        foreach ($vehicles as $index => $item) {
            $driverId = $item['driver_id'] ?? null;
            $kondekturId = $item['kondektur_id'] ?? null;

            if ($driverId !== null) {
                $driver = Crew::find($driverId);

                if (! $driver || $driver->status !== 'active') {
                    $errors["vehicles.{$index}.driver_id"] = 'Driver yang dipilih harus aktif.';
                }
            }

            if ($kondekturId !== null) {
                $kondektur = Crew::find($kondekturId);

                if (! $kondektur || $kondektur->status !== 'active') {
                    $errors["vehicles.{$index}.kondektur_id"] = 'Kondektur yang dipilih harus aktif.';
                }
            }

            if ($driverId !== null && $kondekturId !== null && (int) $driverId === (int) $kondekturId) {
                $errors["vehicles.{$index}.kondektur_id"] = 'Driver dan kondektur tidak boleh orang yang sama.';
            }

            if ((int) ($item['dp_amount'] ?? 0) > (int) $item['price']) {
                $errors["vehicles.{$index}.dp_amount"] = 'DP tidak boleh lebih besar dari harga armada.';
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function format(Booking $booking): array
    {
        $booking->load(['marketing', 'vehicles.vehicle.thumbnail', 'vehicles.driver', 'vehicles.kondektur', 'schedules', 'facilities']);

        return [
            'id' => $booking->id,
            'booking_code' => $booking->booking_code,
            'customer_name' => $booking->customer_name,
            'customer_phone' => $booking->customer_phone,
            'customer_email' => $booking->customer_email,
            'customer_address' => $booking->customer_address,
            'marketing' => $booking->marketing ? [
                'id' => $booking->marketing->id,
                'name' => $booking->marketing->name,
            ] : null,
            'start_date' => $booking->start_date?->format('Y-m-d'),
            'end_date' => $booking->end_date?->format('Y-m-d'),
            'departure_time' => $booking->departure_time ? Carbon::parse($booking->departure_time)->format('H:i') : null,
            'destination' => $booking->destination,
            'pickup_point' => $booking->pickup_point,
            'passenger_count' => $booking->passenger_count,
            'total_price' => $booking->total_price,
            'dp_amount' => $booking->dp_amount,
            'settlement_amount' => (int) $booking->settlement_amount,
            'paid_amount' => $booking->paid_amount,
            'remaining_amount' => $booking->remaining_amount,
            'payment_status' => $booking->payment_status,
            'status' => $booking->status,
            'notes' => $booking->notes,
            'vehicles' => $booking->vehicles->map(fn (BookingVehicle $bookingVehicle) => [
                'id' => $bookingVehicle->id,
                'vehicle' => [
                    'id' => $bookingVehicle->vehicle->id,
                    'code' => $bookingVehicle->vehicle->code,
                    'name' => $bookingVehicle->vehicle->name,
                    'plate_number' => $bookingVehicle->vehicle->plate_number,
                    'thumbnail_url' => $bookingVehicle->vehicle->thumbnail_url,
                ],
                'driver' => $bookingVehicle->driver ? [
                    'id' => $bookingVehicle->driver->id,
                    'name' => $bookingVehicle->driver->name,
                ] : null,
                'kondektur' => $bookingVehicle->kondektur ? [
                    'id' => $bookingVehicle->kondektur->id,
                    'name' => $bookingVehicle->kondektur->name,
                ] : null,
                'price' => $bookingVehicle->price,
                'dp_amount' => (int) $bookingVehicle->dp_amount,
                'settlement_amount' => (int) $bookingVehicle->settlement_amount,
            ])->values(),
            'facilities' => $booking->facilities->sortBy('name')->values()
                ->map(fn (Facility $facility) => [
                    'id' => $facility->id,
                    'name' => $facility->name,
                ])->values(),
            'schedules' => $booking->schedules->map(fn (Schedule $schedule) => [
                'id' => $schedule->id,
                'schedule_date' => $schedule->schedule_date?->format('Y-m-d'),
                'status' => $schedule->status,
            ])->values(),
        ];
    }
}
