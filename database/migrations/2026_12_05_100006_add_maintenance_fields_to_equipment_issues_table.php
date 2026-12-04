<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('equipment_issues', function (Blueprint $table): void {
            $table->date('expected_back_on')->nullable();
            $table->date('scheduled_for')->nullable();
            $table->string('vendor')->nullable();
            $table->unsignedInteger('cost_cents')->nullable();
            $table->foreignId('maintenance_plan_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('equipment_issues', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('maintenance_plan_id');
            $table->dropColumn(['expected_back_on', 'scheduled_for', 'vendor', 'cost_cents']);
        });
    }
};
