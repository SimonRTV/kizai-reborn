<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Members responsible for an issue (the repair or its follow-up). Deleting the issue or the user drops the row.
     */
    public function up(): void
    {
        Schema::create('equipment_issue_assignees', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('equipment_issue_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('assigned_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['equipment_issue_id', 'user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('equipment_issue_assignees');
    }
};
