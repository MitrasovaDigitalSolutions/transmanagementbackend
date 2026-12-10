<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BookingVehicle extends Model
{
    use HasFactory;

    protected $fillable = [
        'booking_id',
        'vehicle_id',
        'driver_id',
        'kondektur_id',
        'price',
        'dp_amount',
        'settlement_amount',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'dp_amount' => 'integer',
            'settlement_amount' => 'integer',
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Crew::class, 'driver_id');
    }

    public function kondektur(): BelongsTo
    {
        return $this->belongsTo(Crew::class, 'kondektur_id');
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(Schedule::class);
    }
}
