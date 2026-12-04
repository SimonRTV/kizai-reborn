<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kits', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('station_id')->constrained()->cascadeOnDelete();
            $table->foreignId('home_location_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->string('asset_tag');
            $table->string('name');
            $table->text('description')->nullable();
            $table->timestamp('archived_at')->nullable()->index();
            $table->timestamps();
            $table->unique(['station_id', 'asset_tag']);
        });

        Schema::create('kit_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('kit_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('equipment_item_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique('equipment_item_id');
            $table->unique(['kit_id', 'equipment_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kit_items');
        Schema::dropIfExists('kits');
    }
};
