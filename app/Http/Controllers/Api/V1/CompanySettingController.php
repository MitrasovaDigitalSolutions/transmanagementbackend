<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CompanySetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class CompanySettingController extends Controller
{
    public function show(): JsonResponse
    {
        return $this->respond(CompanySetting::current());
    }

    public function publicShow(): JsonResponse
    {
        return $this->respond(CompanySetting::current());
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'tagline' => ['sometimes', 'nullable', 'string', 'max:100'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'bank_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'bank_account_number' => ['sometimes', 'nullable', 'string', 'max:50'],
            'bank_account_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'office_address' => ['sometimes', 'nullable', 'string'],
        ]);

        $setting = CompanySetting::current();
        $setting->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Profil perusahaan berhasil diperbarui.',
            'data' => $this->payload($setting),
        ]);
    }

    public function uploadLogo(Request $request): JsonResponse
    {
        $request->validate([
            'logo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $setting = CompanySetting::current();
        $oldLogo = $setting->logo_path;

        $setting->update(['logo_path' => $request->file('logo')->store('company', 'public')]);

        if ($oldLogo) {
            Storage::disk('public')->delete($oldLogo);
        }

        return response()->json([
            'success' => true,
            'message' => 'Logo perusahaan berhasil diunggah.',
            'data' => $this->payload($setting),
        ]);
    }

    public function deleteLogo(): JsonResponse
    {
        $setting = CompanySetting::current();

        if ($setting->logo_path) {
            Storage::disk('public')->delete($setting->logo_path);
        }

        $setting->update(['logo_path' => null]);

        return response()->json([
            'success' => true,
            'message' => 'Logo perusahaan berhasil dihapus.',
            'data' => $this->payload($setting),
        ]);
    }

    private function respond(CompanySetting $setting): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->payload($setting),
        ]);
    }

    private function payload(CompanySetting $setting): array
    {
        return [
            'name' => $setting->name,
            'tagline' => $setting->tagline,
            'phone' => $setting->phone,
            'logo_url' => $setting->logo_url,
            'bank_name' => $setting->bank_name,
            'bank_account_number' => $setting->bank_account_number,
            'bank_account_name' => $setting->bank_account_name,
            'office_address' => $setting->office_address,
        ];
    }
}
