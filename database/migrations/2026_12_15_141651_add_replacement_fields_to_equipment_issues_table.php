<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A lost item resolved as retired records whether it was replaced, and by which catalogue item when known.
     */
    public function up(): void
    {
        Schema::table('equipment_issues', function (Blueprint $table): void {
            $table->boolean('is_replaced')->default(false);
            $table->foreignUlid('replacement_equipment_item_id')->nullable()->constrained('equipment_items')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('equipment_issues', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('replacement_equipment_item_id');
            $table->dropColumn('is_replaced');
        });
    }
};
