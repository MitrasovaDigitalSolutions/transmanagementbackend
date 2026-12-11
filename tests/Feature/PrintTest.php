<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\CompanySetting;
use App\Models\Crew;
use App\Models\Facility;
use App\Models\Schedule;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleType;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PrintTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_kwitansi_returns_shape_and_price_details(): void
    {
        $this->actingAsAdmin();

        CompanySetting::current()->update([
            'name' => 'PT Mitra Trans',
            'tagline' => 'Perjalanan nyaman',
            'admin_name' => 'Admin Utama',
            'office_address' => 'Jl. Contoh No. 1',
            'bank_name' => 'BCA',
            'bank_account_number' => '1234567890',
            'bank_account_name' => 'PT Mitra Trans',
        ]);

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('Marketing 01');
        $facility = Facility::create(['name' => 'Bantal']);

        $booking = $this->createBooking($marketing, $vehicle, [
            'vehicles' => [['vehicle_id' => $vehicle->id, 'price' => 5000000, 'dp_amount' => 1000000]],
            'facility_ids' => [$facility->id],
        ]);

        $response = $this->getJson("/api/v1/bookings/{$booking->id}/kwitansi")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.company.name', 'PT Mitra Trans')
            ->assertJsonPath('data.company.tagline', 'Perjalanan nyaman')
            ->assertJsonPath('data.company.logo_url', null)
            ->assertJsonPath('data.company.office_address', 'Jl. Contoh No. 1')
            ->assertJsonPath('data.company.bank_name', 'BCA')
            ->assertJsonPath('data.company.bank_account_number', '1234567890')
            ->assertJsonPath('data.company.bank_account_name', 'PT Mitra Trans')
            ->assertJsonPath('data.booking_code', 'BK-20261210-0001')
            ->assertJsonPath('data.customer_name', 'Rina')
            ->assertJsonPath('data.customer_phone', '081211112222')
            ->assertJsonPath('data.marketing.id', $marketing->id)
            ->assertJsonPath('data.vehicles.0.code', 'B-01')
            ->assertJsonPath('data.vehicles.0.name', 'Bus B-01')
            ->assertJsonPath('data.vehicles.0.price', 5000000)
            ->assertJsonPath('data.vehicles.0.dp_amount', 1000000)
            ->assertJsonPath('data.vehicles.0.settlement_amount', 0)
            ->assertJsonPath('data.facilities.0.name', 'Bantal')
            ->assertJsonPath('data.total_price', 5000000)
            ->assertJsonPath('data.dp_amount', 1000000)
            ->assertJsonPath('data.settlement_amount', 0)
            ->assertJsonPath('data.paid_amount', 1000000)
            ->assertJsonPath('data.remaining_amount', 4000000)
            ->assertJsonPath('data.payment_status', 'dp_paid')
            ->assertJsonPath('data.received_by_name', 'Admin Utama')
            ->assertJsonPath('data.admin.name', 'Admin Utama')
            ->assertJsonPath('data.admin.signature_url', null)
            ->assertJsonStructure([
                'data' => [
                    'company' => ['name', 'tagline', 'logo_url', 'office_address', 'bank_name', 'bank_account_number', 'bank_account_name'],
                    'admin' => ['name', 'signature_url'],
                    'booking_code', 'customer_name', 'customer_phone', 'customer_email', 'customer_address',
                    'marketing', 'start_date', 'end_date', 'departure_time', 'destination', 'pickup_point',
                    'passenger_count', 'vehicles', 'facilities', 'total_price', 'dp_amount',
                    'settlement_amount', 'paid_amount', 'remaining_amount', 'payment_status',
                    'received_by_name', 'generated_at',
                ],
            ]);

        $this->assertNotNull($response->json('data.generated_at'));

        $this->postJson("/api/v1/bookings/{$booking->id}/settle")->assertOk();

        $this->getJson("/api/v1/bookings/{$booking->id}/kwitansi")
            ->assertOk()
            ->assertJsonPath('data.vehicles.0.dp_amount', 1000000)
            ->assertJsonPath('data.vehicles.0.settlement_amount', 4000000)
            ->assertJsonPath('data.dp_amount', 1000000)
            ->assertJsonPath('data.settlement_amount', 4000000)
            ->assertJsonPath('data.paid_amount', 5000000)
            ->assertJsonPath('data.remaining_amount', 0)
            ->assertJsonPath('data.payment_status', 'paid');
    }

    public function test_kwitansi_requires_bookings_view_permission(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('Marketing 01');
        $booking = $this->createBooking($marketing, $vehicle);

        $this->actingAsCrew();

        $this->getJson("/api/v1/bookings/{$booking->id}/kwitansi")->assertForbidden();
    }

    public function test_spj_returns_shape_for_booking_schedule(): void
    {
        $this->actingAsAdmin();

        CompanySetting::current()->update([
            'name' => 'PT Mitra Trans',
            'tagline' => 'Perjalanan nyaman',
            'admin_name' => 'Admin Utama',
        ]);

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('Marketing 01');
        $driver = $this->makeCrew('Driver 01');
        $kondektur = $this->makeCrew('Kondektur 01');
        $facility = Facility::create(['name' => 'Bantal']);

        $booking = $this->createBooking($marketing, $vehicle, [
            'vehicles' => [[
                'vehicle_id' => $vehicle->id,
                'price' => 5000000,
                'driver_id' => $driver->id,
                'kondektur_id' => $kondektur->id,
            ]],
            'facility_ids' => [$facility->id],
        ]);

        $schedule = Schedule::where('booking_id', $booking->id)
            ->orderBy('schedule_date')
            ->firstOrFail();

        $response = $this->getJson("/api/v1/schedules/{$schedule->id}/spj")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.company.name', 'PT Mitra Trans')
            ->assertJsonPath('data.company.tagline', 'Perjalanan nyaman')
            ->assertJsonPath('data.spj_number', 'BK-20261210-0001-B-01')
            ->assertJsonPath('data.booking_code', 'BK-20261210-0001')
            ->assertJsonPath('data.schedule_date', '2026-12-10')
            ->assertJsonPath('data.customer_name', 'Rina')
            ->assertJsonPath('data.customer_phone', '081211112222')
            ->assertJsonPath('data.marketing.id', $marketing->id)
            ->assertJsonPath('data.vehicle.id', $vehicle->id)
            ->assertJsonPath('data.vehicle.code', 'B-01')
            ->assertJsonPath('data.driver.id', $driver->id)
            ->assertJsonPath('data.kondektur.id', $kondektur->id)
            ->assertJsonPath('data.facilities.0.name', 'Bantal')
            ->assertJsonPath('data.received_by_name', 'Admin Utama')
            ->assertJsonPath('data.admin.name', 'Admin Utama')
            ->assertJsonPath('data.admin.signature_url', null)
            ->assertJsonStructure([
                'data' => [
                    'company' => ['name', 'tagline', 'logo_url', 'office_address', 'bank_name', 'bank_account_number', 'bank_account_name'],
                    'admin' => ['name', 'signature_url'],
                    'spj_number', 'booking_code', 'schedule_date', 'start_date', 'end_date', 'departure_time',
                    'destination', 'pickup_point', 'passenger_count', 'customer_name', 'customer_phone',
                    'customer_address', 'marketing', 'vehicle', 'driver', 'kondektur', 'facilities',
                    'notes', 'received_by_name', 'generated_at',
                ],
            ]);

        $this->assertNotNull($response->json('data.generated_at'));
    }

    public function test_spj_requires_bookings_view_permission(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('Marketing 01');
        $booking = $this->createBooking($marketing, $vehicle);
        $schedule = Schedule::where('booking_id', $booking->id)->firstOrFail();

        $this->actingAsCrew();

        $this->getJson("/api/v1/schedules/{$schedule->id}/spj")->assertForbidden();
    }

    public function test_spj_returns_422_for_manual_schedule_without_booking(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');

        $schedule = Schedule::create([
            'vehicle_id' => $vehicle->id,
            'schedule_date' => '2026-12-10',
            'status' => 'ready',
        ]);

        $this->getJson("/api/v1/schedules/{$schedule->id}/spj")
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_kwitansi_pdf_downloads_pdf(): void
    {
        $this->actingAsAdmin();

        Storage::fake('public');
        $image = imagecreatetruecolor(2, 2);
        ob_start();
        imagepng($image);
        $png = ob_get_clean();
        imagedestroy($image);
        Storage::disk('public')->put('company/logo.png', $png);
        CompanySetting::current()->update(['logo_path' => 'company/logo.png']);
        $this->uploadSignature(UploadedFile::fake()->image('ttd.png'))->assertOk();

        $vehicle = $this->makeVehicle('B-01');
        $second = $this->makeVehicle('B-02');
        $marketing = $this->makeCrew('Marketing 01');
        $booking = $this->createBooking($marketing, $vehicle, [
            'vehicles' => [
                ['vehicle_id' => $vehicle->id, 'price' => 5000000, 'dp_amount' => 1000000],
                ['vehicle_id' => $second->id, 'price' => 3000000, 'dp_amount' => 500000],
            ],
        ]);

        $response = $this->get("/api/v1/bookings/{$booking->id}/kwitansi/pdf")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertStringContainsString(
            'kwitansi-'.$booking->booking_code.'.pdf',
            (string) $response->headers->get('Content-Disposition')
        );
    }

    public function test_kwitansi_pdf_requires_bookings_view_permission(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('Marketing 01');
        $booking = $this->createBooking($marketing, $vehicle);

        $this->actingAsCrew();

        $this->get("/api/v1/bookings/{$booking->id}/kwitansi/pdf")->assertForbidden();
    }

    public function test_spj_pdf_downloads_pdf(): void
    {
        $this->actingAsAdmin();

        Storage::fake('public');
        $this->uploadSignature(UploadedFile::fake()->image('ttd.png'))->assertOk();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('Marketing 01');
        $booking = $this->createBooking($marketing, $vehicle);
        $schedule = Schedule::where('booking_id', $booking->id)->firstOrFail();

        $response = $this->get("/api/v1/schedules/{$schedule->id}/spj/pdf")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertStringContainsString(
            'spj-'.$booking->booking_code.'-B-01.pdf',
            (string) $response->headers->get('Content-Disposition')
        );
    }

    public function test_spj_pdf_requires_bookings_view_permission(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');
        $marketing = $this->makeCrew('Marketing 01');
        $booking = $this->createBooking($marketing, $vehicle);
        $schedule = Schedule::where('booking_id', $booking->id)->firstOrFail();

        $this->actingAsCrew();

        $this->get("/api/v1/schedules/{$schedule->id}/spj/pdf")->assertForbidden();
    }

    public function test_spj_pdf_returns_422_for_manual_schedule_without_booking(): void
    {
        $this->actingAsAdmin();

        $vehicle = $this->makeVehicle('B-01');

        $schedule = Schedule::create([
            'vehicle_id' => $vehicle->id,
            'schedule_date' => '2026-12-10',
            'status' => 'ready',
        ]);

        $this->get("/api/v1/schedules/{$schedule->id}/spj/pdf")
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    private function createBooking(Crew $marketing, Vehicle $vehicle, array $overrides = []): Booking
    {
        $payload = array_merge([
            'customer_name' => 'Rina',
            'customer_phone' => '081211112222',
            'customer_email' => 'rina@example.com',
            'customer_address' => 'Jl. Contoh No. 1',
            'marketing_id' => $marketing->id,
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-12',
            'departure_time' => '08:00',
            'destination' => 'Bandung',
            'pickup_point' => 'Terminal Kampung Rambutan',
            'passenger_count' => 35,
            'notes' => 'Trip keluarga',
            'vehicles' => [['vehicle_id' => $vehicle->id, 'price' => 5000000, 'dp_amount' => 1000000]],
        ], $overrides);

        $this->postJson('/api/v1/bookings', $payload)->assertCreated();

        return Booking::latest('id')->firstOrFail();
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

    private function makeCrew(string $name): Crew
    {
        return Crew::create(['name' => $name]);
    }

    private function uploadSignature(UploadedFile $file)
    {
        return $this->post('/api/v1/settings/company/admin-signature', ['signature' => $file], ['Accept' => 'application/json']);
    }
}
