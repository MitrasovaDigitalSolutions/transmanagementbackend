<?php

namespace Tests\Feature;

use App\Models\Vehicle;
use App\Models\VehicleType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicVehicleTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_access_without_auth_returns_vehicles(): void
    {
        $vehicle = $this->makeVehicle('BUS-01');

        $response = $this->getJson('/api/v1/public/vehicles')->assertOk();

        $response->assertJsonPath('success', true)
            ->assertJsonPath('data.0.id', $vehicle->id)
            ->assertJsonPath('meta.total', 1);
    }

    public function test_only_active_vehicles_are_returned(): void
    {
        $active = $this->makeVehicle('BUS-01');
        $this->makeVehicle('BUS-02', ['status' => 'inactive']);

        $response = $this->getJson('/api/v1/public/vehicles')->assertOk();

        $response->assertJsonPath('data.0.id', $active->id)
            ->assertJsonPath('meta.total', 1);

        $this->assertCount(1, $response->json('data'));
    }

    public function test_response_shape_only_exposes_public_fields(): void
    {
        $vehicle = $this->makeVehicle('BUS-01', [
            'year' => 2020,
            'notes' => 'Catatan internal',
        ]);
        $vehicle->attachments()->create([
            'category' => 'thumbnail',
            'path' => 'vehicles/1/thumb.jpg',
            'original_name' => 'thumb.jpg',
            'mime_type' => 'image/jpeg',
            'size' => 1024,
        ]);

        $response = $this->getJson('/api/v1/public/vehicles')->assertOk();

        $response->assertJsonPath('data.0.id', $vehicle->id)
            ->assertJsonPath('data.0.code', 'BUS-01')
            ->assertJsonPath('data.0.name', 'Bus BUS-01')
            ->assertJsonPath('data.0.plate_number', 'B BUS01 XY')
            ->assertJsonPath('data.0.seat_capacity', 40)
            ->assertJsonPath('data.0.year', 2020)
            ->assertJsonPath('data.0.vehicle_type.id', $vehicle->vehicle_type_id)
            ->assertJsonPath('data.0.vehicle_type.name', 'Bus');

        $item = $response->json('data.0');

        $this->assertSame(
            ['id', 'code', 'name', 'plate_number', 'seat_capacity', 'year', 'vehicle_type', 'thumbnail_url', 'photos'],
            array_keys($item)
        );
        $this->assertSame(['id', 'name'], array_keys($item['vehicle_type']));
        $this->assertSame([], $item['photos']);
        $this->assertArrayNotHasKey('notes', $item);
        $this->assertArrayNotHasKey('status', $item);
        $this->assertNotNull($item['thumbnail_url']);
        $this->assertStringNotContainsString('Catatan internal', $response->getContent());
    }

    public function test_public_vehicles_include_photo_urls(): void
    {
        $vehicle = $this->makeVehicle('BUS-01');

        $photo = $vehicle->attachments()->create([
            'category' => 'photo',
            'path' => "vehicles/{$vehicle->id}/interior.jpg",
            'original_name' => 'interior.jpg',
            'mime_type' => 'image/jpeg',
            'size' => 100,
        ]);

        $vehicle->attachments()->create([
            'category' => 'document',
            'path' => "vehicles/{$vehicle->id}/stnk.pdf",
            'original_name' => 'stnk.pdf',
            'mime_type' => 'application/pdf',
            'size' => 100,
        ]);

        $response = $this->getJson('/api/v1/public/vehicles')->assertOk();

        $response->assertJsonCount(1, 'data.0.photos')
            ->assertJsonPath('data.0.photos.0.id', $photo->id)
            ->assertJsonPath('data.0.photos.0.url', $photo->url);
        $this->assertStringNotContainsString('stnk.pdf', $response->getContent());
    }

    public function test_vehicles_are_ordered_by_code_ascending(): void
    {
        $this->makeVehicle('BUS-02');
        $this->makeVehicle('BUS-01');
        $this->makeVehicle('BUS-03');

        $response = $this->getJson('/api/v1/public/vehicles')->assertOk();

        $this->assertSame(
            ['BUS-01', 'BUS-02', 'BUS-03'],
            array_column($response->json('data'), 'code')
        );
    }

    public function test_thumbnail_url_is_null_without_thumbnail(): void
    {
        $this->makeVehicle('BUS-01');

        $this->getJson('/api/v1/public/vehicles')
            ->assertOk()
            ->assertJsonPath('data.0.thumbnail_url', null);
    }

    public function test_empty_list_returns_success_with_zero_total(): void
    {
        $response = $this->getJson('/api/v1/public/vehicles')->assertOk();

        $response->assertJsonPath('success', true)
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.total', 0);
    }

    private function makeVehicle(string $code, array $attributes = []): Vehicle
    {
        $type = VehicleType::firstOrCreate(['name' => 'Bus']);

        return Vehicle::create($attributes + [
            'vehicle_type_id' => $type->id,
            'code' => $code,
            'name' => "Bus {$code}",
            'plate_number' => 'B '.str_replace('-', '', $code).' XY',
            'seat_capacity' => 40,
            'status' => 'active',
        ]);
    }
}
