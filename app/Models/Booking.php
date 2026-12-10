<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Booking extends Model
{
    use HasFactory;

    protected $fillable = [
        'booking_code',
        'customer_name',
        'customer_phone',
        'customer_email',
        'customer_address',
        'marketing_id',
        'start_date',
        'end_date',
        'departure_time',
        'destination',
        'pickup_point',
        'passenger_count',
        'total_price',
        'dp_amount',
        'settlement_amount',
        'status',
        'notes',
        'created_by',
    ];

    protected $appends = ['remaining_amount', 'paid_amount', 'payment_status'];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'passenger_count' => 'integer',
            'total_price' => 'integer',
            'dp_amount' => 'integer',
            'settlement_amount' => 'integer',
        ];
    }

    public function marketing(): BelongsTo
    {
        return $this->belongsTo(Crew::class, 'marketing_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function vehicles(): HasMany
    {
        return $this->hasMany(BookingVehicle::class);
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(Schedule::class);
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Facility::class, 'booking_facilities')->withTimestamps();
    }

    public function getRemainingAmountAttribute(): int
    {
        return max((int) $this->total_price - $this->paid_amount, 0);
    }

    public function getPaidAmountAttribute(): int
    {
        return (int) $this->dp_amount + (int) $this->settlement_amount;
    }

    public function getPaymentStatusAttribute(): string
    {
        $paid = $this->paid_amount;

        if ($paid <= 0) {
            return 'unpaid';
        }

        if ($paid >= (int) $this->total_price) {
            return 'paid';
        }

        return 'dp_paid';
    }
}
