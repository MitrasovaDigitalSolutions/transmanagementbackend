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

class BookingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_admin_can_create_single_bus_booking_without_crew_and_dp_zero(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');

        $existing = Schedule::create([
            'vehicle_id' => $vehicle->id,
            'schedule_date' => '2026-12-10',
            'status' => 'ready',
        ]);

        $response = $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $marketing->id,
            'dp_amount' => 0,
            'vehicles' => [
                ['vehicle_id' => $vehicle->id],
            ],
        ]));

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.customer_name', 'Rina')
            ->assertJsonPath('data.marketing.id', $marketing->id)
            ->assertJsonPath('data.total_price', 5000000)
            ->assertJsonPath('data.dp_amount', 0)
            ->assertJsonPath('data.remaining_amount', 5000000)
            ->assertJsonPath('data.payment_status', 'unpaid')
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.vehicles.0.vehicle.id', $vehicle->id)
            ->assertJsonPath('data.vehicles.0.driver', null)
            ->assertJsonCount(3, 'data.schedules')
            ->assertJsonPath('data.schedules.0.status', 'booked');

        $this->assertSame($existing->id, $response->json('data.schedules.0.id'));
        $this->assertDatabaseCount('bookings', 1);
        $this->assertDatabaseCount('booking_vehicles', 1);
        $this->assertDatabaseCount('schedules', 3);
        $this->assertDatabaseHas('schedules', [
            'id' => $existing->id,
            'status' => 'booked',
            'destination' => 'Bandung',
        ]);
        $this->assertSame(0, Schedule::where('booking_id', null)->count());
    }

    public function test_multi_bus_booking_sets_remaining_amount_and_payment_status(): void
    {
        $this->actingAsAdmin();

        $first = $this->makeVehicle('B-01');
        $second = $this->makeVehicle('B-02');
        $marketing = $this->makeCrew('driver');
        $driver = $this->makeCrew('driver');
        $kondektur = $this->makeCrew('kondektur');

        $response = $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $marketing->id,
            'total_price' => 8000000,
            'dp_amount' => 2000000,
            'vehicles' => [
                ['vehicle_id' => $first->id, 'driver_id' => $driver->id, 'kondektur_id' => $kondektur->id],
                ['vehicle_id' => $second->id],
            ],
        ]));

        $response->assertCreated()
            ->assertJsonPath('data.remaining_amount', 6000000)
            ->assertJsonPath('data.payment_status', 'dp_paid')
            ->assertJsonPath('data.vehicles.0.driver.id', $driver->id)
            ->assertJsonPath('data.vehicles.0.kondektur.id', $kondektur->id)
            ->assertJsonPath('data.vehicles.1.driver', null)
            ->assertJsonCount(6, 'data.schedules');

        $this->assertDatabaseCount('schedules', 6);
        $this->assertSame(3, Schedule::where('vehicle_id', $first->id)->where('status', 'booked')->count());
        $this->assertSame(3, Schedule::where('vehicle_id', $second->id)->where('status', 'booked')->count());
        $this->assertSame(3, Schedule::where('driver_id', $driver->id)->count());
    }

    public function test_total_paid_dp_reports_paid_status(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');

        $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $marketing->id,
            'total_price' => 1000000,
            'dp_amount' => 1000000,
            'vehicles' => [['vehicle_id' => $vehicle->id]],
        ]))->assertCreated()
            ->assertJsonPath('data.remaining_amount', 0)
            ->assertJsonPath('data.payment_status', 'paid');
    }

    public function test_create_validation_rules(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $other = $this->makeVehicle('B-02');
        $inactiveMarketing = $this->makeCrew('kondektur', ['status' => 'inactive']);
        $driver = $this->makeCrew('driver');
        $kondektur = $this->makeCrew('kondektur');

        $this->postJson('/api/v1/bookings', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['customer_name', 'customer_phone', 'marketing_id', 'start_date', 'end_date', 'total_price', 'vehicles']);

        $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $inactiveMarketing->id,
            'vehicles' => [['vehicle_id' => $vehicle->id]],
        ]))->assertStatus(422)->assertJsonValidationErrors('marketing_id');

        $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $driver->id,
            'vehicles' => [['vehicle_id' => $vehicle->id, 'driver_id' => $kondektur->id]],
        ]))->assertStatus(422)->assertJsonValidationErrors('vehicles.0.driver_id');

        $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $driver->id,
            'vehicles' => [['vehicle_id' => $vehicle->id, 'driver_id' => $driver->id, 'kondektur_id' => $driver->id]],
        ]))->assertStatus(422)->assertJsonValidationErrors('vehicles.0.kondektur_id');

        $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $driver->id,
            'total_price' => 1000000,
            'dp_amount' => 2000000,
            'vehicles' => [['vehicle_id' => $vehicle->id]],
        ]))->assertStatus(422)->assertJsonValidationErrors('dp_amount');

        $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $driver->id,
            'vehicles' => [['vehicle_id' => $vehicle->id], ['vehicle_id' => $other->id]],
        ]))->assertCreated();

        $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $driver->id,
            'vehicles' => [['vehicle_id' => $vehicle->id], ['vehicle_id' => $vehicle->id]],
        ]))->assertStatus(422)->assertJsonValidationErrors('vehicles.0.vehicle_id');

        $this->assertDatabaseCount('bookings', 1);
    }

    public function test_vehicle_conflict_rolls_back_whole_booking(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');

        Schedule::create([
            'vehicle_id' => $vehicle->id,
            'schedule_date' => '2026-12-11',
            'status' => 'in_use',
        ]);

        $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $marketing->id,
            'vehicles' => [['vehicle_id' => $vehicle->id]],
        ]))->assertStatus(422)->assertJsonValidationErrors('vehicles');

        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('booking_vehicles', 0);
        $this->assertDatabaseCount('schedules', 1);
        $this->assertDatabaseHas('schedules', [
            'vehicle_id' => $vehicle->id,
            'schedule_date' => Carbon::parse('2026-12-11'),
            'status' => 'in_use',
        ]);
    }

    public function test_crew_conflict_with_other_vehicle_rolls_back_whole_booking(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $other = $this->makeVehicle('B-02');
        $marketing = $this->makeCrew('kondektur');
        $driver = $this->makeCrew('driver');

        Schedule::create([
            'vehicle_id' => $other->id,
            'schedule_date' => '2026-12-11',
            'status' => 'in_use',
            'driver_id' => $driver->id,
        ]);

        $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $marketing->id,
            'vehicles' => [['vehicle_id' => $vehicle->id, 'driver_id' => $driver->id]],
        ]))->assertStatus(422)->assertJsonValidationErrors('vehicles');

        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('schedules', 1);
        $this->assertSame(0, Schedule::where('vehicle_id', $vehicle->id)->count());
    }

    public function test_same_crew_assigned_to_two_vehicles_in_booking_is_rejected(): void
    {
        $this->actingAsAdmin();

        $first = $this->makeVehicle('B-01');
        $second = $this->makeVehicle('B-02');
        $marketing = $this->makeCrew('kondektur');
        $driver = $this->makeCrew('driver');

        $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $marketing->id,
            'vehicles' => [
                ['vehicle_id' => $first->id, 'driver_id' => $driver->id],
                ['vehicle_id' => $second->id, 'driver_id' => $driver->id],
            ],
        ]))->assertStatus(422)->assertJsonValidationErrors('vehicles');

        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('schedules', 0);
    }

    public function test_update_only_allows_unlocked_fields_and_syncs_schedules(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');

        $booking = $this->createBooking($marketing, $vehicle);

        $this->putJson("/api/v1/bookings/{$booking->id}", [
            'customer_name' => 'Rina Updated',
            'total_price' => 9000000,
            'dp_amount' => 3000000,
            'departure_time' => '09:30',
            'destination' => 'Surabaya',
            'notes' => 'Catatan baru',
        ])->assertOk()
            ->assertJsonPath('data.customer_name', 'Rina Updated')
            ->assertJsonPath('data.departure_time', '09:30')
            ->assertJsonPath('data.destination', 'Surabaya')
            ->assertJsonPath('data.remaining_amount', 6000000)
            ->assertJsonPath('data.payment_status', 'dp_paid');

        $this->assertSame(3, Schedule::where('destination', 'Surabaya')
            ->where('departure_time', '09:30')
            ->where('notes', 'Catatan baru')
            ->count());

        $this->putJson("/api/v1/bookings/{$booking->id}", ['start_date' => '2026-12-20'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('start_date');

        $this->putJson("/api/v1/bookings/{$booking->id}", ['vehicles' => [['vehicle_id' => $vehicle->id]]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('vehicles');

        $this->putJson("/api/v1/bookings/{$booking->id}", ['end_date' => '2026-12-20'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('end_date');

        $this->putJson("/api/v1/bookings/{$booking->id}", ['dp_amount' => 10000000])
            ->assertStatus(422)
            ->assertJsonValidationErrors('dp_amount');
    }

    public function test_cancel_deletes_all_schedules_and_keeps_history(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');

        $booking = $this->createBooking($marketing, $vehicle);

        $this->deleteJson("/api/v1/bookings/{$booking->id}")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'cancelled']);
        $this->assertDatabaseCount('booking_vehicles', 1);
        $this->assertSame(0, Schedule::where('booking_id', $booking->id)->count());
        $this->assertDatabaseCount('schedules', 0);

        $this->deleteJson("/api/v1/bookings/{$booking->id}")
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_index_filters_and_paginates_bookings(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $other = $this->makeVehicle('B-02');
        $marketing = $this->makeCrew('kondektur');

        $this->createBooking($marketing, $vehicle);
        $this->createBooking($marketing, $other, [
            'customer_name' => 'Budi',
            'customer_phone' => '081299998888',
            'start_date' => '2027-01-05',
            'end_date' => '2027-01-06',
        ]);

        $this->getJson('/api/v1/bookings')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        $this->getJson('/api/v1/bookings?q=Budi')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.customer_name', 'Budi');

        $this->getJson("/api/v1/bookings?vehicle_id={$other->id}")
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        $this->getJson('/api/v1/bookings?from=2026-12-10&to=2026-12-12')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        $this->getJson('/api/v1/bookings?per_page=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.per_page', 1);
    }

    public function test_show_returns_booking_detail(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');
        $driver = $this->makeCrew('driver');

        $booking = $this->createBooking($marketing, $vehicle, [
            'vehicles' => [['vehicle_id' => $vehicle->id, 'driver_id' => $driver->id]],
        ]);

        $this->getJson("/api/v1/bookings/{$booking->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $booking->id)
            ->assertJsonPath('data.customer_phone', '081211112222')
            ->assertJsonPath('data.vehicles.0.driver.id', $driver->id)
            ->assertJsonPath('data.schedules.0.status', 'booked');
    }

    public function test_crew_role_cannot_access_bookings(): void
    {
        $this->actingAsCrew();

        $this->getJson('/api/v1/bookings')->assertForbidden();
    }

    private function createBooking(Crew $marketing, Vehicle $vehicle, array $overrides = []): Booking
    {
        $this->postJson('/api/v1/bookings', $this->payload(array_merge([
            'marketing_id' => $marketing->id,
            'vehicles' => [['vehicle_id' => $vehicle->id]],
        ], $overrides)))->assertCreated();

        return Booking::latest('id')->firstOrFail();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'customer_name' => 'Rina',
            'customer_phone' => '081211112222',
            'customer_email' => 'rina@example.com',
            'customer_address' => 'Jl. Contoh No. 1',
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-12',
            'departure_time' => '08:00',
            'destination' => 'Bandung',
            'total_price' => 5000000,
            'dp_amount' => 1000000,
            'notes' => 'Trip keluarga',
        ], $overrides);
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

    private function makeCrew(string $type, array $attributes = []): Crew
    {
        $attributes += [
            'name' => ucfirst($type).' '.fake()->unique()->numerify('###'),
            'type' => $type,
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
}
