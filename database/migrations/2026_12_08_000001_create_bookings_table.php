<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->string('customer_name', 100);
            $table->string('customer_phone', 30);
            $table->string('customer_email', 100)->nullable();
            $table->text('customer_address')->nullable();
            $table->foreignId('marketing_id')->constrained('crews')->restrictOnDelete();
            $table->date('start_date');
            $table->date('end_date');
            $table->time('departure_time')->nullable();
            $table->string('destination', 150)->nullable();
            $table->unsignedBigInteger('total_price');
            $table->unsignedBigInteger('dp_amount')->default(0);
            $table->string('status', 20)->default('confirmed');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('status');
            $table->index('start_date');
            $table->index('end_date');
            $table->index('marketing_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bookings');
    }
};
