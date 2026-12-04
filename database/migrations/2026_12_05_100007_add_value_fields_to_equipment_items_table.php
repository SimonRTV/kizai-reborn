<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('equipment_items', function (Blueprint $table): void {
            $table->unsignedBigInteger('purchase_price_cents')->nullable();
            $table->unsignedBigInteger('replacement_value_cents')->nullable();
            $table->date('warranty_until')->nullable();
            $table->string('supplier')->nullable();
            $table->string('invoice_reference')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('equipment_items', function (Blueprint $table): void {
            $table->dropColumn(['purchase_price_cents', 'replacement_value_cents', 'warranty_until', 'supplier', 'invoice_reference']);
        });
    }
};
