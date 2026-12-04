<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stations', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('timezone')->default('UTC');
            $table->boolean('self_return_requires_inspection')->default(true);
            $table->unsignedBigInteger('ledger_sequence')->default(0);
            $table->timestamp('archived_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('current_station_id')->nullable()->constrained('stations')->nullOnDelete();
        });

        Schema::create('station_user', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('station_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role')->default('member')->index();
            $table->boolean('can_auto_approve')->default(false);
            $table->boolean('can_self_service')->default(false);
            $table->timestamps();
            $table->unique(['station_id', 'user_id']);
        });

        Schema::create('station_invitations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('station_id')->constrained()->cascadeOnDelete();
            $table->string('email')->index();
            $table->string('role')->default('member');
            $table->boolean('can_auto_approve')->default(false);
            $table->boolean('can_self_service')->default(false);
            $table->foreignId('invited_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('accepted_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at')->index();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['station_id', 'email', 'accepted_at', 'revoked_at'], 'station_invitation_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('station_invitations');
        Schema::dropIfExists('station_user');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('current_station_id');
        });

        Schema::dropIfExists('stations');
    }
};
