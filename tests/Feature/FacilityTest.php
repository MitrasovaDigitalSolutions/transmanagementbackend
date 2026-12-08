<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Crew;
use App\Models\Facility;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FacilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_admin_can_crud_facility(): void
    {
        $this->actingAsAdmin();

        $create = $this->postJson('/api/v1/facilities', [
            'name' => 'Bantal',
            'description' => 'Bantal tambahan',
        ]);

        $create->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Bantal')
            ->assertJsonPath('data.description', 'Bantal tambahan')
            ->assertJsonPath('data.is_active', true);

        $facilityId = $create->json('data.id');

        $this->getJson('/api/v1/facilities')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data');

        $this->getJson("/api/v1/facilities/{$facilityId}")
            ->assertOk()
            ->assertJsonPath('data.id', $facilityId)
            ->assertJsonPath('data.name', 'Bantal');

        $this->putJson("/api/v1/facilities/{$facilityId}", [
            'name' => 'Bantal',
            'is_active' => false,
        ])->assertOk()
            ->assertJsonPath('data.name', 'Bantal')
            ->assertJsonPath('data.is_active', false);

        $this->deleteJson("/api/v1/facilities/{$facilityId}")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('facilities', ['id' => $facilityId]);
    }

    public function test_facility_name_must_be_unique(): void
    {
        $this->actingAsAdmin();

        $this->postJson('/api/v1/facilities', ['name' => 'Selimut'])->assertCreated();

        $this->postJson('/api/v1/facilities', ['name' => 'Selimut'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');
    }

    public function test_facility_list_can_filter_active(): void
    {
        $this->actingAsAdmin();

        Facility::create(['name' => 'Bantal']);
        Facility::create(['name' => 'Selimut', 'is_active' => false]);

        $this->getJson('/api/v1/facilities?active=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Bantal');

        $this->getJson('/api/v1/facilities?active=0')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Selimut');
    }

    public function test_facility_used_in_booking_cannot_be_deleted(): void
    {
        $this->actingAsAdmin();

        $facility = Facility::create(['name' => 'Leg-Rest']);
        $marketing = Crew::create(['name' => 'Siti Marketing']);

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

        $booking->facilities()->attach($facility->id);

        $this->deleteJson("/api/v1/facilities/{$facility->id}")
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertDatabaseHas('facilities', ['id' => $facility->id]);
    }

    public function test_crew_role_cannot_access_facilities(): void
    {
        $this->actingAsCrew();

        $this->getJson('/api/v1/facilities')->assertForbidden();
        $this->postJson('/api/v1/facilities', ['name' => 'Bantal'])->assertForbidden();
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
}
