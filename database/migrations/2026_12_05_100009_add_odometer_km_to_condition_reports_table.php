<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('condition_reports', function (Blueprint $table): void {
            $table->unsignedInteger('odometer_km')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('condition_reports', function (Blueprint $table): void {
            $table->dropColumn('odometer_km');
        });
    }
};
