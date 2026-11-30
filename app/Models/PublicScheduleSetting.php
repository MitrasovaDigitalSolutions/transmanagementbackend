<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PublicScheduleSetting extends Model
{
    protected $fillable = [
        'show_crew',
    ];

    protected function casts(): array
    {
        return [
            'show_crew' => 'boolean',
        ];
    }

    public static function current(): self
    {
        return static::firstOrCreate([], ['show_crew' => false]);
    }
}
