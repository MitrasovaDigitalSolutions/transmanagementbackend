<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Vehicle;
use Illuminate\Http\JsonResponse;

class PublicVehicleController extends Controller
{
    public function index(): JsonResponse
    {
        $vehicles = Vehicle::query()
            ->with(['vehicleType', 'thumbnail', 'photos'])
            ->where('status', 'active')
            ->orderBy('code')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $vehicles->map(fn (Vehicle $vehicle) => [
                'id' => $vehicle->id,
                'code' => $vehicle->code,
                'name' => $vehicle->name,
                'plate_number' => $vehicle->plate_number,
                'seat_capacity' => $vehicle->seat_capacity,
                'year' => $vehicle->year,
                'vehicle_type' => [
                    'id' => $vehicle->vehicleType->id,
                    'name' => $vehicle->vehicleType->name,
                ],
                'thumbnail_url' => $vehicle->thumbnail_url,
                'photos' => $vehicle->photos->map(fn ($photo) => [
                    'id' => $photo->id,
                    'url' => $photo->url,
                ])->values(),
            ])->values(),
            'meta' => [
                'total' => $vehicles->count(),
            ],
        ]);
    }
}
