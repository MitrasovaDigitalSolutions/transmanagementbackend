<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CompanySetting;
use App\Models\Crew;
use App\Models\Facility;
use App\Models\Schedule;
use App\Models\Vehicle;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ScheduleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'vehicle_id' => ['nullable', 'integer', 'exists:vehicles,id'],
            'status' => ['nullable', Rule::in(['ready', 'in_use', 'maintenance', 'off', 'booked'])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $perPage = max(1, min((int) $request->input('per_page', 20), 100));

        $schedules = Schedule::query()
            ->with(['vehicle.vehicleType', 'driver', 'kondektur', 'booking:id,status,start_date,end_date'])
            ->when($validated['vehicle_id'] ?? null, fn ($query, $vehicleId) => $query->where('vehicle_id', $vehicleId))
            ->when($validated['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($validated['from'] ?? null, fn ($query, $from) => $query->whereDate('schedule_date', '>=', $from))
            ->when($validated['to'] ?? null, fn ($query, $to) => $query->whereDate('schedule_date', '<=', $to))
            ->orderBy('schedule_date')
            ->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $schedules->items(),
            'meta' => [
                'current_page' => $schedules->currentPage(),
                'last_page' => $schedules->lastPage(),
                'per_page' => $schedules->perPage(),
                'total' => $schedules->total(),
            ],
        ]);
    }

    public function daily(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['required', 'date'],
        ]);

        $date = Carbon::parse($validated['date'])->toDateString();

        $vehicles = Vehicle::query()
            ->with(['vehicleType', 'thumbnail'])
            ->orderBy('code')
            ->get();

        $schedules = Schedule::query()
            ->with(['driver', 'kondektur'])
            ->whereDate('schedule_date', $date)
            ->get()
            ->keyBy('vehicle_id');

        $items = $vehicles->map(function (Vehicle $vehicle) use ($schedules) {
            $schedule = $schedules->get($vehicle->id);

            return [
                'vehicle' => $vehicle,
                'schedule' => $schedule,
                'status' => $schedule?->status ?? 'ready',
                'is_recorded' => $schedule !== null,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $items->values(),
            'meta' => [
                'date' => $date,
                'total' => $vehicles->count(),
                'ready' => $items->where('status', 'ready')->count(),
                'recorded' => $schedules->count(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'vehicle_id' => ['required', 'integer', 'exists:vehicles,id'],
            'schedule_date' => ['nullable', 'date', 'prohibits:start_date,end_date', 'required_without_all:start_date,end_date'],
            'start_date' => ['nullable', 'date', 'prohibits:schedule_date', 'required_without:schedule_date', 'required_with:end_date'],
            'end_date' => ['nullable', 'date', 'prohibits:schedule_date', 'required_with:start_date', 'after_or_equal:start_date'],
            'status' => ['nullable', Rule::in(['ready', 'in_use', 'maintenance', 'off'])],
            'departure_time' => ['nullable', 'date_format:H:i'],
            'destination' => ['nullable', 'string', 'max:150'],
            'driver_id' => ['nullable', 'integer', 'exists:crews,id'],
            'kondektur_id' => ['nullable', 'integer', 'exists:crews,id', 'different:driver_id'],
            'notes' => ['nullable', 'string'],
        ]);

        $vehicleId = (int) $validated['vehicle_id'];
        $driverId = $validated['driver_id'] ?? null;
        $kondekturId = $validated['kondektur_id'] ?? null;

        $this->validateCrewAssignments($driverId, $kondekturId);

        $dates = [];
        if (! empty($validated['schedule_date'])) {
            $dates[] = Carbon::parse($validated['schedule_date'])->toDateString();
        } else {
            foreach (CarbonPeriod::create($validated['start_date'], $validated['end_date']) as $date) {
                $dates[] = $date->toDateString();
            }
        }

        $data = [
            'status' => $validated['status'] ?? 'ready',
            'departure_time' => $validated['departure_time'] ?? null,
            'destination' => $validated['destination'] ?? null,
            'driver_id' => $driverId,
            'kondektur_id' => $kondekturId,
            'notes' => $validated['notes'] ?? null,
        ];

        $saved = DB::transaction(function () use ($vehicleId, $driverId, $kondekturId, $dates, $data) {
            $saved = [];

            foreach ($dates as $date) {
                $existing = Schedule::query()
                    ->where('vehicle_id', $vehicleId)
                    ->whereDate('schedule_date', $date)
                    ->first();

                if ($existing && $existing->booking_id !== null) {
                    throw ValidationException::withMessages([
                        'schedule_date' => "Jadwal tanggal {$date} sudah terikat booking. Batalkan booking terlebih dahulu.",
                    ]);
                }

                $crewIds = array_values(array_filter([$driverId, $kondekturId], fn ($id) => $id !== null));

                if ($crewIds) {
                    $conflict = Schedule::query()
                        ->where('vehicle_id', '!=', $vehicleId)
                        ->whereDate('schedule_date', $date)
                        ->where(function ($query) use ($crewIds) {
                            $query->whereIn('driver_id', $crewIds)
                                ->orWhereIn('kondektur_id', $crewIds);
                        })
                        ->exists();

                    if ($conflict) {
                        throw ValidationException::withMessages([
                            'schedule_date' => "Crew sudah bertugas di kendaraan lain pada tanggal {$date}.",
                        ]);
                    }
                }

                $saved[] = Schedule::updateOrCreate(
                    ['vehicle_id' => $vehicleId, 'schedule_date' => Carbon::parse($date)],
                    $data
                );
            }

            return $saved;
        });

        return response()->json([
            'success' => true,
            'message' => 'Jadwal berhasil disimpan.',
            'data' => $saved,
            'meta' => ['saved' => count($saved)],
        ], 201);
    }

    public function show(Schedule $schedule): JsonResponse
    {
        $schedule->load(['vehicle.vehicleType', 'driver', 'kondektur', 'booking:id,status,start_date,end_date']);

        return response()->json([
            'success' => true,
            'data' => $schedule,
        ]);
    }

    public function spj(Schedule $schedule): JsonResponse
    {
        if ($schedule->booking_id === null) {
            return $this->spjUnavailableResponse();
        }

        return response()->json([
            'success' => true,
            'data' => $this->spjData($schedule),
        ]);
    }

    public function spjPdf(Schedule $schedule)
    {
        if ($schedule->booking_id === null) {
            return $this->spjUnavailableResponse();
        }

        $data = $this->spjData($schedule);
        $setting = CompanySetting::current();
        $data['logo_data_uri'] = $setting->logoDataUri();
        $data['admin_signature_data_uri'] = $setting->adminSignatureDataUri();

        $reference = $schedule->booking->booking_code ?: (string) $schedule->booking->id;
        $filename = 'spj-'.preg_replace('/[^A-Za-z0-9._-]+/', '-', $reference.'-'.$schedule->vehicle->code).'.pdf';

        return Pdf::loadView('pdf.spj', $data)->download($filename);
    }

    public function update(Request $request, Schedule $schedule): JsonResponse
    {
        if ($schedule->booking_id !== null) {
            return response()->json([
                'success' => false,
                'message' => 'Jadwal sudah terikat booking. Batalkan booking terlebih dahulu.',
            ], 422);
        }

        $validated = $request->validate([
            'vehicle_id' => ['sometimes', 'required', 'integer', 'exists:vehicles,id'],
            'schedule_date' => ['sometimes', 'required', 'date'],
            'status' => ['sometimes', 'required', Rule::in(['ready', 'in_use', 'maintenance', 'off'])],
            'departure_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'destination' => ['sometimes', 'nullable', 'string', 'max:150'],
            'driver_id' => ['sometimes', 'nullable', 'integer', 'exists:crews,id'],
            'kondektur_id' => ['sometimes', 'nullable', 'integer', 'exists:crews,id', 'different:driver_id'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        $vehicleId = (int) ($validated['vehicle_id'] ?? $schedule->vehicle_id);
        $date = Carbon::parse($validated['schedule_date'] ?? $schedule->schedule_date)->toDateString();
        $driverId = array_key_exists('driver_id', $validated) ? $validated['driver_id'] : $schedule->driver_id;
        $kondekturId = array_key_exists('kondektur_id', $validated) ? $validated['kondektur_id'] : $schedule->kondektur_id;

        if ($driverId !== null && $kondekturId !== null && (int) $driverId === (int) $kondekturId) {
            throw ValidationException::withMessages([
                'kondektur_id' => 'Driver dan kondektur tidak boleh orang yang sama.',
            ]);
        }

        $this->validateCrewAssignments($driverId, $kondekturId);

        $duplicate = Schedule::query()
            ->where('vehicle_id', $vehicleId)
            ->whereDate('schedule_date', $date)
            ->whereKeyNot($schedule->id)
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'schedule_date' => 'Jadwal untuk kendaraan ini pada tanggal tersebut sudah ada.',
            ]);
        }

        $crewIds = array_values(array_filter([$driverId, $kondekturId], fn ($id) => $id !== null));

        if ($crewIds) {
            $conflict = Schedule::query()
                ->whereKeyNot($schedule->id)
                ->where('vehicle_id', '!=', $vehicleId)
                ->whereDate('schedule_date', $date)
                ->where(function ($query) use ($crewIds) {
                    $query->whereIn('driver_id', $crewIds)
                        ->orWhereIn('kondektur_id', $crewIds);
                })
                ->exists();

            if ($conflict) {
                throw ValidationException::withMessages([
                    'schedule_date' => "Crew sudah bertugas di kendaraan lain pada tanggal {$date}.",
                ]);
            }
        }

        $schedule->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Jadwal berhasil diperbarui.',
            'data' => $schedule->fresh()->load(['vehicle.vehicleType', 'driver', 'kondektur']),
        ]);
    }

    public function destroy(Schedule $schedule): JsonResponse
    {
        if ($schedule->booking_id !== null) {
            return response()->json([
                'success' => false,
                'message' => 'Jadwal sudah terikat booking. Batalkan booking terlebih dahulu.',
            ], 422);
        }

        $schedule->delete();

        return response()->json([
            'success' => true,
            'message' => 'Jadwal berhasil dihapus.',
        ]);
    }

    private function spjData(Schedule $schedule): array
    {
        $schedule->load(['vehicle', 'driver', 'kondektur', 'booking.marketing', 'booking.facilities']);

        $booking = $schedule->booking;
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
            'spj_number' => $booking->booking_code.'-'.$schedule->vehicle->code,
            'booking_code' => $booking->booking_code,
            'schedule_date' => $schedule->schedule_date?->format('Y-m-d'),
            'start_date' => $booking->start_date?->format('Y-m-d'),
            'end_date' => $booking->end_date?->format('Y-m-d'),
            'departure_time' => $booking->departure_time ? Carbon::parse($booking->departure_time)->format('H:i') : null,
            'destination' => $booking->destination,
            'pickup_point' => $booking->pickup_point,
            'passenger_count' => $booking->passenger_count,
            'customer_name' => $booking->customer_name,
            'customer_phone' => $booking->customer_phone,
            'customer_address' => $booking->customer_address,
            'marketing' => $booking->marketing ? [
                'id' => $booking->marketing->id,
                'name' => $booking->marketing->name,
            ] : null,
            'admin' => [
                'name' => $company->admin_name,
                'signature_url' => $company->admin_signature_url,
            ],
            'vehicle' => [
                'id' => $schedule->vehicle->id,
                'code' => $schedule->vehicle->code,
                'name' => $schedule->vehicle->name,
                'plate_number' => $schedule->vehicle->plate_number,
            ],
            'driver' => $schedule->driver ? [
                'id' => $schedule->driver->id,
                'name' => $schedule->driver->name,
            ] : null,
            'kondektur' => $schedule->kondektur ? [
                'id' => $schedule->kondektur->id,
                'name' => $schedule->kondektur->name,
            ] : null,
            'facilities' => $booking->facilities->sortBy('name')->values()
                ->map(fn (Facility $facility) => [
                    'id' => $facility->id,
                    'name' => $facility->name,
                ])->values(),
            'notes' => $schedule->notes,
            'received_by_name' => $company->admin_name ?: null,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    private function spjUnavailableResponse(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Jadwal ini tidak terikat booking; SPJ hanya tersedia untuk jadwal booking.',
        ], 422);
    }

    private function validateCrewAssignments(?int $driverId, ?int $kondekturId): void
    {
        if ($driverId !== null) {
            $driver = Crew::find($driverId);

            if (! $driver || $driver->status !== 'active') {
                throw ValidationException::withMessages([
                    'driver_id' => 'Driver yang dipilih harus aktif.',
                ]);
            }
        }

        if ($kondekturId !== null) {
            $kondektur = Crew::find($kondekturId);

            if (! $kondektur || $kondektur->status !== 'active') {
                throw ValidationException::withMessages([
                    'kondektur_id' => 'Kondektur yang dipilih harus aktif.',
                ]);
            }
        }
    }
}
