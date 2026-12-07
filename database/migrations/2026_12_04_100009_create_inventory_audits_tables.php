<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_audits', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('station_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('completed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->string('status')->default('in_progress')->index();
            $table->timestamp('started_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['station_id', 'created_at']);
        });

        Schema::create('inventory_audit_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('inventory_audit_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('equipment_item_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('expected_location_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->foreignId('observed_location_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->foreignId('scanned_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('expected')->default(true);
            $table->string('result')->default('pending');
            $table->string('raw_code', 2048)->nullable();
            $table->timestamp('scanned_at')->nullable();
            $table->timestamps();
            $table->unique(['inventory_audit_id', 'equipment_item_id'], 'inventory_audit_item_unique');
            $table->index(['inventory_audit_id', 'result']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_audit_items');
        Schema::dropIfExists('inventory_audits');
    }
};
