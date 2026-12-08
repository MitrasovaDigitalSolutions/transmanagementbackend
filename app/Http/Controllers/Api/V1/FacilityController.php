<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Facility;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FacilityController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'active' => ['nullable', 'boolean'],
        ]);

        $facilities = Facility::query()
            ->when(array_key_exists('active', $validated), fn ($query) => $query->where('is_active', $request->boolean('active')))
            ->orderBy('name')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $facilities,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:50', Rule::unique('facilities', 'name')],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $validated['is_active'] ??= true;

        $facility = Facility::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Fasilitas berhasil dibuat.',
            'data' => $facility,
        ], 201);
    }

    public function show(Facility $facility): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $facility,
        ]);
    }

    public function update(Request $request, Facility $facility): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:50', Rule::unique('facilities', 'name')->ignore($facility->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'required', 'boolean'],
        ]);

        $facility->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Fasilitas berhasil diperbarui.',
            'data' => $facility,
        ]);
    }

    public function destroy(Facility $facility): JsonResponse
    {
        if ($facility->bookings()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Fasilitas tidak bisa dihapus karena masih dipakai di booking.',
            ], 422);
        }

        $facility->delete();

        return response()->json([
            'success' => true,
            'message' => 'Fasilitas berhasil dihapus.',
        ]);
    }
}
