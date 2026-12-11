<?php

namespace Tests\Feature;

use App\Models\CompanySetting;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CompanySettingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_public_endpoint_works_without_auth_and_returns_null_by_default(): void
    {
        $this->getJson('/api/v1/public/company')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', null)
            ->assertJsonPath('data.logo_url', null);
    }

    public function test_admin_can_update_name_and_public_endpoint_reflects_it(): void
    {
        $this->actingAsAdmin();

        $this->putJson('/api/v1/settings/company', ['name' => 'PT Mitra Trans'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Profil perusahaan berhasil diperbarui.')
            ->assertJsonPath('data.name', 'PT Mitra Trans')
            ->assertJsonPath('data.logo_url', null);

        $this->getJson('/api/v1/settings/company')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'PT Mitra Trans');

        $this->getJson('/api/v1/public/company')
            ->assertOk()
            ->assertJsonPath('data.name', 'PT Mitra Trans');
    }

    public function test_admin_can_upload_logo(): void
    {
        $this->actingAsAdmin();

        $response = $this->upload(UploadedFile::fake()->image('logo.png'))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Logo perusahaan berhasil diunggah.')
            ->assertJsonMissingPath('data.logo_path');

        $path = CompanySetting::current()->logo_path;

        $this->assertNotNull($path);
        Storage::disk('public')->assertExists($path);
        $this->assertNotNull($response->json('data.logo_url'));
        $this->assertStringNotContainsString($path, $response->getContent());
    }

    public function test_replacing_logo_deletes_old_file(): void
    {
        $this->actingAsAdmin();

        $this->upload(UploadedFile::fake()->image('lama.jpg'))->assertOk();
        $oldPath = CompanySetting::current()->logo_path;

        $this->upload(UploadedFile::fake()->image('baru.jpg'))->assertOk();
        $newPath = CompanySetting::current()->logo_path;

        $this->assertNotSame($oldPath, $newPath);
        Storage::disk('public')->assertMissing($oldPath);
        Storage::disk('public')->assertExists($newPath);
    }

    public function test_admin_can_delete_logo(): void
    {
        $this->actingAsAdmin();

        $this->upload(UploadedFile::fake()->image('logo.webp'))->assertOk();
        $path = CompanySetting::current()->logo_path;

        $this->deleteJson('/api/v1/settings/company/logo')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Logo perusahaan berhasil dihapus.')
            ->assertJsonPath('data.logo_url', null);

        Storage::disk('public')->assertMissing($path);
        $this->assertNull(CompanySetting::current()->logo_path);
    }

    public function test_invalid_and_missing_logo_are_rejected(): void
    {
        $this->actingAsAdmin();

        $this->upload(UploadedFile::fake()->create('dokumen.pdf', 100, 'application/pdf'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('logo');

        $this->post('/api/v1/settings/company/logo', [], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('logo');
    }

    public function test_name_longer_than_150_characters_is_rejected(): void
    {
        $this->actingAsAdmin();

        $this->putJson('/api/v1/settings/company', ['name' => str_repeat('a', 151)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');
    }

    public function test_new_company_fields_default_to_null(): void
    {
        $this->getJson('/api/v1/public/company')
            ->assertOk()
            ->assertJsonPath('data.tagline', null)
            ->assertJsonPath('data.bank_name', null)
            ->assertJsonPath('data.bank_account_number', null)
            ->assertJsonPath('data.bank_account_name', null)
            ->assertJsonPath('data.office_address', null)
            ->assertJsonPath('data.phone', null);
    }

    public function test_admin_name_defaults_to_null_and_can_be_updated(): void
    {
        $this->actingAsAdmin();

        $this->getJson('/api/v1/settings/company')
            ->assertOk()
            ->assertJsonPath('data.admin_name', null)
            ->assertJsonPath('data.admin_signature_url', null);

        $this->putJson('/api/v1/settings/company', ['admin_name' => 'Admin Utama'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.admin_name', 'Admin Utama');

        $this->getJson('/api/v1/settings/company')
            ->assertOk()
            ->assertJsonPath('data.admin_name', 'Admin Utama');
    }

    public function test_admin_name_longer_than_100_characters_is_rejected(): void
    {
        $this->actingAsAdmin();

        $this->putJson('/api/v1/settings/company', ['admin_name' => str_repeat('a', 101)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('admin_name');
    }

    public function test_public_endpoint_does_not_expose_admin_fields(): void
    {
        $this->actingAsAdmin();

        $this->putJson('/api/v1/settings/company', ['admin_name' => 'Admin Utama'])->assertOk();
        $this->uploadSignature(UploadedFile::fake()->image('ttd.png'))->assertOk();

        $this->getJson('/api/v1/public/company')
            ->assertOk()
            ->assertJsonMissingPath('data.admin_name')
            ->assertJsonMissingPath('data.admin_signature_url')
            ->assertJsonMissingPath('data.admin_signature_path');
    }

    public function test_admin_can_upload_admin_signature(): void
    {
        $this->actingAsAdmin();

        $response = $this->uploadSignature(UploadedFile::fake()->image('ttd.png'))
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Tanda tangan admin berhasil diunggah.')
            ->assertJsonMissingPath('data.admin_signature_path');

        $path = CompanySetting::current()->admin_signature_path;

        $this->assertNotNull($path);
        $this->assertStringStartsWith('company/signatures/', $path);
        Storage::disk('public')->assertExists($path);
        $this->assertNotNull($response->json('data.admin_signature_url'));
        $this->assertStringNotContainsString($path, $response->getContent());
    }

    public function test_replacing_admin_signature_deletes_old_file(): void
    {
        $this->actingAsAdmin();

        $this->uploadSignature(UploadedFile::fake()->image('lama.png'))->assertOk();
        $oldPath = CompanySetting::current()->admin_signature_path;

        $this->uploadSignature(UploadedFile::fake()->image('baru.png'))->assertOk();
        $newPath = CompanySetting::current()->admin_signature_path;

        $this->assertNotSame($oldPath, $newPath);
        Storage::disk('public')->assertMissing($oldPath);
        Storage::disk('public')->assertExists($newPath);
    }

    public function test_admin_can_delete_admin_signature(): void
    {
        $this->actingAsAdmin();

        $this->uploadSignature(UploadedFile::fake()->image('ttd.png'))->assertOk();
        $path = CompanySetting::current()->admin_signature_path;

        $this->deleteJson('/api/v1/settings/company/admin-signature')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.admin_signature_url', null);

        Storage::disk('public')->assertMissing($path);
        $this->assertNull(CompanySetting::current()->admin_signature_path);
    }

    public function test_non_png_admin_signature_is_rejected(): void
    {
        $this->actingAsAdmin();

        $this->uploadSignature(UploadedFile::fake()->image('ttd.jpg'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('signature');

        $this->post('/api/v1/settings/company/admin-signature', [], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('signature');
    }

    public function test_admin_can_update_tagline_and_public_endpoint_reflects_it(): void
    {
        $this->actingAsAdmin();

        $this->putJson('/api/v1/settings/company', ['tagline' => 'Perjalanan nyaman, aman, terpercaya'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.tagline', 'Perjalanan nyaman, aman, terpercaya');

        $this->getJson('/api/v1/settings/company')
            ->assertOk()
            ->assertJsonPath('data.tagline', 'Perjalanan nyaman, aman, terpercaya');

        $this->getJson('/api/v1/public/company')
            ->assertOk()
            ->assertJsonPath('data.tagline', 'Perjalanan nyaman, aman, terpercaya');
    }

    public function test_tagline_longer_than_100_characters_is_rejected(): void
    {
        $this->actingAsAdmin();

        $this->putJson('/api/v1/settings/company', ['tagline' => str_repeat('a', 101)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('tagline');
    }

    public function test_admin_can_update_bank_and_office_and_public_endpoint_reflects(): void
    {
        $this->actingAsAdmin();

        $this->putJson('/api/v1/settings/company', [
            'bank_name' => 'BCA',
            'bank_account_number' => '1234567890',
            'bank_account_name' => 'PT Mitra Trans',
            'office_address' => 'Jl. Contoh No. 1, Bandung',
            'phone' => '0271-123456',
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.bank_name', 'BCA')
            ->assertJsonPath('data.bank_account_number', '1234567890')
            ->assertJsonPath('data.bank_account_name', 'PT Mitra Trans')
            ->assertJsonPath('data.office_address', 'Jl. Contoh No. 1, Bandung')
            ->assertJsonPath('data.phone', '0271-123456');

        $this->getJson('/api/v1/settings/company')
            ->assertOk()
            ->assertJsonPath('data.bank_name', 'BCA')
            ->assertJsonPath('data.bank_account_number', '1234567890')
            ->assertJsonPath('data.bank_account_name', 'PT Mitra Trans')
            ->assertJsonPath('data.office_address', 'Jl. Contoh No. 1, Bandung');

        $this->getJson('/api/v1/public/company')
            ->assertOk()
            ->assertJsonPath('data.bank_name', 'BCA')
            ->assertJsonPath('data.bank_account_number', '1234567890')
            ->assertJsonPath('data.bank_account_name', 'PT Mitra Trans')
            ->assertJsonPath('data.office_address', 'Jl. Contoh No. 1, Bandung')
            ->assertJsonPath('data.phone', '0271-123456');
    }

    public function test_phone_longer_than_30_characters_is_rejected(): void
    {
        $this->actingAsAdmin();

        $this->putJson('/api/v1/settings/company', ['phone' => str_repeat('1', 31)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('phone');
    }

    public function test_bank_name_longer_than_100_characters_is_rejected(): void
    {
        $this->actingAsAdmin();

        $this->putJson('/api/v1/settings/company', ['bank_name' => str_repeat('a', 101)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('bank_name');
    }

    public function test_crew_cannot_access_admin_company_endpoints(): void
    {
        $this->actingAsCrew();

        $this->getJson('/api/v1/settings/company')->assertForbidden();
        $this->putJson('/api/v1/settings/company', ['name' => 'PT Mitra Trans'])->assertForbidden();
        $this->upload(UploadedFile::fake()->image('logo.png'))->assertForbidden();
        $this->deleteJson('/api/v1/settings/company/logo')->assertForbidden();
        $this->uploadSignature(UploadedFile::fake()->image('ttd.png'))->assertForbidden();
        $this->deleteJson('/api/v1/settings/company/admin-signature')->assertForbidden();
    }

    public function test_guest_gets_unauthorized_on_admin_company_endpoints(): void
    {
        $this->getJson('/api/v1/settings/company')->assertUnauthorized();
        $this->putJson('/api/v1/settings/company', ['name' => 'PT Mitra Trans'])->assertUnauthorized();
        $this->upload(UploadedFile::fake()->image('logo.png'))->assertUnauthorized();
        $this->deleteJson('/api/v1/settings/company/logo')->assertUnauthorized();
        $this->uploadSignature(UploadedFile::fake()->image('ttd.png'))->assertUnauthorized();
        $this->deleteJson('/api/v1/settings/company/admin-signature')->assertUnauthorized();
    }

    private function upload(UploadedFile $file)
    {
        return $this->post('/api/v1/settings/company/logo', ['logo' => $file], ['Accept' => 'application/json']);
    }

    private function uploadSignature(UploadedFile $file)
    {
        return $this->post('/api/v1/settings/company/admin-signature', ['signature' => $file], ['Accept' => 'application/json']);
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
