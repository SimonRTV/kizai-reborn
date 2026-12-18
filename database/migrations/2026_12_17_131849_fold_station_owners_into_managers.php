<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The station owner tier no longer exists: owners become managers, on memberships and pending invitations.
     */
    public function up(): void
    {
        DB::table('station_user')->where('role', 'owner')->update(['role' => 'manager']);
        DB::table('station_invitations')->where('role', 'owner')->update(['role' => 'manager']);
    }

    /**
     * Former owners cannot be told apart from managers once folded: nothing to restore.
     */
    public function down(): void {}
};
