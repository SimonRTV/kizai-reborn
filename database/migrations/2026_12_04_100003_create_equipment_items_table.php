<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('equipment_items', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('station_id')->constrained()->cascadeOnDelete();
            $table->foreignId('equipment_category_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('current_location_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->string('asset_tag');
            $table->string('name');
            $table->string('manufacturer')->nullable();
            $table->string('model')->nullable();
            $table->string('serial_number')->nullable();
            $table->date('acquired_on')->nullable();
            $table->text('description')->nullable();
            $table->string('condition')->default('good')->index();
            $table->string('lifecycle_status')->default('active')->index();
            $table->string('custody_status')->default('available')->index();
            $table->timestamp('retired_at')->nullable()->index();
            $table->timestamps();
            $table->unique(['station_id', 'asset_tag']);
            $table->index(['station_id', 'lifecycle_status', 'custody_status'], 'equipment_availability');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('equipment_items');
    }
};
