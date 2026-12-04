<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('equipment_issues', function (Blueprint $table): void {
            $table->timestamp('maintenance_started_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('equipment_issues', function (Blueprint $table): void {
            $table->dropColumn('maintenance_started_at');
        });
    }
};
