<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Crew;
use App\Models\PublicScheduleSetting;
use App\Models\Schedule;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleType;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PublicScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        Carbon::setTestNow(Carbon::parse('2026-12-01 09:00:00', 'Asia/Jakarta'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_public_access_defaults_to_today_and_hides_crew_without_sensitive_fields(): void
    {
        $vehicle = $this->makeVehicle('B-01');
        $driver = $this->makeCrew('driver', [
            'nik' => '3273000000000001',
            'phone' => '081200000001',
            'sim_number' => 'SIM-SECRET-01',
            'sim_type' => 'B1',
            'sim_expires_at' => '2027-01-31',
            'address' => 'Jl. Rahasia No. 1',
        ]);
        $kondektur = $this->makeCrew('kondektur');

        $schedule = Schedule::create([
            'vehicle_id' => $vehicle->id,
            'schedule_date' => '2026-12-01',
            'departure_time' => '08:00',
            'destination' => 'Bandung',
            'status' => 'ready',
            'driver_id' => $driver->id,
            'kondektur_id' => $kondektur->id,
            'notes' => 'Catatan internal',
        ]);

        $response = $this->getJson('/api/v1/public/schedules')->assertOk();

        $response->assertJsonPath('success', true)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.last_page', 1)
            ->assertJsonPath('meta.per_page', 50)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.show_crew', false)
            ->assertJsonPath('meta.date', null)
            ->assertJsonPath('meta.from', null)
            ->assertJsonPath('meta.to', null)
            ->assertJsonPath('data.0.id', $schedule->id)
            ->assertJsonPath('data.0.schedule_date', '2026-12-01')
            ->assertJsonPath('data.0.departure_time', '08:00')
            ->assertJsonPath('data.0.destination', 'Bandung')
            ->assertJsonPath('data.0.status', 'ready')
            ->assertJsonPath('data.0.vehicle.id', $vehicle->id)
            ->assertJsonPath('data.0.vehicle.code', 'B-01')
            ->assertJsonPath('data.0.vehicle.name', 'Bus B-01')
            ->assertJsonPath('data.0.vehicle.plate_number', 'B B01 XY')
            ->assertJsonPath('data.0.vehicle.seat_capacity', 40)
            ->assertJsonPath('data.0.vehicle.vehicle_type.id', $vehicle->vehicle_type_id)
            ->assertJsonPath('data.0.vehicle.vehicle_type.name', 'Bus')
            ->assertJsonPath('data.0.vehicle.thumbnail_url', null);

        $item = $response->json('data.0');

        $this->assertSame(
            ['id', 'schedule_date', 'departure_time', 'destination', 'status', 'vehicle'],
            array_keys($item)
        );
        $this->assertSame(
            ['id', 'code', 'name', 'plate_number', 'seat_capacity', 'vehicle_type', 'thumbnail_url'],
            array_keys($item['vehicle'])
        );

        $content = $response->getContent();
        $this->assertStringNotContainsString('Catatan internal', $content);
        $this->assertStringNotContainsString('3273000000000001', $content);
        $this->assertStringNotContainsString('081200000001', $content);
        $this->assertStringNotContainsString('SIM-SECRET-01', $content);
        $this->assertStringNotContainsString('Jl. Rahasia', $content);
    }

    public function test_show_crew_true_exposes_only_driver_and_kondektur_id_and_name(): void
    {
        PublicScheduleSetting::current()->update(['show_crew' => true]);

        $assignedVehicle = $this->makeVehicle('B-01');
        $unassignedVehicle = $this->makeVehicle('B-02');
        $driver = $this->makeCrew('driver');
        $kondektur = $this->makeCrew('kondektur');

        $assigned = Schedule::create([
            'vehicle_id' => $assignedVehicle->id,
            'schedule_date' => '2026-12-01',
            'departure_time' => '08:00',
            'driver_id' => $driver->id,
            'kondektur_id' => $kondektur->id,
        ]);

        $unassigned = Schedule::create([
            'vehicle_id' => $unassignedVehicle->id,
            'schedule_date' => '2026-12-01',
            'departure_time' => '09:00',
        ]);

        $response = $this->getJson('/api/v1/public/schedules')->assertOk();

        $response->assertJsonPath('meta.show_crew', true);

        $items = collect($response->json('data'))->keyBy('id');

        $this->assertSame(['id' => $driver->id, 'name' => $driver->name], $items[$assigned->id]['driver']);
        $this->assertSame(['id' => $kondektur->id, 'name' => $kondektur->name], $items[$assigned->id]['kondektur']);
        $this->assertNull($items[$unassigned->id]['driver']);
        $this->assertNull($items[$unassigned->id]['kondektur']);
    }

    public function test_date_filter_and_from_to_range_filter(): void
    {
        $vehicle = $this->makeVehicle('B-01');

        $dates = ['2026-11-30', '2026-12-01', '2026-12-02', '2026-12-04'];

        foreach ($dates as $date) {
            Schedule::create([
                'vehicle_id' => $vehicle->id,
                'schedule_date' => $date,
            ]);
        }

        $single = $this->getJson('/api/v1/public/schedules?date=2026-12-02')->assertOk();
        $single->assertJsonPath('meta.date', '2026-12-02')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.schedule_date', '2026-12-02');

        $range = $this->getJson('/api/v1/public/schedules?from=2026-12-01&to=2026-12-02')->assertOk();
        $range->assertJsonPath('meta.from', '2026-12-01')
            ->assertJsonPath('meta.to', '2026-12-02')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.schedule_date', '2026-12-01')
            ->assertJsonPath('data.1.schedule_date', '2026-12-02');

        $this->getJson('/api/v1/public/schedules?date=2026-11-30&from=2026-11-30&to=2026-12-02')
            ->assertStatus(422)
            ->assertJsonValidationErrors('date');

        $this->getJson('/api/v1/public/schedules?from=2026-12-01')
            ->assertStatus(422)
            ->assertJsonValidationErrors('to');

        $this->getJson('/api/v1/public/schedules?to=2026-12-02')
            ->assertStatus(422)
            ->assertJsonValidationErrors('from');

        $this->getJson('/api/v1/public/schedules?from=2026-12-04&to=2026-12-01')
            ->assertStatus(422)
            ->assertJsonValidationErrors('to');
    }

    public function test_admin_can_read_and_update_show_crew_setting(): void
    {
        $this->actingAsAdmin();

        $this->getJson('/api/v1/settings/public-schedule')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.show_crew', false);

        $this->putJson('/api/v1/settings/public-schedule', ['show_crew' => true])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Pengaturan jadwal publik berhasil diperbarui.')
            ->assertJsonPath('data.show_crew', true);

        $this->assertTrue(PublicScheduleSetting::current()->show_crew);

        $this->getJson('/api/v1/settings/public-schedule')
            ->assertOk()
            ->assertJsonPath('data.show_crew', true);

        $this->putJson('/api/v1/settings/public-schedule', ['show_crew' => 'sometimes'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('show_crew');

        $this->putJson('/api/v1/settings/public-schedule', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('show_crew');
    }

    public function test_crew_role_cannot_access_setting_endpoints(): void
    {
        $this->actingAsCrew();

        $this->getJson('/api/v1/settings/public-schedule')->assertForbidden();
        $this->putJson('/api/v1/settings/public-schedule', ['show_crew' => true])->assertForbidden();
    }

    public function test_guest_gets_unauthorized_on_setting_endpoints(): void
    {
        $this->getJson('/api/v1/settings/public-schedule')->assertUnauthorized();
        $this->putJson('/api/v1/settings/public-schedule', ['show_crew' => true])->assertUnauthorized();
    }

    public function test_booked_schedule_exposes_vehicle_thumbnail_but_hides_booking_data(): void
    {
        PublicScheduleSetting::current()->update(['show_crew' => true]);

        $vehicle = $this->makeVehicle('B-01');
        $driver = $this->makeCrew('driver');
        $kondektur = $this->makeCrew('kondektur');
        $marketing = $this->makeCrew('kondektur');

        $booking = Booking::create([
            'customer_name' => 'Rina Rahasia',
            'customer_phone' => '081299990000',
            'marketing_id' => $marketing->id,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-01',
            'total_price' => 5000000,
            'dp_amount' => 1000000,
            'status' => 'confirmed',
        ]);

        $bookingVehicle = $booking->vehicles()->create([
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'kondektur_id' => $kondektur->id,
        ]);

        Schedule::create([
            'vehicle_id' => $vehicle->id,
            'booking_id' => $booking->id,
            'booking_vehicle_id' => $bookingVehicle->id,
            'schedule_date' => '2026-12-01',
            'status' => 'booked',
            'departure_time' => '08:00',
            'destination' => 'Bandung',
            'driver_id' => $driver->id,
            'kondektur_id' => $kondektur->id,
        ]);

        $response = $this->getJson('/api/v1/public/schedules')->assertOk();

        $response->assertJsonPath('data.0.status', 'booked')
            ->assertJsonPath('data.0.vehicle.thumbnail_url', null)
            ->assertJsonPath('data.0.driver.id', $driver->id)
            ->assertJsonPath('data.0.kondektur.id', $kondektur->id);

        $this->assertArrayHasKey('thumbnail_url', $response->json('data.0.vehicle'));

        $content = $response->getContent();
        $this->assertStringNotContainsString('Rina Rahasia', $content);
        $this->assertStringNotContainsString('081299990000', $content);
        $this->assertStringNotContainsString('5000000', $content);
        $this->assertStringNotContainsString('marketing', $content);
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
