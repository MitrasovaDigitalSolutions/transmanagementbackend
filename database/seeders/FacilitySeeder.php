<?php

namespace Database\Seeders;

use App\Models\Facility;
use Illuminate\Database\Seeder;

class FacilitySeeder extends Seeder
{
    public function run(): void
    {
        foreach (['Bantal', 'Selimut', 'Leg-Rest', 'Dispenser'] as $name) {
            Facility::firstOrCreate(['name' => $name], ['is_active' => true]);
        }
    }
}
