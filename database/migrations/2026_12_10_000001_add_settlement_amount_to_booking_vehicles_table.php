<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('booking_vehicles', function (Blueprint $table) {
            $table->unsignedBigInteger('settlement_amount')->default(0)->after('dp_amount');
        });
    }

    public function down(): void
    {
        Schema::table('booking_vehicles', function (Blueprint $table) {
            $table->dropColumn('settlement_amount');
        });
    }
};
