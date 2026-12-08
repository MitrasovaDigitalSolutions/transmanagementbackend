<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Crew;
use App\Models\Schedule;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleType;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_admin_can_create_single_day_schedule(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $driver = $this->makeCrew('driver');
        $kondektur = $this->makeCrew('kondektur');
        $date = now()->addDays(10)->toDateString();

        $response = $this->postJson('/api/v1/schedules', [
            'vehicle_id' => $vehicle->id,
            'schedule_date' => $date,
            'status' => 'in_use',
            'departure_time' => '08:00',
            'destination' => 'Bandung',
            'driver_id' => $driver->id,
            'kondektur_id' => $kondektur->id,
            'notes' => 'Trip reguler',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('meta.saved', 1);

        $this->assertDatabaseCount('schedules', 1);
        $this->assertDatabaseHas('schedules', [
            'vehicle_id' => $vehicle->id,
            'schedule_date' => Carbon::parse($date),
            'status' => 'in_use',
            'destination' => 'Bandung',
            'driver_id' => $driver->id,
            'kondektur_id' => $kondektur->id,
        ]);
    }

    public function test_range_creates_one_row_per_date(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $start = now()->addDays(10);
        $end = $start->copy()->addDays(2);

        $response = $this->postJson('/api/v1/schedules', [
            'vehicle_id' => $vehicle->id,
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
        ]);

        $response->assertCreated()
            ->assertJsonPath('meta.saved', 3)
            ->assertJsonCount(3, 'data');

        $this->assertDatabaseCount('schedules', 3);
    }

    public function test_reposting_same_range_updates_instead_of_duplicating(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $start = now()->addDays(10);
        $end = $start->copy()->addDays(2);

        $payload = [
            'vehicle_id' => $vehicle->id,
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'status' => 'ready',
            'destination' => 'Bandung',
        ];

        $this->postJson('/api/v1/schedules', $payload)->assertCreated();

        $this->postJson('/api/v1/schedules', array_merge($payload, [
            'status' => 'maintenance',
            'destination' => 'Jakarta',
        ]))->assertCreated()->assertJsonPath('meta.saved', 3);

        $this->assertDatabaseCount('schedules', 3);
        $this->assertDatabaseHas('schedules', [
            'vehicle_id' => $vehicle->id,
            'schedule_date' => Carbon::parse($start->toDateString()),
            'status' => 'maintenance',
            'destination' => 'Jakarta',
        ]);
    }

    public function test_crew_conflict_on_second_date_rolls_back_first_date(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $otherVehicle = $this->makeVehicle('B-02');
        $driver = $this->makeCrew('driver');

        $start = now()->addDays(10);
        $second = $start->copy()->addDay();
        $end = $start->copy()->addDays(2);

        Schedule::create([
            'vehicle_id' => $otherVehicle->id,
            'schedule_date' => $second->toDateString(),
            'driver_id' => $driver->id,
        ]);

        $response = $this->postJson('/api/v1/schedules', [
            'vehicle_id' => $vehicle->id,
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'driver_id' => $driver->id,
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('schedule_date');

        $this->assertSame(0, Schedule::where('vehicle_id', $vehicle->id)->count());
        $this->assertDatabaseCount('schedules', 1);
    }

    public function test_driver_without_sim_is_accepted_as_inventory_only(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $crew = $this->makeCrew('kondektur');

        $this->postJson('/api/v1/schedules', [
            'vehicle_id' => $vehicle->id,
            'schedule_date' => now()->addDays(10)->toDateString(),
            'driver_id' => $crew->id,
        ])->assertCreated();

        $this->assertDatabaseHas('schedules', [
            'vehicle_id' => $vehicle->id,
            'driver_id' => $crew->id,
        ]);
    }

    public function test_kondektur_without_sim_is_accepted(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $crew = $this->makeCrew('kondektur');

        $this->postJson('/api/v1/schedules', [
            'vehicle_id' => $vehicle->id,
            'schedule_date' => now()->addDays(10)->toDateString(),
            'kondektur_id' => $crew->id,
        ])->assertCreated();

        $this->assertDatabaseHas('schedules', [
            'vehicle_id' => $vehicle->id,
            'kondektur_id' => $crew->id,
        ]);
    }

    public function test_driver_and_kondektur_cannot_be_the_same_person(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $driver = $this->makeCrew('driver');

        $this->postJson('/api/v1/schedules', [
            'vehicle_id' => $vehicle->id,
            'schedule_date' => now()->addDays(10)->toDateString(),
            'driver_id' => $driver->id,
            'kondektur_id' => $driver->id,
        ])->assertStatus(422)->assertJsonValidationErrors('kondektur_id');

        $this->assertDatabaseCount('schedules', 0);
    }

    public function test_update_rejects_existing_vehicle_and_date_pair(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $otherVehicle = $this->makeVehicle('B-02');
        $date = now()->addDays(10)->toDateString();
        $otherDate = now()->addDays(11)->toDateString();

        Schedule::create([
            'vehicle_id' => $vehicle->id,
            'schedule_date' => $date,
        ]);

        $schedule = Schedule::create([
            'vehicle_id' => $otherVehicle->id,
            'schedule_date' => $otherDate,
        ]);

        $this->putJson("/api/v1/schedules/{$schedule->id}", [
            'vehicle_id' => $vehicle->id,
            'schedule_date' => $date,
        ])->assertStatus(422)->assertJsonValidationErrors('schedule_date');

        $this->assertDatabaseHas('schedules', [
            'id' => $schedule->id,
            'vehicle_id' => $otherVehicle->id,
            'schedule_date' => Carbon::parse($otherDate),
        ]);
    }

    public function test_daily_view_includes_vehicles_without_records_and_maintenance_overlay(): void
    {
        $this->actingAsAdmin();

        $readyVehicle = $this->makeVehicle('B-01');
        $maintenanceVehicle = $this->makeVehicle('B-02');
        $date = now()->addDays(10)->toDateString();

        Schedule::create([
            'vehicle_id' => $maintenanceVehicle->id,
            'schedule_date' => $date,
            'status' => 'maintenance',
        ]);

        $response = $this->getJson('/api/v1/schedules/daily?date='.$date)->assertOk();

        $items = collect($response->json('data'));

        $readyItem = $items->firstWhere('vehicle.id', $readyVehicle->id);
        $this->assertSame('ready', $readyItem['status']);
        $this->assertFalse($readyItem['is_recorded']);
        $this->assertNull($readyItem['schedule']);

        $maintenanceItem = $items->firstWhere('vehicle.id', $maintenanceVehicle->id);
        $this->assertSame('maintenance', $maintenanceItem['status']);
        $this->assertTrue($maintenanceItem['is_recorded']);

        $response->assertJsonPath('meta.recorded', 1)
            ->assertJsonPath('meta.total', 2);
    }

    public function test_crew_role_can_read_schedules_but_cannot_create(): void
    {
        $this->actingAsCrew();

        $date = now()->addDays(10)->toDateString();

        $this->getJson('/api/v1/schedules')->assertOk();
        $this->getJson('/api/v1/schedules/daily?date='.$date)->assertOk();

        $this->postJson('/api/v1/schedules', [
            'vehicle_id' => 1,
            'schedule_date' => $date,
        ])->assertForbidden();
    }

    public function test_manual_schedule_create_is_rejected_on_booked_date(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $schedule = $this->makeBookedSchedule($vehicle, '2026-12-10');

        $this->postJson('/api/v1/schedules', [
            'vehicle_id' => $vehicle->id,
            'schedule_date' => '2026-12-10',
            'status' => 'in_use',
        ])->assertStatus(422)->assertJsonValidationErrors('schedule_date');

        $this->assertDatabaseHas('schedules', [
            'id' => $schedule->id,
            'status' => 'booked',
        ]);
    }

    public function test_update_and_destroy_are_locked_on_booked_schedule(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $schedule = $this->makeBookedSchedule($vehicle, '2026-12-10');

        $this->putJson("/api/v1/schedules/{$schedule->id}", ['status' => 'maintenance'])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->deleteJson("/api/v1/schedules/{$schedule->id}")
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertDatabaseHas('schedules', [
            'id' => $schedule->id,
            'status' => 'booked',
        ]);
    }

    public function test_index_and_daily_show_booked_status(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $this->makeBookedSchedule($vehicle, '2026-12-10');

        $this->getJson('/api/v1/schedules?status=booked')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'booked')
            ->assertJsonPath('data.0.booking.status', 'confirmed');

        $daily = $this->getJson('/api/v1/schedules/daily?date=2026-12-10')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'booked')
            ->assertJsonPath('meta.ready', 0)
            ->assertJsonPath('meta.recorded', 1);

        $this->assertNotNull($daily->json('data.0.schedule'));
    }

    public function test_crew_schedule_view_does_not_expose_booking_customer_or_price(): void
    {
        $vehicle = $this->makeVehicle('B-01');
        $this->makeBookedSchedule($vehicle, '2026-12-10');

        $this->actingAsCrew();

        $booking = $this->getJson('/api/v1/schedules')
            ->assertOk()
            ->json('data.0.booking');

        $this->assertArrayHasKey('id', $booking);
        $this->assertArrayHasKey('status', $booking);
        $this->assertArrayNotHasKey('customer_name', $booking);
        $this->assertArrayNotHasKey('customer_phone', $booking);
        $this->assertArrayNotHasKey('total_price', $booking);
        $this->assertArrayNotHasKey('dp_amount', $booking);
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

    private function makeVehicle(string $code): Vehicle
    {
        $type = VehicleType::firstOrCreate(['name' => 'Bus']);

        return Vehicle::create([
            'vehicle_type_id' => $type->id,
            'code' => $code,
            'name' => "Bus {$code}",
            'plate_number' => 'B '.str_replace('-', '', $code).' XY',
            'seat_capacity' => 40,
        ]);
    }

    private function makeCrew(string $type): Crew
    {
        $attributes = [
            'name' => ucfirst($type).' '.fake()->unique()->numerify('###'),
        ];

        if ($type === 'driver') {
            $attributes += [
                'sim_number' => 'SIM-'.fake()->unique()->numerify('####'),
                'sim_type' => 'B1',
                'sim_expires_at' => now()->addYear()->toDateString(),
            ];
        }

        return Crew::create($attributes);
    }

    private function makeBookedSchedule(Vehicle $vehicle, string $date): Schedule
    {
        $marketing = $this->makeCrew('kondektur');

        $booking = Booking::create([
            'customer_name' => 'Rina',
            'customer_phone' => '081211112222',
            'marketing_id' => $marketing->id,
            'start_date' => $date,
            'end_date' => $date,
            'total_price' => 5000000,
            'dp_amount' => 0,
            'status' => 'confirmed',
        ]);

        $bookingVehicle = $booking->vehicles()->create(['vehicle_id' => $vehicle->id]);

        return Schedule::create([
            'vehicle_id' => $vehicle->id,
            'booking_id' => $booking->id,
            'booking_vehicle_id' => $bookingVehicle->id,
            'schedule_date' => $date,
            'status' => 'booked',
            'destination' => 'Bandung',
        ]);
    }
}
