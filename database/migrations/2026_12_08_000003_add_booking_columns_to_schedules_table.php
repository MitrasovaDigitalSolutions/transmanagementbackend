<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedules', function (Blueprint $table) {
            $table->foreignId('booking_id')->nullable()->after('vehicle_id')->constrained('bookings')->nullOnDelete();
            $table->foreignId('booking_vehicle_id')->nullable()->after('booking_id')->constrained('booking_vehicles')->nullOnDelete();

            $table->index('booking_id');
        });
    }

    public function down(): void
    {
        Schema::table('schedules', function (Blueprint $table) {
            $table->dropForeign(['booking_vehicle_id']);
            $table->dropForeign(['booking_id']);
            $table->dropIndex(['booking_id']);
            $table->dropColumn(['booking_id', 'booking_vehicle_id']);
        });
    }
};
