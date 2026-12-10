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
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AnalyticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->actingAsAdmin();
    }

    public function test_overview_kpi_uses_confirmed_paid_position(): void
    {
        $this->scenario();

        $response = $this->getJson('/api/v1/analytics/overview?from=2026-12-01&to=2026-12-31');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.period.from', '2026-12-01')
            ->assertJsonPath('data.period.to', '2026-12-31')
            ->assertJsonPath('data.period.granularity', 'day')
            ->assertJsonPath('data.period.date_basis', 'start_date')
            ->assertJsonPath('data.kpi.bookings_total', 5)
            ->assertJsonPath('data.kpi.bookings_confirmed', 4)
            ->assertJsonPath('data.kpi.bookings_cancelled', 1)
            ->assertJsonPath('data.kpi.gross_booking_value', 16000000)
            ->assertJsonPath('data.kpi.revenue', 7500000)
            ->assertJsonPath('data.kpi.outstanding', 8500000)
            ->assertJsonPath('data.kpi.average_booking_value', 4000000)
            ->assertJsonPath('data.kpi.passengers', 65)
            ->assertJsonPath('data.kpi.fleet_utilization_pct', 7.53);
    }

    public function test_trend_by_day_week_and_month(): void
    {
        $this->scenario();

        $day = $this->getJson('/api/v1/analytics/overview?from=2026-12-01&to=2026-12-31')->json('data.trend');
        $this->assertCount(31, $day);

        $first = collect($day)->firstWhere('period', '2026-12-01');
        $this->assertSame(1, $first['bookings']);
        $this->assertSame(5000000, $first['gross_booking_value']);
        $this->assertSame(3000000, $first['revenue']);
        $this->assertSame(2000000, $first['outstanding']);

        $cancelled = collect($day)->firstWhere('period', '2026-12-12');
        $this->assertSame(0, $cancelled['bookings']);
        $this->assertSame(1, $cancelled['cancelled']);
        $this->assertSame(0, $cancelled['revenue']);

        $week = $this->getJson('/api/v1/analytics/overview?from=2026-12-01&to=2026-12-31&granularity=week')->json('data.trend');
        $this->assertCount(5, $week);
        $this->assertSame('2026-W49', $week[0]['period']);
        $this->assertSame(2, $week[0]['bookings']);
        $this->assertSame(8000000, $week[0]['gross_booking_value']);
        $this->assertSame(3500000, $week[0]['revenue']);
        $this->assertSame(4500000, $week[0]['outstanding']);

        $week50 = collect($week)->firstWhere('period', '2026-W50');
        $this->assertSame(1, $week50['bookings']);
        $this->assertSame(1, $week50['cancelled']);

        $month = $this->getJson('/api/v1/analytics/overview?from=2026-12-01&to=2026-12-31&granularity=month')->json('data.trend');
        $this->assertCount(1, $month);
        $this->assertSame('2026-12', $month[0]['period']);
        $this->assertSame(16000000, $month[0]['gross_booking_value']);
        $this->assertSame(7500000, $month[0]['revenue']);
    }

    public function test_trend_supports_created_at_date_basis(): void
    {
        $this->scenario();

        $trend = $this->getJson('/api/v1/analytics/overview?from=2026-12-01&to=2026-12-31&date_basis=created_at')->json('data.trend');

        $created = collect($trend)->firstWhere('period', '2026-12-03');
        $this->assertSame(2, $created['bookings']);
        $this->assertSame(8000000, $created['gross_booking_value']);
        $this->assertSame(3500000, $created['revenue']);
        $this->assertSame(0, collect($trend)->firstWhere('period', '2026-12-01')['bookings']);
    }

    public function test_breakdowns_for_marketing_vehicle_types_vehicles_payments_destinations_facilities(): void
    {
        $models = $this->scenario();

        $data = $this->getJson('/api/v1/analytics/overview?from=2026-12-01&to=2026-12-31')->json('data');

        $m1 = collect($data['marketing'])->firstWhere('id', $models['m1']->id);
        $this->assertSame(2, $m1['bookings']);
        $this->assertSame(0, $m1['cancelled']);
        $this->assertSame(8000000, $m1['gross_booking_value']);
        $this->assertSame(3500000, $m1['revenue']);
        $this->assertSame(4500000, $m1['outstanding']);
        $this->assertSame(4000000, $m1['avg_booking_value']);

        $m2 = collect($data['marketing'])->firstWhere('id', $models['m2']->id);
        $this->assertSame(2, $m2['bookings']);
        $this->assertSame(1, $m2['cancelled']);
        $this->assertSame(2000000, $m2['revenue']);
        $this->assertSame(2000000, $m2['avg_booking_value']);

        $bus = collect($data['vehicle_types'])->firstWhere('id', $models['bus']->id);
        $this->assertSame(3, $bus['bookings']);
        $this->assertSame(11000000, $bus['gross_booking_value']);
        $this->assertSame(6333333, $bus['revenue']);

        $elf = collect($data['vehicle_types'])->firstWhere('id', $models['elf']->id);
        $this->assertSame(2, $elf['bookings']);
        $this->assertSame(5000000, $elf['gross_booking_value']);
        $this->assertSame(1166667, $elf['revenue']);

        $this->assertCount(3, $data['vehicles']);
        $v1 = collect($data['vehicles'])->firstWhere('id', $models['v1']->id);
        $this->assertSame(2, $v1['bookings']);
        $this->assertSame('Bus', $v1['vehicle_type']);
        $this->assertSame(9000000, $v1['gross_booking_value']);
        $this->assertSame(3, $v1['booked_days']);
        $this->assertSame(9.68, $v1['utilization_pct']);

        $v3 = collect($data['vehicles'])->firstWhere('id', $models['v3']->id);
        $this->assertSame(1, $v3['booked_days']);
        $this->assertSame(3.23, $v3['utilization_pct']);

        $payments = collect($data['payments'])->keyBy('status');
        $this->assertSame(3, $payments['dp_paid']['count']);
        $this->assertSame(5500000, $payments['dp_paid']['paid_amount']);
        $this->assertSame(8500000, $payments['dp_paid']['outstanding']);
        $this->assertSame(1, $payments['paid']['count']);
        $this->assertSame(0, $payments['unpaid']['count']);

        $bandung = collect($data['destinations'])->firstWhere('destination', 'Bandung');
        $this->assertSame(2, $bandung['bookings']);
        $this->assertSame(8000000, $bandung['gross_booking_value']);
        $this->assertSame(3500000, $bandung['revenue']);
        $this->assertCount(3, $data['destinations']);

        $f1 = collect($data['facilities'])->firstWhere('id', $models['f1']->id);
        $this->assertSame(2, $f1['bookings']);
        $this->assertSame(1, collect($data['facilities'])->firstWhere('id', $models['f2']->id)['bookings']);
    }

    public function test_filters_marketing_vehicle_type_and_status(): void
    {
        $models = $this->scenario();

        $marketing = $this->getJson("/api/v1/analytics/overview?from=2026-12-01&to=2026-12-31&marketing_id={$models['m1']->id}");
        $marketing->assertOk()
            ->assertJsonPath('data.kpi.bookings_total', 2)
            ->assertJsonPath('data.kpi.revenue', 3500000)
            ->assertJsonCount(1, 'data.marketing');

        $elf = $this->getJson("/api/v1/analytics/overview?from=2026-12-01&to=2026-12-31&vehicle_type_id={$models['elf']->id}");
        $elf->assertOk()
            ->assertJsonPath('data.kpi.bookings_total', 2)
            ->assertJsonPath('data.kpi.gross_booking_value', 9000000)
            ->assertJsonPath('data.kpi.revenue', 2500000)
            ->assertJsonCount(2, 'data.vehicle_types')
            ->assertJsonCount(1, 'data.vehicles')
            ->assertJsonPath('data.vehicles.0.id', $models['v2']->id)
            ->assertJsonPath('data.vehicles.0.booked_days', 3)
            ->assertJsonPath('data.vehicles.0.utilization_pct', 9.68);

        $cancelled = $this->getJson('/api/v1/analytics/overview?from=2026-12-01&to=2026-12-31&status=cancelled');
        $cancelled->assertOk()
            ->assertJsonPath('data.kpi.bookings_total', 1)
            ->assertJsonPath('data.kpi.bookings_confirmed', 0)
            ->assertJsonPath('data.kpi.bookings_cancelled', 1)
            ->assertJsonPath('data.kpi.gross_booking_value', 0)
            ->assertJsonPath('data.kpi.revenue', 0)
            ->assertJsonCount(0, 'data.vehicle_types')
            ->assertJsonCount(0, 'data.destinations')
            ->assertJsonCount(0, 'data.facilities')
            ->assertJsonPath('data.payments.2.status', 'paid')
            ->assertJsonPath('data.payments.2.count', 0);
    }

    public function test_defaults_to_current_month_in_jakarta(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'Asia/Jakarta'));

        $this->scenario();
        $response = $this->getJson('/api/v1/analytics/overview');

        $response->assertOk()
            ->assertJsonPath('data.period.from', '2026-12-01')
            ->assertJsonPath('data.period.to', '2026-12-31')
            ->assertJsonPath('data.kpi.bookings_total', 5);

        Carbon::setTestNow();
    }

    public function test_validation_and_access_rules(): void
    {
        $this->getJson('/api/v1/analytics/overview?from=2026-12-31&to=2026-12-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');

        $this->getJson('/api/v1/analytics/overview?from=2026-12-01&to=2026-12-31&granularity=year')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('granularity');

        $this->getJson('/api/v1/analytics/overview?from=2026-12-01&to=2026-12-31&date_basis=end_date')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date_basis');

        $crew = User::factory()->create();
        $crew->assignRole('crew');
        Sanctum::actingAs($crew);

        $this->getJson('/api/v1/analytics/overview')->assertForbidden();
    }

    public function test_guest_cannot_access_analytics(): void
    {
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/analytics/overview')->assertUnauthorized();
    }

    private function scenario(): array
    {
        $bus = VehicleType::create(['name' => 'Bus']);
        $elf = VehicleType::create(['name' => 'Elf']);

        $m1 = Crew::create(['name' => 'Mita', 'status' => 'active']);
        $m2 = Crew::create(['name' => 'Budi', 'status' => 'active']);
        $m3 = Crew::create(['name' => 'Sari', 'status' => 'active']);

        $v1 = $this->makeVehicle($bus, 'B-01');
        $v2 = $this->makeVehicle($elf, 'E-01');
        $v3 = $this->makeVehicle($bus, 'B-02');
        $v4 = $this->makeVehicle($bus, 'B-03', 'inactive');

        $f1 = Facility::create(['name' => 'AC', 'is_active' => true]);
        $f2 = Facility::create(['name' => 'WiFi', 'is_active' => true]);

        $b1 = $this->makeBooking('2026-12-01', '2026-12-02', $m1->id, [
            ['vehicle_id' => $v1->id, 'price' => 5000000, 'dp' => 2000000, 'settlement' => 1000000],
        ], ['passenger_count' => 30, 'destination' => 'Bandung'], [$f1->id]);

        $b2 = $this->makeBooking('2026-12-05', '2026-12-06', $m1->id, [
            ['vehicle_id' => $v2->id, 'price' => 3000000, 'dp' => 500000],
        ], ['passenger_count' => 10, 'destination' => ' Bandung '], [$f1->id, $f2->id]);

        $b3 = $this->makeBooking('2026-12-10', '2026-12-10', $m2->id, [
            ['vehicle_id' => $v3->id, 'price' => 2000000, 'dp' => 2000000],
        ], ['passenger_count' => 5, 'destination' => 'Surabaya']);

        $b4 = $this->makeBooking('2026-12-12', '2026-12-12', $m2->id, [
            ['vehicle_id' => $v4->id, 'price' => 1000000, 'dp' => 100000],
        ], ['passenger_count' => 4, 'destination' => 'Malang', 'status' => 'cancelled']);

        $b5 = $this->makeBooking('2026-12-20', '2026-12-20', $m3->id, [
            ['vehicle_id' => $v1->id, 'price' => 4000000, 'dp' => 1000000],
            ['vehicle_id' => $v2->id, 'price' => 2000000, 'dp' => 1000000],
        ], ['passenger_count' => 20, 'destination' => 'Yogyakarta']);

        DB::table('bookings')->where('id', $b1->id)->update(['created_at' => '2026-12-03 10:00:00']);
        DB::table('bookings')->where('id', $b2->id)->update(['created_at' => '2026-12-03 12:00:00']);
        DB::table('bookings')->where('id', $b3->id)->update(['created_at' => '2026-12-11 09:00:00']);
        DB::table('bookings')->where('id', $b4->id)->update(['created_at' => '2026-12-13 09:00:00']);
        DB::table('bookings')->where('id', $b5->id)->update(['created_at' => '2026-12-25 09:00:00']);

        // Inactive vehicle scheduled as booked: must not count toward utilization.
        Schedule::create([
            'vehicle_id' => $v4->id,
            'schedule_date' => '2026-12-15',
            'status' => 'booked',
        ]);

        return compact('bus', 'elf', 'm1', 'm2', 'm3', 'v1', 'v2', 'v3', 'v4', 'f1', 'f2');
    }

    private function makeBooking(string $start, string $end, int $marketingId, array $vehicles, array $overrides = [], array $facilityIds = []): Booking
    {
        $rows = array_map(fn (array $vehicle) => [
            'vehicle_id' => $vehicle['vehicle_id'],
            'price' => (int) $vehicle['price'],
            'dp_amount' => (int) ($vehicle['dp'] ?? 0),
            'settlement_amount' => (int) ($vehicle['settlement'] ?? 0),
        ], $vehicles);

        $booking = Booking::create($overrides + [
            'customer_name' => 'Customer '.fake()->unique()->numerify('###'),
            'customer_phone' => '081200000000',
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

        foreach ($rows as $row) {
            BookingVehicle::create($row + ['booking_id' => $booking->id]);
        }

        if ($booking->status === 'confirmed') {
            foreach (CarbonPeriod::create($booking->start_date, $booking->end_date) as $date) {
                foreach ($rows as $row) {
                    Schedule::create([
                        'vehicle_id' => $row['vehicle_id'],
                        'booking_id' => $booking->id,
                        'schedule_date' => $date->toDateString(),
                        'status' => 'booked',
                        'destination' => $booking->destination,
                    ]);
                }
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
