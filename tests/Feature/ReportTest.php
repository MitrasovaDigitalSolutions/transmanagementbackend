<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingVehicle;
use App\Models\Crew;
use App\Models\Facility;
use App\Models\Schedule;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleType;
use Carbon\CarbonPeriod;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->actingAsAdmin();
    }

    public function test_vehicle_report_rows_totals_and_booking_details(): void
    {
        $models = $this->scenario();

        $response = $this->getJson('/api/v1/reports/vehicles?from=2026-12-01&to=2026-12-31');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.period.from', '2026-12-01')
            ->assertJsonPath('data.period.to', '2026-12-31')
            ->assertJsonPath('data.period.date_basis', 'start_date')
            ->assertJsonPath('data.totals.vehicles', 3)
            ->assertJsonPath('data.totals.bookings', 4)
            ->assertJsonPath('data.totals.cancelled', 1)
            ->assertJsonPath('data.totals.gross_booking_value', 16000000)
            ->assertJsonPath('data.totals.dp_amount', 6500000)
            ->assertJsonPath('data.totals.settlement_amount', 1000000)
            ->assertJsonPath('data.totals.paid_amount', 7500000)
            ->assertJsonPath('data.totals.outstanding', 8500000);

        $data = $response->json('data');
        $this->assertCount(3, $data['rows']);
        $this->assertSame(
            ['B-01', 'B-02', 'E-01'],
            array_column(array_column($data['rows'], 'vehicle'), 'code')
        );

        $v1 = collect($data['rows'])->firstWhere('vehicle.code', 'B-01');
        $this->assertSame($models['v1']->id, $v1['vehicle']['id']);
        $this->assertSame('Bus', $v1['vehicle']['vehicle_type']['name']);
        $this->assertSame(40, $v1['vehicle']['seat_capacity']);
        $this->assertSame(3, $v1['bookings']);
        $this->assertSame(0, $v1['cancelled']);
        $this->assertSame(5, $v1['booked_days']);
        $this->assertSame(16.13, $v1['utilization_pct']);
        $this->assertSame(12000000, $v1['gross_booking_value']);
        $this->assertSame(3500000, $v1['dp_amount']);
        $this->assertSame(1000000, $v1['settlement_amount']);
        $this->assertSame(4500000, $v1['paid_amount']);
        $this->assertSame(7500000, $v1['outstanding']);
        $this->assertSame(5, $v1['driver_days']);
        $this->assertSame(4, $v1['kondektur_days']);
        $this->assertCount(3, $v1['bookings_detail']);

        $detail = collect($v1['bookings_detail'])->firstWhere('booking_code', 'BK-20261220-0005');
        $this->assertSame('Eka', $detail['customer_name']);
        $this->assertSame('Mita', $detail['marketing']['name']);
        $this->assertSame(4000000, $detail['price']);
        $this->assertSame(1000000, $detail['dp_amount']);
        $this->assertSame(0, $detail['settlement_amount']);
        $this->assertSame(1000000, $detail['paid_amount']);
        $this->assertSame(3000000, $detail['remaining_amount']);
        $this->assertSame(['2026-12-20', '2026-12-21'], $detail['schedule_dates']);

        $v2 = collect($data['rows'])->firstWhere('vehicle.code', 'E-01');
        $this->assertSame(2, $v2['bookings']);
        $this->assertSame(3, $v2['booked_days']);
        $this->assertSame(9.68, $v2['utilization_pct']);
        $this->assertSame(4000000, $v2['gross_booking_value']);
        $this->assertSame(3000000, $v2['dp_amount']);
        $this->assertSame(3000000, $v2['paid_amount']);
        $this->assertSame(1000000, $v2['outstanding']);
        $this->assertSame(0, $v2['driver_days']);
        $this->assertSame(3, $v2['kondektur_days']);

        $v3 = collect($data['rows'])->firstWhere('vehicle.code', 'B-02');
        $this->assertSame(0, $v3['bookings']);
        $this->assertSame(1, $v3['cancelled']);
        $this->assertSame(0, $v3['booked_days']);
        $this->assertSame(0, $v3['utilization_pct']);
        $this->assertSame(0, $v3['gross_booking_value']);
        $this->assertCount(1, $v3['bookings_detail']);
        $this->assertSame('cancelled', $v3['bookings_detail'][0]['status']);
        $this->assertSame(1000000, $v3['bookings_detail'][0]['price']);
    }

    public function test_vehicle_report_skips_non_active_vehicles_unless_filtered(): void
    {
        $models = $this->scenario();

        $default = $this->getJson('/api/v1/reports/vehicles?from=2026-12-01&to=2026-12-31&include_bookings=false');
        $default->assertOk();
        $this->assertNotContains(
            $models['v4']->id,
            array_column(array_column($default->json('data.rows'), 'vehicle'), 'id')
        );
        $this->assertArrayNotHasKey('bookings_detail', $default->json('data.rows.0'));

        $filtered = $this->getJson("/api/v1/reports/vehicles?from=2026-12-01&to=2026-12-31&vehicle_id={$models['v4']->id}");
        $filtered->assertOk()
            ->assertJsonPath('data.totals.vehicles', 1)
            ->assertJsonCount(1, 'data.rows')
            ->assertJsonPath('data.rows.0.vehicle.id', $models['v4']->id)
            ->assertJsonPath('data.rows.0.bookings', 0)
            ->assertJsonPath('data.rows.0.cancelled', 0);
    }

    public function test_marketing_report_rows_totals_and_booking_details(): void
    {
        $models = $this->scenario();

        $response = $this->getJson('/api/v1/reports/marketing?from=2026-12-01&to=2026-12-31');

        $response->assertOk()
            ->assertJsonPath('data.period.date_basis', 'start_date')
            ->assertJsonPath('data.totals.bookings', 4)
            ->assertJsonPath('data.totals.cancelled', 1)
            ->assertJsonPath('data.totals.gross_booking_value', 16000000)
            ->assertJsonPath('data.totals.dp_amount', 6500000)
            ->assertJsonPath('data.totals.settlement_amount', 1000000)
            ->assertJsonPath('data.totals.paid_amount', 7500000)
            ->assertJsonPath('data.totals.outstanding', 8500000)
            ->assertJsonPath('data.totals.passengers', 65);

        $data = $response->json('data');
        $this->assertCount(2, $data['rows']);
        $this->assertSame(['Budi', 'Mita'], array_column(array_column($data['rows'], 'marketing'), 'name'));

        $mita = collect($data['rows'])->firstWhere('marketing.name', 'Mita');
        $this->assertSame($models['m1']->id, $mita['marketing']['id']);
        $this->assertSame(3, $mita['bookings']);
        $this->assertSame(0, $mita['cancelled']);
        $this->assertSame(14000000, $mita['gross_booking_value']);
        $this->assertSame(4500000, $mita['dp_amount']);
        $this->assertSame(1000000, $mita['settlement_amount']);
        $this->assertSame(5500000, $mita['paid_amount']);
        $this->assertSame(8500000, $mita['outstanding']);
        $this->assertSame(4666667, $mita['average_booking_value']);
        $this->assertSame(60, $mita['passengers']);
        $this->assertSame(1, $mita['unique_customers']);
        $this->assertCount(3, $mita['bookings_detail']);

        $multi = collect($mita['bookings_detail'])->firstWhere('booking_code', 'BK-20261220-0005');
        $this->assertSame(6000000, $multi['total_price']);
        $this->assertSame(2000000, $multi['dp_amount']);
        $this->assertSame(2000000, $multi['paid_amount']);
        $this->assertSame(4000000, $multi['remaining_amount']);
        $this->assertSame(20, $multi['passenger_count']);
        $this->assertCount(2, $multi['vehicles']);
        $this->assertSame(['B-01', 'E-01'], array_column($multi['vehicles'], 'code'));
        $this->assertSame(4000000, $multi['vehicles'][0]['price']);
        $this->assertSame(['AC', 'WiFi'], array_column($multi['facilities'], 'name'));

        $budi = collect($data['rows'])->firstWhere('marketing.name', 'Budi');
        $this->assertSame(1, $budi['bookings']);
        $this->assertSame(1, $budi['cancelled']);
        $this->assertSame(2000000, $budi['gross_booking_value']);
        $this->assertSame(0, $budi['outstanding']);
        $this->assertSame(2000000, $budi['average_booking_value']);
        $this->assertSame(5, $budi['passengers']);
        $this->assertSame(0, $budi['unique_customers']);
        $this->assertCount(2, $budi['bookings_detail']);
        $this->assertSame(
            ['cancelled', 'confirmed'],
            collect($budi['bookings_detail'])->pluck('status')->sort()->values()->all()
        );
    }

    public function test_marketing_report_omits_details_when_disabled(): void
    {
        $this->scenario();

        $this->getJson('/api/v1/reports/marketing?from=2026-12-01&to=2026-12-31&include_bookings=false')
            ->assertOk()
            ->assertJsonMissingPath('data.rows.0.bookings_detail');
    }

    public function test_filters_by_vehicle_type_status_and_marketing(): void
    {
        $models = $this->scenario();

        $elf = $this->getJson("/api/v1/reports/vehicles?from=2026-12-01&to=2026-12-31&vehicle_type_id={$models['elf']->id}");
        $elf->assertOk()
            ->assertJsonPath('data.totals.vehicles', 1)
            ->assertJsonPath('data.totals.bookings', 2)
            ->assertJsonPath('data.totals.gross_booking_value', 4000000)
            ->assertJsonPath('data.rows.0.vehicle.code', 'E-01');

        $single = $this->getJson("/api/v1/reports/vehicles?from=2026-12-01&to=2026-12-31&vehicle_id={$models['v1']->id}");
        $single->assertOk()
            ->assertJsonPath('data.totals.vehicles', 1)
            ->assertJsonPath('data.totals.bookings', 3)
            ->assertJsonPath('data.totals.gross_booking_value', 12000000);

        $cancelled = $this->getJson('/api/v1/reports/vehicles?from=2026-12-01&to=2026-12-31&status=cancelled');
        $cancelled->assertOk()
            ->assertJsonPath('data.totals.bookings', 0)
            ->assertJsonPath('data.totals.cancelled', 1)
            ->assertJsonPath('data.totals.gross_booking_value', 0)
            ->assertJsonPath('data.totals.outstanding', 0);
        $this->assertSame(1, collect($cancelled->json('data.rows'))->sum(fn (array $row) => $row['cancelled']));
        $this->assertSame(0, collect($cancelled->json('data.rows'))->sum(fn (array $row) => $row['bookings']));

        $marketing = $this->getJson("/api/v1/reports/marketing?from=2026-12-01&to=2026-12-31&marketing_id={$models['m1']->id}");
        $marketing->assertOk()
            ->assertJsonCount(1, 'data.rows')
            ->assertJsonPath('data.rows.0.marketing.id', $models['m1']->id)
            ->assertJsonPath('data.totals.bookings', 3)
            ->assertJsonPath('data.totals.gross_booking_value', 14000000);

        $cancelledMarketing = $this->getJson('/api/v1/reports/marketing?from=2026-12-01&to=2026-12-31&status=cancelled');
        $cancelledMarketing->assertOk()
            ->assertJsonCount(1, 'data.rows')
            ->assertJsonPath('data.rows.0.marketing.name', 'Budi')
            ->assertJsonPath('data.rows.0.bookings', 0)
            ->assertJsonPath('data.rows.0.cancelled', 1)
            ->assertJsonPath('data.rows.0.gross_booking_value', 0);
    }

    public function test_empty_period_returns_zero_totals(): void
    {
        $this->scenario();

        $vehicles = $this->getJson('/api/v1/reports/vehicles?from=2027-01-01&to=2027-01-31');
        $vehicles->assertOk()
            ->assertJsonPath('data.totals.vehicles', 3)
            ->assertJsonPath('data.totals.bookings', 0)
            ->assertJsonPath('data.totals.cancelled', 0)
            ->assertJsonPath('data.totals.gross_booking_value', 0)
            ->assertJsonPath('data.totals.paid_amount', 0)
            ->assertJsonPath('data.totals.outstanding', 0);
        $this->assertSame(0, collect($vehicles->json('data.rows'))->sum('bookings'));
        $this->assertSame([], collect($vehicles->json('data.rows'))->first()['bookings_detail']);

        $marketing = $this->getJson('/api/v1/reports/marketing?from=2027-01-01&to=2027-01-31');
        $marketing->assertOk()
            ->assertJsonPath('data.totals.bookings', 0)
            ->assertJsonPath('data.totals.gross_booking_value', 0)
            ->assertJsonPath('data.rows', []);
    }

    public function test_validation_and_access_rules(): void
    {
        $this->getJson('/api/v1/reports/vehicles?from=2026-12-31&to=2026-12-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');

        $this->getJson('/api/v1/reports/marketing?from=2026-12-31&to=2026-12-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');

        $this->getJson('/api/v1/reports/vehicles?from=2026-12-01&to=2026-12-31&vehicle_id=999')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('vehicle_id');

        $this->getJson('/api/v1/reports/vehicles?from=2026-12-01&to=2026-12-31&vehicle_type_id=999')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('vehicle_type_id');

        $this->getJson('/api/v1/reports/marketing?from=2026-12-01&to=2026-12-31&marketing_id=999')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('marketing_id');

        $this->getJson('/api/v1/reports/vehicles?from=2026-12-01&to=2026-12-31&status=pending')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $crew = User::factory()->create();
        $crew->assignRole('crew');
        Sanctum::actingAs($crew);

        $this->getJson('/api/v1/reports/vehicles')->assertForbidden();
        $this->getJson('/api/v1/reports/marketing')->assertForbidden();
    }

    public function test_guest_cannot_access_reports(): void
    {
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/reports/vehicles')->assertUnauthorized();
        $this->getJson('/api/v1/reports/marketing')->assertUnauthorized();
    }

    private function scenario(): array
    {
        $bus = VehicleType::create(['name' => 'Bus']);
        $elf = VehicleType::create(['name' => 'Elf']);

        $m1 = Crew::create(['name' => 'Mita', 'status' => 'active']);
        $m2 = Crew::create(['name' => 'Budi', 'status' => 'active']);
        $driver = Crew::create(['name' => 'Pak Joko', 'status' => 'active']);
        $kondektur = Crew::create(['name' => 'Mas Adi', 'status' => 'active']);

        $v1 = $this->makeVehicle($bus, 'B-01');
        $v2 = $this->makeVehicle($elf, 'E-01');
        $v3 = $this->makeVehicle($bus, 'B-02');
        $v4 = $this->makeVehicle($bus, 'B-03', 'inactive');

        $f1 = Facility::create(['name' => 'AC', 'is_active' => true]);
        $f2 = Facility::create(['name' => 'WiFi', 'is_active' => true]);

        $b1 = $this->makeBooking('2026-12-01', '2026-12-02', 'BK-20261201-0001', $m1->id, 'Andi', '0811', [
            ['vehicle_id' => $v1->id, 'price' => 5000000, 'dp' => 2000000, 'settlement' => 1000000],
        ], ['passenger_count' => 30, 'destination' => 'Bandung'], [$f1->id], [
            ['vehicle_id' => $v1->id, 'driver_id' => $driver->id, 'kondektur_id' => $kondektur->id],
        ]);

        $b2 = $this->makeBooking('2026-12-05', '2026-12-05', 'BK-20261205-0002', $m1->id, 'Bella', ' 0811 ', [
            ['vehicle_id' => $v1->id, 'price' => 3000000, 'dp' => 500000],
        ], ['passenger_count' => 10, 'destination' => 'Bandung'], [], [
            ['vehicle_id' => $v1->id, 'driver_id' => $driver->id],
        ]);

        $b3 = $this->makeBooking('2026-12-10', '2026-12-10', 'BK-20261210-0003', $m2->id, 'Citra', '-', [
            ['vehicle_id' => $v2->id, 'price' => 2000000, 'dp' => 2000000],
        ], ['passenger_count' => 5, 'destination' => 'Surabaya'], [], [
            ['vehicle_id' => $v2->id, 'kondektur_id' => $kondektur->id],
        ]);

        $b4 = $this->makeBooking('2026-12-12', '2026-12-12', 'BK-20261212-0004', $m2->id, 'Dodi', '0812', [
            ['vehicle_id' => $v3->id, 'price' => 1000000, 'dp' => 100000],
        ], ['passenger_count' => 4, 'destination' => 'Malang', 'status' => 'cancelled'], [], []);

        $b5 = $this->makeBooking('2026-12-20', '2026-12-21', 'BK-20261220-0005', $m1->id, 'Eka', '', [
            ['vehicle_id' => $v1->id, 'price' => 4000000, 'dp' => 1000000],
            ['vehicle_id' => $v2->id, 'price' => 2000000, 'dp' => 1000000],
        ], ['passenger_count' => 20, 'destination' => 'Yogyakarta'], [$f1->id, $f2->id], [
            ['vehicle_id' => $v1->id, 'driver_id' => $driver->id, 'kondektur_id' => $kondektur->id],
            ['vehicle_id' => $v2->id, 'kondektur_id' => $kondektur->id],
        ]);

        return compact(
            'bus', 'elf', 'm1', 'm2', 'driver', 'kondektur', 'v1', 'v2', 'v3', 'v4', 'f1', 'f2',
            'b1', 'b2', 'b3', 'b4', 'b5'
        );
    }

    private function makeBooking(
        string $start,
        string $end,
        string $code,
        int $marketingId,
        string $customerName,
        string $customerPhone,
        array $vehicles,
        array $overrides = [],
        array $facilityIds = [],
        array $crew = [],
    ): Booking {
        $rows = array_map(fn (array $vehicle) => [
            'vehicle_id' => $vehicle['vehicle_id'],
            'price' => (int) $vehicle['price'],
            'dp_amount' => (int) ($vehicle['dp'] ?? 0),
            'settlement_amount' => (int) ($vehicle['settlement'] ?? 0),
        ], $vehicles);

        $booking = Booking::create($overrides + [
            'booking_code' => $code,
            'customer_name' => $customerName,
            'customer_phone' => $customerPhone,
            'marketing_id' => $marketingId,
            'start_date' => $start,
            'end_date' => $end,
            'destination' => 'Bandung',
            'passenger_count' => 1,
            'total_price' => array_sum(array_column($rows, 'price')),
            'dp_amount' => array_sum(array_column($rows, 'dp_amount')),
            'settlement_amount' => array_sum(array_column($rows, 'settlement_amount')),
            'status' => 'confirmed',
        ]);

        $period = CarbonPeriod::create($booking->start_date, $booking->end_date);
        $crewByVehicle = collect($crew)->keyBy('vehicle_id');

        foreach ($rows as $row) {
            $bookingVehicle = BookingVehicle::create($row + ['booking_id' => $booking->id]);
            $assignment = $crewByVehicle->get($row['vehicle_id'], []);

            if ($booking->status !== 'confirmed') {
                continue;
            }

            foreach ($period as $date) {
                Schedule::create([
                    'vehicle_id' => $row['vehicle_id'],
                    'booking_id' => $booking->id,
                    'booking_vehicle_id' => $bookingVehicle->id,
                    'schedule_date' => $date->toDateString(),
                    'status' => 'booked',
                    'destination' => $booking->destination,
                    'driver_id' => $assignment['driver_id'] ?? null,
                    'kondektur_id' => $assignment['kondektur_id'] ?? null,
                ]);
            }
        }

        if ($facilityIds !== []) {
            $booking->facilities()->sync($facilityIds);
        }

        return $booking;
    }

    private function makeVehicle(VehicleType $type, string $code, string $status = 'active'): Vehicle
    {
        return Vehicle::create([
            'vehicle_type_id' => $type->id,
            'code' => $code,
            'name' => "{$type->name} {$code}",
            'plate_number' => 'B '.str_replace('-', '', $code).' XY',
            'seat_capacity' => 40,
            'status' => $status,
        ]);
    }

    private function actingAsAdmin(): void
    {
        $user = User::factory()->create();
        $user->assignRole('admin');
        Sanctum::actingAs($user);
    }
}
