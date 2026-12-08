<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingVehicle;
use App\Models\Crew;
use App\Models\Schedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class CrewController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
        ]);

        $perPage = max(1, min((int) $request->input('per_page', 20), 100));

        $crews = Crew::query()
            ->when($validated['q'] ?? null, function ($query, string $q) {
                $query->where(function ($query) use ($q) {
                    $query->whereLike('name', "%{$q}%", caseSensitive: false)
                        ->orWhereLike('nik', "%{$q}%", caseSensitive: false)
                        ->orWhereLike('phone', "%{$q}%", caseSensitive: false);
                });
            })
            ->when($validated['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->orderBy('name')
            ->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $crews->items(),
            'meta' => [
                'current_page' => $crews->currentPage(),
                'last_page' => $crews->lastPage(),
                'per_page' => $crews->perPage(),
                'total' => $crews->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'nik' => ['nullable', 'digits:16', Rule::unique('crews', 'nik')],
            'phone' => ['nullable', 'string', 'max:30'],
            'sim_number' => ['nullable', 'string', 'max:30'],
            'sim_type' => ['nullable', Rule::in(['A', 'B1', 'B2', 'C'])],
            'sim_expires_at' => ['nullable', 'date'],
            'address' => ['nullable', 'string'],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
        ]);

        $validated['status'] ??= 'active';

        $crew = Crew::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Crew berhasil dibuat.',
            'data' => $crew,
        ], 201);
    }

    public function show(Request $request, Crew $crew): JsonResponse
    {
        if ($request->user()->can('media.view')) {
            $crew->load('documents');
        }

        return response()->json([
            'success' => true,
            'data' => $crew,
        ]);
    }

    public function update(Request $request, Crew $crew): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'nik' => ['sometimes', 'nullable', 'digits:16', Rule::unique('crews', 'nik')->ignore($crew->id)],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'sim_number' => ['sometimes', 'nullable', 'string', 'max:30'],
            'sim_type' => ['sometimes', 'nullable', Rule::in(['A', 'B1', 'B2', 'C'])],
            'sim_expires_at' => ['sometimes', 'nullable', 'date'],
            'address' => ['sometimes', 'nullable', 'string'],
            'status' => ['sometimes', 'required', Rule::in(['active', 'inactive'])],
        ]);

        $crew->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Crew berhasil diperbarui.',
            'data' => $crew,
        ]);
    }

    public function destroy(Crew $crew): JsonResponse
    {
        $used = Schedule::query()
            ->where('driver_id', $crew->id)
            ->orWhere('kondektur_id', $crew->id)
            ->exists();

        $usedInBooking = BookingVehicle::query()
            ->where('driver_id', $crew->id)
            ->orWhere('kondektur_id', $crew->id)
            ->exists()
            || Booking::query()->where('marketing_id', $crew->id)->exists();

        if ($used || $usedInBooking) {
            return response()->json([
                'success' => false,
                'message' => 'Crew tidak bisa dihapus karena masih dipakai di jadwal atau booking.',
            ], 422);
        }

        foreach ($crew->documents()->get() as $attachment) {
            Storage::disk($attachment->diskName())->delete($attachment->path);
            $attachment->delete();
        }

        $crew->delete();

        return response()->json([
            'success' => true,
            'message' => 'Crew berhasil dihapus.',
        ]);
    }
}
