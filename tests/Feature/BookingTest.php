<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Crew;
use App\Models\Facility;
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
            ->assertJsonPath('data.vehicles.0.price', 5000000)
            ->assertJsonPath('data.vehicles.0.dp_amount', 0)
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
            'vehicles' => [
                ['vehicle_id' => $first->id, 'price' => 5000000, 'dp_amount' => 1500000, 'driver_id' => $driver->id, 'kondektur_id' => $kondektur->id],
                ['vehicle_id' => $second->id, 'price' => 3000000, 'dp_amount' => 500000],
            ],
        ]));

        $response->assertCreated()
            ->assertJsonPath('data.total_price', 8000000)
            ->assertJsonPath('data.dp_amount', 2000000)
            ->assertJsonPath('data.remaining_amount', 6000000)
            ->assertJsonPath('data.payment_status', 'dp_paid')
            ->assertJsonPath('data.vehicles.0.price', 5000000)
            ->assertJsonPath('data.vehicles.0.dp_amount', 1500000)
            ->assertJsonPath('data.vehicles.1.price', 3000000)
            ->assertJsonPath('data.vehicles.1.dp_amount', 500000)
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
            'vehicles' => [['vehicle_id' => $vehicle->id, 'price' => 1000000, 'dp_amount' => 1000000]],
        ]))->assertCreated()
            ->assertJsonPath('data.total_price', 1000000)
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
        $marketingAny = $this->makeCrew('kondektur');

        $this->postJson('/api/v1/bookings', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['customer_name', 'customer_phone', 'marketing_id', 'start_date', 'end_date', 'vehicles']);

        $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $inactiveMarketing->id,
            'vehicles' => [['vehicle_id' => $vehicle->id]],
        ]))->assertStatus(422)->assertJsonValidationErrors('marketing_id');

        $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $driver->id,
            'vehicles' => [['vehicle_id' => $vehicle->id, 'driver_id' => $driver->id, 'kondektur_id' => $driver->id]],
        ]))->assertStatus(422)->assertJsonValidationErrors('vehicles.0.kondektur_id');

        $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $driver->id,
            'vehicles' => [['vehicle_id' => $vehicle->id, 'price' => 1000000, 'dp_amount' => 2000000]],
        ]))->assertStatus(422)->assertJsonValidationErrors('vehicles.0.dp_amount');

        $missingPrice = $this->payload([
            'marketing_id' => $marketingAny->id,
            'vehicles' => [['vehicle_id' => $vehicle->id]],
        ]);
        unset($missingPrice['vehicles'][0]['price']);
        $this->postJson('/api/v1/bookings', $missingPrice)
            ->assertStatus(422)
            ->assertJsonValidationErrors('vehicles.0.price');

        $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $marketingAny->id,
            'vehicles' => [['vehicle_id' => $vehicle->id, 'price' => -1]],
        ]))->assertStatus(422)->assertJsonValidationErrors('vehicles.0.price');

        $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $marketingAny->id,
            'vehicles' => [
                ['vehicle_id' => $vehicle->id, 'kondektur_id' => $kondektur->id],
                ['vehicle_id' => $other->id],
            ],
        ]))->assertCreated();

        $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $driver->id,
            'vehicles' => [['vehicle_id' => $vehicle->id], ['vehicle_id' => $vehicle->id]],
        ]))->assertStatus(422)->assertJsonValidationErrors('vehicles.0.vehicle_id');

        $this->assertDatabaseCount('bookings', 1);
    }

    public function test_driver_without_sim_is_accepted(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $crewWithoutSim = $this->makeCrew('kondektur');
        $marketing = $this->makeCrew('kondektur');

        $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $marketing->id,
            'vehicles' => [['vehicle_id' => $vehicle->id, 'driver_id' => $crewWithoutSim->id]],
        ]))->assertCreated()
            ->assertJsonPath('data.vehicles.0.driver.id', $crewWithoutSim->id);

        $this->assertDatabaseHas('schedules', [
            'vehicle_id' => $vehicle->id,
            'driver_id' => $crewWithoutSim->id,
        ]);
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

    public function test_update_header_fields_syncs_schedules(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');

        $booking = $this->createBooking($marketing, $vehicle, [
            'vehicles' => [['vehicle_id' => $vehicle->id, 'dp_amount' => 1000000]],
        ]);

        $this->putJson("/api/v1/bookings/{$booking->id}", [
            'customer_name' => 'Rina Updated',
            'departure_time' => '09:30',
            'destination' => 'Surabaya',
            'notes' => 'Catatan baru',
        ])->assertOk()
            ->assertJsonPath('data.customer_name', 'Rina Updated')
            ->assertJsonPath('data.departure_time', '09:30')
            ->assertJsonPath('data.destination', 'Surabaya')
            ->assertJsonPath('data.total_price', 5000000)
            ->assertJsonPath('data.dp_amount', 1000000)
            ->assertJsonPath('data.remaining_amount', 4000000)
            ->assertJsonPath('data.payment_status', 'dp_paid');

        $this->assertSame(3, Schedule::where('destination', 'Surabaya')
            ->where('departure_time', '09:30')
            ->where('notes', 'Catatan baru')
            ->count());

        $this->putJson("/api/v1/bookings/{$booking->id}", ['dp_amount' => 10000000])
            ->assertOk()
            ->assertJsonPath('data.dp_amount', 1000000);
    }

    public function test_update_dates_rebuilds_schedules_and_keeps_booking_id(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');

        $booking = $this->createBooking($marketing, $vehicle);
        $oldScheduleIds = Schedule::where('booking_id', $booking->id)->pluck('id')->sort()->values()->all();

        $response = $this->putJson("/api/v1/bookings/{$booking->id}", [
            'start_date' => '2026-12-20',
            'end_date' => '2026-12-21',
        ])->assertOk()
            ->assertJsonPath('data.id', $booking->id)
            ->assertJsonPath('data.start_date', '2026-12-20')
            ->assertJsonPath('data.end_date', '2026-12-21')
            ->assertJsonCount(2, 'data.schedules');

        $this->assertSame($booking->id, $response->json('data.id'));
        $fresh = $booking->fresh();
        $this->assertSame('2026-12-20', $fresh->start_date->format('Y-m-d'));
        $this->assertSame('2026-12-21', $fresh->end_date->format('Y-m-d'));
        $this->assertSame(0, Schedule::whereIn('id', $oldScheduleIds)->count());
        $this->assertSame(2, Schedule::where('booking_id', $booking->id)->where('status', 'booked')->count());
        $this->assertSame(
            ['2026-12-20', '2026-12-21'],
            Schedule::where('booking_id', $booking->id)
                ->orderBy('schedule_date')
                ->get()
                ->map(fn (Schedule $schedule) => $schedule->schedule_date->format('Y-m-d'))
                ->all()
        );
        $this->assertDatabaseCount('booking_vehicles', 1);
        $this->assertNotSame($oldScheduleIds, $response->json('data.schedules.*.id'));
    }

    public function test_update_adds_and_removes_buses(): void
    {
        $this->actingAsAdmin();

        $first = $this->makeVehicle('B-01');
        $second = $this->makeVehicle('B-02');
        $marketing = $this->makeCrew('kondektur');

        $booking = $this->createBooking($marketing, $first);

        $this->putJson("/api/v1/bookings/{$booking->id}", [
            'vehicles' => [
                ['vehicle_id' => $first->id, 'price' => 5000000],
                ['vehicle_id' => $second->id, 'price' => 5000000],
            ],
        ])->assertOk()
            ->assertJsonCount(2, 'data.vehicles')
            ->assertJsonPath('data.vehicles.1.dp_amount', 0)
            ->assertJsonCount(6, 'data.schedules');

        $this->assertDatabaseCount('booking_vehicles', 2);
        $this->assertSame(3, Schedule::where('vehicle_id', $first->id)->where('booking_id', $booking->id)->count());
        $this->assertSame(3, Schedule::where('vehicle_id', $second->id)->where('booking_id', $booking->id)->count());

        $this->putJson("/api/v1/bookings/{$booking->id}", [
            'vehicles' => [
                ['vehicle_id' => $second->id, 'price' => 5000000],
            ],
        ])->assertOk()
            ->assertJsonCount(1, 'data.vehicles')
            ->assertJsonCount(3, 'data.schedules');

        $this->assertDatabaseCount('booking_vehicles', 1);
        $this->assertSame(0, Schedule::where('vehicle_id', $first->id)->count());
        $this->assertSame(3, Schedule::where('vehicle_id', $second->id)->count());
    }

    public function test_update_crew_for_one_bus_updates_all_its_schedules(): void
    {
        $this->actingAsAdmin();

        $first = $this->makeVehicle('B-01');
        $second = $this->makeVehicle('B-02');
        $marketing = $this->makeCrew('kondektur');
        $driverA = $this->makeCrew('driver');
        $driverB = $this->makeCrew('driver');
        $newDriver = $this->makeCrew('driver');

        $booking = $this->createBooking($marketing, $first, [
            'vehicles' => [
                ['vehicle_id' => $first->id, 'driver_id' => $driverA->id],
                ['vehicle_id' => $second->id, 'driver_id' => $driverB->id],
            ],
        ]);

        $this->putJson("/api/v1/bookings/{$booking->id}", [
            'vehicles' => [
                ['vehicle_id' => $first->id, 'price' => 5000000, 'driver_id' => $newDriver->id],
                ['vehicle_id' => $second->id, 'price' => 5000000, 'driver_id' => $driverB->id],
            ],
        ])->assertOk();

        $this->assertSame(3, Schedule::where('vehicle_id', $first->id)->where('driver_id', $newDriver->id)->count());
        $this->assertSame(3, Schedule::where('vehicle_id', $second->id)->where('driver_id', $driverB->id)->count());
        $this->assertSame(0, Schedule::where('driver_id', $driverA->id)->count());
        $this->assertDatabaseHas('booking_vehicles', [
            'booking_id' => $booking->id,
            'vehicle_id' => $first->id,
            'driver_id' => $newDriver->id,
        ]);
    }

    public function test_update_price_dp_customer_marketing_and_notes(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');
        $newMarketing = $this->makeCrew('driver');

        $booking = $this->createBooking($marketing, $vehicle);

        $this->putJson("/api/v1/bookings/{$booking->id}", [
            'customer_name' => 'Budi',
            'customer_phone' => '081299998888',
            'marketing_id' => $newMarketing->id,
            'notes' => 'Updated',
            'vehicles' => [['vehicle_id' => $vehicle->id, 'price' => 7000000, 'dp_amount' => 7000000]],
        ])->assertOk()
            ->assertJsonPath('data.customer_name', 'Budi')
            ->assertJsonPath('data.marketing.id', $newMarketing->id)
            ->assertJsonPath('data.total_price', 7000000)
            ->assertJsonPath('data.dp_amount', 7000000)
            ->assertJsonPath('data.remaining_amount', 0)
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.notes', 'Updated');

        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'customer_name' => 'Budi',
            'marketing_id' => $newMarketing->id,
            'notes' => 'Updated',
        ]);
        $this->assertSame(3, Schedule::where('booking_id', $booking->id)->where('notes', 'Updated')->count());
    }

    public function test_reschedule_conflict_rolls_back_and_keeps_old_schedules(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');

        $booking = $this->createBooking($marketing, $vehicle);

        $this->createBooking($marketing, $vehicle, [
            'customer_name' => 'Budi',
            'customer_phone' => '081299998888',
            'start_date' => '2026-12-20',
            'end_date' => '2026-12-21',
        ]);

        $oldScheduleIds = Schedule::where('booking_id', $booking->id)->pluck('id')->sort()->values()->all();

        $this->putJson("/api/v1/bookings/{$booking->id}", [
            'start_date' => '2026-12-20',
            'end_date' => '2026-12-21',
        ])->assertStatus(422)->assertJsonValidationErrors('vehicles');

        $fresh = $booking->fresh();
        $this->assertSame('2026-12-10', $fresh->start_date->format('Y-m-d'));
        $this->assertSame('2026-12-12', $fresh->end_date->format('Y-m-d'));
        $this->assertSame(
            $oldScheduleIds,
            Schedule::where('booking_id', $booking->id)->pluck('id')->sort()->values()->all()
        );
        $this->assertSame(3, Schedule::where('booking_id', $booking->id)->count());
        $this->assertDatabaseCount('booking_vehicles', 2);
    }

    public function test_cancelled_booking_cannot_be_edited(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');

        $booking = $this->createBooking($marketing, $vehicle);

        $this->deleteJson("/api/v1/bookings/{$booking->id}")->assertOk();

        $this->putJson("/api/v1/bookings/{$booking->id}", ['customer_name' => 'Budi'])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertSame('Rina', $booking->fresh()->customer_name);
    }

    public function test_same_crew_on_two_buses_during_reschedule_is_rejected(): void
    {
        $this->actingAsAdmin();

        $first = $this->makeVehicle('B-01');
        $second = $this->makeVehicle('B-02');
        $marketing = $this->makeCrew('kondektur');
        $driver = $this->makeCrew('driver');

        $booking = $this->createBooking($marketing, $first);
        $oldScheduleIds = Schedule::where('booking_id', $booking->id)->pluck('id')->sort()->values()->all();

        $this->putJson("/api/v1/bookings/{$booking->id}", [
            'start_date' => '2026-12-20',
            'end_date' => '2026-12-21',
            'vehicles' => [
                ['vehicle_id' => $first->id, 'price' => 5000000, 'driver_id' => $driver->id],
                ['vehicle_id' => $second->id, 'price' => 5000000, 'driver_id' => $driver->id],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors('vehicles');

        $fresh = $booking->fresh();
        $this->assertSame('2026-12-10', $fresh->start_date->format('Y-m-d'));
        $this->assertSame('2026-12-12', $fresh->end_date->format('Y-m-d'));
        $this->assertSame(
            $oldScheduleIds,
            Schedule::where('booking_id', $booking->id)->pluck('id')->sort()->values()->all()
        );
        $this->assertSame(0, Schedule::where('vehicle_id', $second->id)->count());
    }

    public function test_header_edit_still_works_when_assigned_crew_becomes_inactive(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');
        $driver = $this->makeCrew('driver');

        $booking = $this->createBooking($marketing, $vehicle, [
            'vehicles' => [['vehicle_id' => $vehicle->id, 'driver_id' => $driver->id]],
        ]);

        $driver->update(['status' => 'inactive']);

        $this->putJson("/api/v1/bookings/{$booking->id}", [
            'customer_name' => 'Rina Inactive Crew',
        ])->assertOk()
            ->assertJsonPath('data.customer_name', 'Rina Inactive Crew')
            ->assertJsonPath('data.total_price', 5000000);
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

    public function test_settle_partial_dp_marks_all_vehicles_and_booking_paid(): void
    {
        $this->actingAsAdmin();

        $first = $this->makeVehicle('B-01');
        $second = $this->makeVehicle('B-02');
        $marketing = $this->makeCrew('kondektur');

        $booking = $this->createBooking($marketing, $first, [
            'vehicles' => [
                ['vehicle_id' => $first->id, 'price' => 5000000, 'dp_amount' => 1000000],
                ['vehicle_id' => $second->id, 'price' => 3000000, 'dp_amount' => 500000],
            ],
        ]);

        $this->assertSame('dp_paid', $booking->payment_status);
        $scheduleIds = Schedule::where('booking_id', $booking->id)->pluck('id')->sort()->values()->all();

        $this->postJson("/api/v1/bookings/{$booking->id}/settle")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Booking berhasil dilunasi.')
            ->assertJsonPath('data.id', $booking->id)
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.total_price', 8000000)
            ->assertJsonPath('data.dp_amount', 1500000)
            ->assertJsonPath('data.settlement_amount', 6500000)
            ->assertJsonPath('data.paid_amount', 8000000)
            ->assertJsonPath('data.remaining_amount', 0)
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.vehicles.0.dp_amount', 1000000)
            ->assertJsonPath('data.vehicles.0.settlement_amount', 4000000)
            ->assertJsonPath('data.vehicles.1.dp_amount', 500000)
            ->assertJsonPath('data.vehicles.1.settlement_amount', 2500000)
            ->assertJsonCount(6, 'data.schedules');

        $this->assertDatabaseHas('booking_vehicles', [
            'booking_id' => $booking->id,
            'vehicle_id' => $first->id,
            'dp_amount' => 1000000,
            'settlement_amount' => 4000000,
        ]);
        $this->assertDatabaseHas('booking_vehicles', [
            'booking_id' => $booking->id,
            'vehicle_id' => $second->id,
            'dp_amount' => 500000,
            'settlement_amount' => 2500000,
        ]);
        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'dp_amount' => 1500000,
            'settlement_amount' => 6500000,
            'status' => 'confirmed',
        ]);
        $this->assertSame(
            $scheduleIds,
            Schedule::where('booking_id', $booking->id)->pluck('id')->sort()->values()->all()
        );
        $this->assertSame(6, Schedule::where('booking_id', $booking->id)->where('status', 'booked')->count());
    }

    public function test_settle_preserves_dp_history_and_zeroes_remaining(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');

        $booking = $this->createBooking($marketing, $vehicle, [
            'vehicles' => [['vehicle_id' => $vehicle->id, 'price' => 5000000, 'dp_amount' => 1200000]],
        ]);

        $this->postJson("/api/v1/bookings/{$booking->id}/settle")->assertOk();

        $fresh = $booking->fresh();
        $this->assertSame(1200000, $fresh->dp_amount);
        $this->assertSame(3800000, $fresh->settlement_amount);
        $this->assertSame(5000000, $fresh->paid_amount);
        $this->assertSame(0, $fresh->remaining_amount);
        $this->assertSame('paid', $fresh->payment_status);

        $this->assertDatabaseHas('booking_vehicles', [
            'booking_id' => $booking->id,
            'vehicle_id' => $vehicle->id,
            'dp_amount' => 1200000,
            'settlement_amount' => 3800000,
        ]);
    }

    public function test_update_after_settle_keeps_settlement_history(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');

        $booking = $this->createBooking($marketing, $vehicle, [
            'vehicles' => [['vehicle_id' => $vehicle->id, 'price' => 5000000, 'dp_amount' => 1200000]],
        ]);

        $this->postJson("/api/v1/bookings/{$booking->id}/settle")->assertOk();

        $this->putJson("/api/v1/bookings/{$booking->id}", [
            'vehicles' => [['vehicle_id' => $vehicle->id, 'price' => 6000000]],
        ])->assertOk()
            ->assertJsonPath('data.total_price', 6000000)
            ->assertJsonPath('data.dp_amount', 1200000)
            ->assertJsonPath('data.settlement_amount', 3800000)
            ->assertJsonPath('data.paid_amount', 5000000)
            ->assertJsonPath('data.remaining_amount', 1000000)
            ->assertJsonPath('data.payment_status', 'dp_paid');

        $this->assertDatabaseHas('booking_vehicles', [
            'booking_id' => $booking->id,
            'vehicle_id' => $vehicle->id,
            'price' => 6000000,
            'dp_amount' => 1200000,
            'settlement_amount' => 3800000,
        ]);
    }

    public function test_settlement_amount_is_not_client_writable(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');

        $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $marketing->id,
            'settlement_amount' => 4000000,
            'vehicles' => [['vehicle_id' => $vehicle->id, 'dp_amount' => 1000000, 'settlement_amount' => 4000000]],
        ]))->assertCreated()
            ->assertJsonPath('data.settlement_amount', 0)
            ->assertJsonPath('data.vehicles.0.settlement_amount', 0);

        $this->assertDatabaseHas('bookings', ['settlement_amount' => 0]);
        $this->assertDatabaseHas('booking_vehicles', ['settlement_amount' => 0]);
    }

    public function test_settle_fully_paid_booking_is_idempotent(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');

        $booking = $this->createBooking($marketing, $vehicle, [
            'vehicles' => [['vehicle_id' => $vehicle->id, 'price' => 5000000, 'dp_amount' => 5000000]],
        ]);

        $scheduleIds = Schedule::where('booking_id', $booking->id)->pluck('id')->sort()->values()->all();

        $this->postJson("/api/v1/bookings/{$booking->id}/settle")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Booking sudah lunas.')
            ->assertJsonPath('data.dp_amount', 5000000)
            ->assertJsonPath('data.settlement_amount', 0)
            ->assertJsonPath('data.paid_amount', 5000000)
            ->assertJsonPath('data.remaining_amount', 0)
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.vehicles.0.dp_amount', 5000000)
            ->assertJsonPath('data.vehicles.0.settlement_amount', 0);

        $this->assertSame(
            $scheduleIds,
            Schedule::where('booking_id', $booking->id)->pluck('id')->sort()->values()->all()
        );
    }

    public function test_settle_cancelled_booking_is_rejected(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');

        $booking = $this->createBooking($marketing, $vehicle);

        $this->deleteJson("/api/v1/bookings/{$booking->id}")->assertOk();

        $this->postJson("/api/v1/bookings/{$booking->id}/settle")
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Booking sudah dibatalkan.');
    }

    public function test_settle_booking_without_price_is_rejected(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');

        $booking = $this->createBooking($marketing, $vehicle, [
            'vehicles' => [['vehicle_id' => $vehicle->id, 'price' => 0, 'dp_amount' => 0]],
        ]);

        $this->assertSame(0, $booking->total_price);

        $this->postJson("/api/v1/bookings/{$booking->id}/settle")
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Harga armada belum diisi.');

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'dp_amount' => 0]);
    }

    public function test_crew_cannot_settle_booking(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');

        $booking = $this->createBooking($marketing, $vehicle, [
            'vehicles' => [['vehicle_id' => $vehicle->id, 'price' => 5000000, 'dp_amount' => 1000000]],
        ]);

        $this->actingAsCrew();

        $this->postJson("/api/v1/bookings/{$booking->id}/settle")->assertForbidden();

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'dp_amount' => 1000000, 'settlement_amount' => 0]);
    }

    public function test_bulk_settle_settles_multiple_and_counts_already_paid(): void
    {
        $this->actingAsAdmin();

        $marketing = $this->makeCrew('kondektur');
        $first = $this->makeVehicle('B-01');
        $second = $this->makeVehicle('B-02');
        $third = $this->makeVehicle('B-03');

        $bookingA = $this->createBooking($marketing, $first, [
            'vehicles' => [['vehicle_id' => $first->id, 'price' => 5000000, 'dp_amount' => 1000000]],
        ]);
        $bookingB = $this->createBooking($marketing, $second, [
            'vehicles' => [['vehicle_id' => $second->id, 'price' => 3000000, 'dp_amount' => 0]],
        ]);
        $bookingC = $this->createBooking($marketing, $third, [
            'vehicles' => [['vehicle_id' => $third->id, 'price' => 2000000, 'dp_amount' => 2000000]],
        ]);

        $this->postJson('/api/v1/bookings/bulk-settle', [
            'booking_ids' => [$bookingA->id, $bookingB->id, $bookingC->id],
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', '2 booking berhasil dilunasi.')
            ->assertJsonPath('meta.settled', 2)
            ->assertJsonPath('meta.already_paid', 1)
            ->assertJsonCount(3, 'data');

        $this->assertSame(1000000, $bookingA->fresh()->dp_amount);
        $this->assertSame(0, $bookingB->fresh()->dp_amount);
        $this->assertSame(4000000, $bookingA->fresh()->settlement_amount);
        $this->assertSame(3000000, $bookingB->fresh()->settlement_amount);
        $this->assertSame('paid', $bookingA->fresh()->payment_status);
        $this->assertSame('paid', $bookingB->fresh()->payment_status);
        $this->assertSame('paid', $bookingC->fresh()->payment_status);
        $this->assertDatabaseHas('booking_vehicles', [
            'booking_id' => $bookingA->id,
            'dp_amount' => 1000000,
            'settlement_amount' => 4000000,
        ]);
        $this->assertDatabaseHas('booking_vehicles', [
            'booking_id' => $bookingB->id,
            'dp_amount' => 0,
            'settlement_amount' => 3000000,
        ]);
        $this->assertDatabaseHas('booking_vehicles', [
            'booking_id' => $bookingC->id,
            'dp_amount' => 2000000,
            'settlement_amount' => 0,
        ]);
    }

    public function test_bulk_settle_is_atomic_when_one_booking_is_invalid(): void
    {
        $this->actingAsAdmin();

        $marketing = $this->makeCrew('kondektur');
        $first = $this->makeVehicle('B-01');
        $second = $this->makeVehicle('B-02');

        $valid = $this->createBooking($marketing, $first, [
            'vehicles' => [['vehicle_id' => $first->id, 'price' => 5000000, 'dp_amount' => 1000000]],
        ]);
        $cancelled = $this->createBooking($marketing, $second, [
            'vehicles' => [['vehicle_id' => $second->id, 'price' => 3000000, 'dp_amount' => 0]],
        ]);
        $cancelled->update(['status' => 'cancelled']);

        $this->postJson('/api/v1/bookings/bulk-settle', [
            'booking_ids' => [$valid->id, $cancelled->id],
        ])->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertSame(1000000, $valid->fresh()->dp_amount);
        $this->assertSame(0, $valid->fresh()->settlement_amount);
        $this->assertSame('dp_paid', $valid->fresh()->payment_status);
        $this->assertDatabaseHas('booking_vehicles', [
            'booking_id' => $valid->id,
            'dp_amount' => 1000000,
            'settlement_amount' => 0,
        ]);
    }

    public function test_bulk_settle_validation_and_permission(): void
    {
        $this->actingAsAdmin();

        $this->postJson('/api/v1/bookings/bulk-settle', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('booking_ids');

        $this->postJson('/api/v1/bookings/bulk-settle', ['booking_ids' => [999999]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('booking_ids.0');

        $this->postJson('/api/v1/bookings/bulk-settle', ['booking_ids' => [1, 1]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('booking_ids.1');

        $this->actingAsCrew();

        $this->postJson('/api/v1/bookings/bulk-settle', ['booking_ids' => [1]])
            ->assertForbidden();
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

    public function test_create_booking_persists_passenger_count(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');

        $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $marketing->id,
            'passenger_count' => 35,
            'vehicles' => [['vehicle_id' => $vehicle->id]],
        ]))->assertCreated()
            ->assertJsonPath('data.passenger_count', 35);

        $this->assertDatabaseHas('bookings', [
            'passenger_count' => 35,
        ]);
    }

    public function test_update_booking_passenger_count(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');

        $booking = $this->createBooking($marketing, $vehicle);
        $this->assertNull($booking->passenger_count);

        $this->putJson("/api/v1/bookings/{$booking->id}", ['passenger_count' => 20])
            ->assertOk()
            ->assertJsonPath('data.passenger_count', 20);

        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'passenger_count' => 20,
        ]);
    }

    public function test_passenger_count_must_be_at_least_one(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');

        foreach ([0, -1] as $invalid) {
            $this->postJson('/api/v1/bookings', $this->payload([
                'marketing_id' => $marketing->id,
                'passenger_count' => $invalid,
                'vehicles' => [['vehicle_id' => $vehicle->id]],
            ]))->assertStatus(422)->assertJsonValidationErrors('passenger_count');
        }

        $this->assertDatabaseCount('bookings', 0);

        $booking = $this->createBooking($marketing, $vehicle);

        $this->putJson("/api/v1/bookings/{$booking->id}", ['passenger_count' => 0])
            ->assertStatus(422)
            ->assertJsonValidationErrors('passenger_count');
    }

    public function test_booking_stores_and_updates_pickup_point(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');

        $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $marketing->id,
            'pickup_point' => 'Terminal Kampung Rambutan',
            'vehicles' => [['vehicle_id' => $vehicle->id]],
        ]))->assertCreated()
            ->assertJsonPath('data.pickup_point', 'Terminal Kampung Rambutan');

        $booking = Booking::latest('id')->firstOrFail();

        $this->putJson("/api/v1/bookings/{$booking->id}", [
            'pickup_point' => 'Pool Karanganyar',
        ])->assertOk()
            ->assertJsonPath('data.pickup_point', 'Pool Karanganyar');

        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'pickup_point' => 'Pool Karanganyar',
        ]);
    }

    public function test_create_booking_with_facilities(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');
        $bantal = Facility::create(['name' => 'Bantal']);
        $selimut = Facility::create(['name' => 'Selimut']);

        $response = $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $marketing->id,
            'vehicles' => [['vehicle_id' => $vehicle->id]],
            'facility_ids' => [$selimut->id, $bantal->id],
        ]));

        $response->assertCreated()
            ->assertJsonCount(2, 'data.facilities')
            ->assertJsonPath('data.facilities.0.name', 'Bantal')
            ->assertJsonPath('data.facilities.1.name', 'Selimut');

        $bookingId = $response->json('data.id');

        $this->assertDatabaseHas('booking_facilities', ['booking_id' => $bookingId, 'facility_id' => $bantal->id]);
        $this->assertDatabaseHas('booking_facilities', ['booking_id' => $bookingId, 'facility_id' => $selimut->id]);
    }

    public function test_update_booking_syncs_facilities(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');
        $bantal = Facility::create(['name' => 'Bantal']);
        $selimut = Facility::create(['name' => 'Selimut']);

        $bookingId = $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $marketing->id,
            'vehicles' => [['vehicle_id' => $vehicle->id]],
            'facility_ids' => [$bantal->id],
        ]))->json('data.id');

        $this->putJson("/api/v1/bookings/{$bookingId}", ['facility_ids' => [$selimut->id]])
            ->assertOk()
            ->assertJsonCount(1, 'data.facilities')
            ->assertJsonPath('data.facilities.0.name', 'Selimut');

        $this->assertDatabaseMissing('booking_facilities', ['booking_id' => $bookingId, 'facility_id' => $bantal->id]);
        $this->assertDatabaseHas('booking_facilities', ['booking_id' => $bookingId, 'facility_id' => $selimut->id]);
    }

    public function test_update_without_facility_ids_preserves_facilities(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');
        $bantal = Facility::create(['name' => 'Bantal']);

        $bookingId = $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $marketing->id,
            'vehicles' => [['vehicle_id' => $vehicle->id]],
            'facility_ids' => [$bantal->id],
        ]))->json('data.id');

        $this->putJson("/api/v1/bookings/{$bookingId}", ['notes' => 'Catatan baru'])
            ->assertOk()
            ->assertJsonCount(1, 'data.facilities')
            ->assertJsonPath('data.facilities.0.name', 'Bantal');

        $this->assertDatabaseHas('booking_facilities', ['booking_id' => $bookingId, 'facility_id' => $bantal->id]);
    }

    public function test_invalid_or_inactive_facility_is_rejected(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');
        $inactive = Facility::create(['name' => 'Dispenser', 'is_active' => false]);

        $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $marketing->id,
            'vehicles' => [['vehicle_id' => $vehicle->id]],
            'facility_ids' => [$inactive->id],
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('facility_ids.0');

        $this->postJson('/api/v1/bookings', $this->payload([
            'marketing_id' => $marketing->id,
            'vehicles' => [['vehicle_id' => $vehicle->id]],
            'facility_ids' => [999],
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('facility_ids.0');

        $booking = $this->createBooking($marketing, $vehicle);

        $this->putJson("/api/v1/bookings/{$booking->id}", ['facility_ids' => [$inactive->id]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('facility_ids.0');

        $this->assertDatabaseCount('bookings', 1);
    }

    public function test_booking_code_is_generated_after_insert_and_unique(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $other = $this->makeVehicle('B-02');
        $marketing = $this->makeCrew('kondektur');

        $first = $this->createBooking($marketing, $vehicle);
        $second = $this->createBooking($marketing, $other);

        $this->assertSame('BK-20261210-0001', $first->booking_code);
        $this->assertSame('BK-20261210-0002', $second->booking_code);

        $this->getJson("/api/v1/bookings/{$first->id}")
            ->assertOk()
            ->assertJsonPath('data.booking_code', 'BK-20261210-0001');

        $this->getJson('/api/v1/bookings')
            ->assertOk()
            ->assertJsonPath('data.0.booking_code', 'BK-20261210-0002');
    }

    public function test_reschedule_recomputes_total_from_vehicle_prices(): void
    {
        $this->actingAsAdmin();

        $first = $this->makeVehicle('B-01');
        $second = $this->makeVehicle('B-02');
        $marketing = $this->makeCrew('kondektur');

        $booking = $this->createBooking($marketing, $first, [
            'vehicles' => [
                ['vehicle_id' => $first->id, 'price' => 5000000, 'dp_amount' => 1500000],
                ['vehicle_id' => $second->id, 'price' => 3000000, 'dp_amount' => 500000],
            ],
        ]);

        $this->assertSame(8000000, $booking->total_price);
        $this->assertSame(2000000, $booking->dp_amount);

        $this->putJson("/api/v1/bookings/{$booking->id}", [
            'start_date' => '2026-12-20',
            'end_date' => '2026-12-21',
            'vehicles' => [
                ['vehicle_id' => $first->id, 'price' => 5000000],
                ['vehicle_id' => $second->id, 'price' => 4000000],
            ],
        ])->assertOk()
            ->assertJsonPath('data.total_price', 9000000)
            ->assertJsonPath('data.dp_amount', 2000000)
            ->assertJsonPath('data.remaining_amount', 7000000)
            ->assertJsonCount(4, 'data.schedules');

        $this->assertDatabaseHas('booking_vehicles', [
            'booking_id' => $booking->id,
            'vehicle_id' => $first->id,
            'price' => 5000000,
            'dp_amount' => 1500000,
        ]);
        $this->assertDatabaseHas('booking_vehicles', [
            'booking_id' => $booking->id,
            'vehicle_id' => $second->id,
            'price' => 4000000,
            'dp_amount' => 500000,
        ]);
    }

    public function test_update_dp_per_armada_recomputes_booking_totals(): void
    {
        $this->actingAsAdmin();

        $first = $this->makeVehicle('B-01');
        $second = $this->makeVehicle('B-02');
        $marketing = $this->makeCrew('kondektur');

        $booking = $this->createBooking($marketing, $first, [
            'vehicles' => [
                ['vehicle_id' => $first->id, 'price' => 5000000, 'dp_amount' => 1000000],
                ['vehicle_id' => $second->id, 'price' => 3000000, 'dp_amount' => 500000],
            ],
        ]);

        $this->putJson("/api/v1/bookings/{$booking->id}", [
            'vehicles' => [
                ['vehicle_id' => $first->id, 'price' => 6000000, 'dp_amount' => 2000000],
                ['vehicle_id' => $second->id, 'price' => 4000000, 'dp_amount' => 1000000],
            ],
        ])->assertOk()
            ->assertJsonPath('data.total_price', 10000000)
            ->assertJsonPath('data.dp_amount', 3000000)
            ->assertJsonPath('data.remaining_amount', 7000000)
            ->assertJsonPath('data.payment_status', 'dp_paid')
            ->assertJsonPath('data.vehicles.0.dp_amount', 2000000)
            ->assertJsonPath('data.vehicles.1.dp_amount', 1000000);

        $this->assertDatabaseHas('booking_vehicles', [
            'booking_id' => $booking->id,
            'vehicle_id' => $first->id,
            'price' => 6000000,
            'dp_amount' => 2000000,
        ]);
        $this->assertDatabaseHas('booking_vehicles', [
            'booking_id' => $booking->id,
            'vehicle_id' => $second->id,
            'price' => 4000000,
            'dp_amount' => 1000000,
        ]);
    }

    public function test_update_rejects_dp_above_vehicle_price(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');

        $booking = $this->createBooking($marketing, $vehicle, [
            'vehicles' => [['vehicle_id' => $vehicle->id, 'dp_amount' => 1000000]],
        ]);

        $this->putJson("/api/v1/bookings/{$booking->id}", [
            'vehicles' => [['vehicle_id' => $vehicle->id, 'price' => 5000000, 'dp_amount' => 6000000]],
        ])->assertStatus(422)->assertJsonValidationErrors('vehicles.0.dp_amount');

        $this->assertDatabaseHas('booking_vehicles', [
            'booking_id' => $booking->id,
            'vehicle_id' => $vehicle->id,
            'dp_amount' => 1000000,
        ]);
    }

    public function test_index_sorts_by_start_date_or_created_at(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('kondektur');

        $this->createBooking($marketing, $vehicle);
        $this->createBooking($marketing, $vehicle, [
            'customer_name' => 'Budi',
            'start_date' => '2027-01-05',
            'end_date' => '2027-01-06',
        ]);

        $this->getJson('/api/v1/bookings?sort=start_date&direction=asc')
            ->assertOk()
            ->assertJsonPath('data.0.customer_name', 'Rina')
            ->assertJsonPath('data.1.customer_name', 'Budi');

        $this->getJson('/api/v1/bookings?sort=start_date&direction=desc')
            ->assertOk()
            ->assertJsonPath('data.0.customer_name', 'Budi');

        $this->getJson('/api/v1/bookings?sort=created_at&direction=asc')
            ->assertOk()
            ->assertJsonPath('data.0.customer_name', 'Rina')
            ->assertJsonPath('data.1.customer_name', 'Budi');

        $this->getJson('/api/v1/bookings?sort=invalid')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');

        $this->getJson('/api/v1/bookings?direction=invalid')
            ->assertStatus(422)
            ->assertJsonValidationErrors('direction');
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
        $payload = array_merge([
            'customer_name' => 'Rina',
            'customer_phone' => '081211112222',
            'customer_email' => 'rina@example.com',
            'customer_address' => 'Jl. Contoh No. 1',
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-12',
            'departure_time' => '08:00',
            'destination' => 'Bandung',
            'notes' => 'Trip keluarga',
        ], $overrides);

        $payload['vehicles'] = array_map(
            fn (array $vehicle) => $vehicle + ['price' => 5000000],
            $payload['vehicles'] ?? []
        );

        return $payload;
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
