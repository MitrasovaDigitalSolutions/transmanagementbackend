<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Crew;
use App\Models\Schedule;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleType;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CrewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_admin_can_crud_crew_with_sim(): void
    {
        $this->actingAsAdmin();

        $payload = $this->driverPayload();

        $create = $this->postJson('/api/v1/crews', $payload);
        $create->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.has_sim', true)
            ->assertJsonMissingPath('data.type');

        $crewId = $create->json('data.id');

        $this->getJson('/api/v1/crews')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data');

        $this->getJson("/api/v1/crews/{$crewId}")
            ->assertOk()
            ->assertJsonPath('data.id', $crewId)
            ->assertJsonPath('data.name', $payload['name'])
            ->assertJsonPath('data.has_sim', true)
            ->assertJsonMissingPath('data.type');

        $this->putJson("/api/v1/crews/{$crewId}", ['name' => 'Budi Updated'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Budi Updated');

        $this->deleteJson("/api/v1/crews/{$crewId}")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('crews', ['id' => $crewId]);
    }

    public function test_crew_can_be_created_without_sim(): void
    {
        $this->actingAsAdmin();

        $this->postJson('/api/v1/crews', [
            'name' => 'Siti',
            'phone' => '081200000000',
        ])->assertCreated()
            ->assertJsonPath('data.sim_number', null)
            ->assertJsonPath('data.has_sim', false)
            ->assertJsonMissingPath('data.type');
    }

    public function test_nik_must_be_unique_and_sixteen_digits(): void
    {
        $this->actingAsAdmin();

        $this->postJson('/api/v1/crews', $this->driverPayload([
            'nik' => '1234567890123456',
        ]))->assertCreated();

        $this->postJson('/api/v1/crews', $this->driverPayload([
            'name' => 'Duplicate',
            'nik' => '1234567890123456',
        ]))->assertStatus(422)->assertJsonValidationErrors('nik');

        $this->postJson('/api/v1/crews', $this->driverPayload([
            'name' => 'Invalid',
            'nik' => '123',
        ]))->assertStatus(422)->assertJsonValidationErrors('nik');
    }

    public function test_crew_referenced_by_schedule_cannot_be_deleted(): void
    {
        $this->actingAsAdmin();

        $type = VehicleType::create(['name' => 'Bus']);
        $vehicle = Vehicle::create([
            'vehicle_type_id' => $type->id,
            'code' => 'B-01',
            'name' => 'Bus Satu',
            'plate_number' => 'B 1234 XY',
            'seat_capacity' => 40,
        ]);

        $driver = Crew::create([
            'name' => 'Budi',
            'sim_number' => 'SIM-001',
            'sim_type' => 'B1',
            'sim_expires_at' => now()->addYear()->toDateString(),
        ]);

        Schedule::create([
            'vehicle_id' => $vehicle->id,
            'schedule_date' => now()->addDays(10)->toDateString(),
            'driver_id' => $driver->id,
        ]);

        $this->deleteJson("/api/v1/crews/{$driver->id}")
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertDatabaseHas('crews', ['id' => $driver->id]);
    }

    public function test_crew_role_cannot_access_crews_index(): void
    {
        $this->actingAsCrew();

        $this->getJson('/api/v1/crews')->assertForbidden();
    }

    public function test_crew_used_in_booking_cannot_be_deleted(): void
    {
        $this->actingAsAdmin();

        $type = VehicleType::firstOrCreate(['name' => 'Bus']);
        $vehicle = Vehicle::create([
            'vehicle_type_id' => $type->id,
            'code' => 'B-01',
            'name' => 'Bus Satu',
            'plate_number' => 'B 1234 XY',
            'seat_capacity' => 40,
        ]);

        $driver = Crew::create([
            'name' => 'Budi Booking',
            'sim_number' => 'SIM-002',
            'sim_type' => 'B1',
            'sim_expires_at' => now()->addYear()->toDateString(),
        ]);

        $marketing = Crew::create([
            'name' => 'Siti Marketing',
        ]);

        $booking = Booking::create([
            'customer_name' => 'Rina',
            'customer_phone' => '081211112222',
            'marketing_id' => $marketing->id,
            'start_date' => now()->addDays(10)->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
            'total_price' => 5000000,
            'dp_amount' => 0,
            'status' => 'confirmed',
        ]);

        $booking->vehicles()->create([
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
        ]);

        $this->deleteJson("/api/v1/crews/{$driver->id}")
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->deleteJson("/api/v1/crews/{$marketing->id}")
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertDatabaseHas('crews', ['id' => $driver->id]);
        $this->assertDatabaseHas('crews', ['id' => $marketing->id]);
    }

    private function actingAsAdmin(): void
    {
        $user = User::factory()->create();
        $user->assignRole('admin');
        Sanctum::actingAs($user);
    }

    private function actingAsCrew(): void
    {
        $user = User::factory()->create();
        $user->assignRole('crew');
        Sanctum::actingAs($user);
    }

    private function driverPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Budi',
            'nik' => '1234567890123456',
            'phone' => '08123456789',
            'sim_number' => 'SIM-001',
            'sim_type' => 'B1',
            'sim_expires_at' => now()->addYear()->toDateString(),
            'address' => 'Jl. Test',
            'status' => 'active',
        ], $overrides);
    }
}
