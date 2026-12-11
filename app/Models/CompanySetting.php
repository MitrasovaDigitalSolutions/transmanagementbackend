<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class CompanySetting extends Model
{
    protected $fillable = [
        'name',
        'tagline',
        'phone',
        'admin_name',
        'logo_path',
        'admin_signature_path',
        'bank_name',
        'bank_account_number',
        'bank_account_name',
        'office_address',
    ];

    protected $hidden = [
        'logo_path',
        'admin_signature_path',
    ];

    protected $appends = [
        'logo_url',
        'admin_signature_url',
    ];

    public static function current(): self
    {
        return static::firstOrCreate([], []);
    }

    public function getLogoUrlAttribute(): ?string
    {
        return $this->fileUrl($this->logo_path);
    }

    public function getAdminSignatureUrlAttribute(): ?string
    {
        return $this->fileUrl($this->admin_signature_path);
    }

    public function logoDataUri(): ?string
    {
        return $this->fileDataUri($this->logo_path);
    }

    public function adminSignatureDataUri(): ?string
    {
        return $this->fileDataUri($this->admin_signature_path);
    }

    private function fileUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        return Storage::disk('public')->url($path);
    }

    private function fileDataUri(?string $path): ?string
    {
        if (! $path || ! Storage::disk('public')->exists($path)) {
            return null;
        }

        $mime = Storage::disk('public')->mimeType($path) ?: 'image/png';

        return 'data:'.$mime.';base64,'.base64_encode(Storage::disk('public')->get($path));
    }
}
