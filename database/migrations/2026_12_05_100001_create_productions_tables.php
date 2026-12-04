<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('productions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('station_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('lead_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('code')->nullable();
            $table->string('name');
            $table->string('client')->nullable();
            $table->string('status')->default('planned')->index();
            $table->date('starts_on')->index();
            $table->date('ends_on')->index();
            $table->string('location_name')->nullable();
            $table->string('location_address')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('archived_at')->nullable()->index();
            $table->timestamps();
            $table->unique(['station_id', 'code']);
        });

        Schema::create('production_user', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('production_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role_label')->nullable();
            $table->timestamps();
            $table->unique(['production_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_user');
        Schema::dropIfExists('productions');
    }
};
