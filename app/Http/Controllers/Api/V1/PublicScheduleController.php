<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PublicScheduleSetting;
use App\Models\Schedule;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PublicScheduleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date', 'prohibits:from,to'],
            'from' => ['nullable', 'date', 'required_with:to'],
            'to' => ['nullable', 'date', 'required_with:from', 'after_or_equal:from'],
        ]);

        $perPage = max(1, min((int) $request->input('per_page', 50), 100));

        if (! empty($validated['date'])) {
            $from = Carbon::parse($validated['date'])->toDateString();
            $to = $from;
        } elseif (! empty($validated['from'])) {
            $from = Carbon::parse($validated['from'])->toDateString();
            $to = Carbon::parse($validated['to'])->toDateString();
        } else {
            $from = Carbon::now('Asia/Jakarta')->toDateString();
            $to = $from;
        }

        $showCrew = PublicScheduleSetting::current()->show_crew;

        $relations = ['vehicle.vehicleType', 'vehicle.thumbnail'];

        if ($showCrew) {
            $relations[] = 'driver';
            $relations[] = 'kondektur';
        }

        $schedules = Schedule::query()
            ->with($relations)
            ->whereDate('schedule_date', '>=', $from)
            ->whereDate('schedule_date', '<=', $to)
            ->orderBy('schedule_date')
            ->orderBy('departure_time')
            ->orderBy('id')
            ->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $schedules->getCollection()
                ->map(fn (Schedule $schedule) => $this->transform($schedule, $showCrew))
                ->values(),
            'meta' => [
                'current_page' => $schedules->currentPage(),
                'last_page' => $schedules->lastPage(),
                'per_page' => $schedules->perPage(),
                'total' => $schedules->total(),
                'show_crew' => $showCrew,
                'date' => $validated['date'] ?? null,
                'from' => $validated['from'] ?? null,
                'to' => $validated['to'] ?? null,
            ],
        ]);
    }

    public function settings(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'show_crew' => PublicScheduleSetting::current()->show_crew,
            ],
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'show_crew' => ['required', 'boolean'],
        ]);

        $setting = PublicScheduleSetting::current();
        $setting->update(['show_crew' => $validated['show_crew']]);

        return response()->json([
            'success' => true,
            'message' => 'Pengaturan jadwal publik berhasil diperbarui.',
            'data' => [
                'show_crew' => $setting->show_crew,
            ],
        ]);
    }

    private function transform(Schedule $schedule, bool $showCrew): array
    {
        $vehicle = $schedule->vehicle;

        $data = [
            'id' => $schedule->id,
            'schedule_date' => $schedule->schedule_date?->format('Y-m-d'),
            'departure_time' => $schedule->departure_time ? Carbon::parse($schedule->departure_time)->format('H:i') : null,
            'destination' => $schedule->destination,
            'status' => $schedule->status,
            'vehicle' => [
                'id' => $vehicle->id,
                'code' => $vehicle->code,
                'name' => $vehicle->name,
                'plate_number' => $vehicle->plate_number,
                'seat_capacity' => $vehicle->seat_capacity,
                'vehicle_type' => [
                    'id' => $vehicle->vehicleType->id,
                    'name' => $vehicle->vehicleType->name,
                ],
                'thumbnail_url' => $vehicle->thumbnail_url,
            ],
        ];

        if ($showCrew) {
            $data['driver'] = $schedule->driver ? [
                'id' => $schedule->driver->id,
                'name' => $schedule->driver->name,
            ] : null;

            $data['kondektur'] = $schedule->kondektur ? [
                'id' => $schedule->kondektur->id,
                'name' => $schedule->kondektur->name,
            ] : null;
        }

        return $data;
    }
}
