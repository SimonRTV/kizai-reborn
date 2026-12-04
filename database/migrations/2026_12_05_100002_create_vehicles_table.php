<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicles', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('station_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('equipment_item_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignUlid('kit_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->foreignId('location_id')->nullable()->unique()->constrained('locations')->nullOnDelete();
            $table->string('plate');
            $table->string('plate_normalized');
            $table->string('vin')->nullable();
            $table->unsignedTinyInteger('seats')->nullable();
            $table->unsignedInteger('payload_kg')->nullable();
            $table->string('license_category')->nullable();
            $table->string('fuel_type')->nullable();
            $table->unsignedInteger('odometer_km')->default(0);
            $table->text('notes')->nullable();
            $table->timestamp('archived_at')->nullable()->index();
            $table->timestamps();
            $table->index(['station_id', 'plate_normalized']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicles');
    }
};
