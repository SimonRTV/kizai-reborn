<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservations', function (Blueprint $table): void {
            $table->foreignUlid('production_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->foreignUlid('vehicle_id')->nullable()->index()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table): void {
            $table->dropForeign(['vehicle_id']);
            $table->dropForeign(['production_id']);
        });

        Schema::table('reservations', function (Blueprint $table): void {
            $table->dropIndex(['vehicle_id']);
            $table->dropIndex(['production_id']);
            $table->dropColumn(['vehicle_id', 'production_id']);
        });
    }
};
