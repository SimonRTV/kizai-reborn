<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('station_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('sequence');
            $table->string('event_type')->index();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name');
            $table->string('actor_email')->nullable();
            $table->foreignUlid('reservation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('kit_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('condition_report_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('corrects_entry_id')->nullable()->constrained('ledger_entries')->nullOnDelete();
            $table->string('summary');
            $table->json('payload');
            $table->timestamp('occurred_at')->index();
            $table->timestamp('created_at')->nullable();
            $table->unique(['station_id', 'sequence']);
            $table->index(['station_id', 'occurred_at'], 'station_ledger_timeline');
        });

        Schema::create('ledger_entry_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ledger_entry_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('equipment_item_id')->constrained()->restrictOnDelete();
            $table->json('before_state')->nullable();
            $table->json('after_state')->nullable();
            $table->unique(['ledger_entry_id', 'equipment_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entry_items');
        Schema::dropIfExists('ledger_entries');
    }
};
