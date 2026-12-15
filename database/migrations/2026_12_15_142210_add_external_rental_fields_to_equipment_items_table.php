<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Equipment rented from outside for a production: flagged, with the day it is due back to the rental company.
     */
    public function up(): void
    {
        Schema::table('equipment_items', function (Blueprint $table): void {
            $table->boolean('is_external_rental')->default(false)->index();
            $table->date('rental_due_back_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('equipment_items', function (Blueprint $table): void {
            $table->dropIndex(['is_external_rental']);
            $table->dropColumn(['is_external_rental', 'rental_due_back_on']);
        });
    }
};
