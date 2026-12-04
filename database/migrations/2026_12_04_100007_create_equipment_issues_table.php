<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('equipment_issues', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('station_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('equipment_item_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('reservation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('condition_report_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('opened_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('resolved_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type')->index();
            $table->string('status')->default('open')->index();
            $table->text('description');
            $table->text('resolution_notes')->nullable();
            $table->timestamp('opened_at')->index();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['station_id', 'status', 'opened_at'], 'issue_queue');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('equipment_issues');
    }
};
