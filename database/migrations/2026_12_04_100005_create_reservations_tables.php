<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('station_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('responsible_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title');
            $table->text('purpose');
            $table->text('destination');
            $table->string('handoff_mode')->default('manager');
            $table->string('status')->default('draft')->index();
            $table->timestamp('starts_at')->index();
            $table->timestamp('ends_at')->index();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('checked_out_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->text('conflict_override_reason')->nullable();
            $table->timestamps();
            $table->index(['station_id', 'starts_at', 'ends_at'], 'reservation_calendar');
        });

        Schema::create('reservation_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('reservation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('equipment_item_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('source_kit_id')->nullable()->constrained('kits')->nullOnDelete();
            $table->string('source_kit_name')->nullable();
            $table->string('status')->default('reserved')->index();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->text('not_issued_reason')->nullable();
            $table->foreignId('prepared_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('prepared_at')->nullable()->index();
            $table->timestamps();
            $table->unique(['reservation_id', 'equipment_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation_items');
        Schema::dropIfExists('reservations');
    }
};
