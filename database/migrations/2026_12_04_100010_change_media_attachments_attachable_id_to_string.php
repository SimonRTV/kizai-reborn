<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Allow ULID-keyed material models (equipment, kits, condition reports) to own media attachments.
     */
    public function up(): void
    {
        Schema::table('media_attachments', function (Blueprint $table): void {
            $table->string('attachable_id', 36)->change();
        });
    }

    public function down(): void
    {
        Schema::table('media_attachments', function (Blueprint $table): void {
            $table->unsignedBigInteger('attachable_id')->change();
        });
    }
};
