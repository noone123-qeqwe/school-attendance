<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Merge "super_admin" and "data_entry" into the single "admin" role. */
    public function up(): void
    {
        DB::table('users')
            ->where('role', 'admin')
            ->whereIn('admin_sub_role', ['super_admin', 'data_entry'])
            ->update(['admin_sub_role' => 'admin']);
    }

    /**
     * Which admins were data entry is not recorded. The previous code only
     * knows full admins as "super_admin", so use that to avoid a lockout.
     */
    public function down(): void
    {
        DB::table('users')
            ->where('role', 'admin')
            ->where('admin_sub_role', 'admin')
            ->update(['admin_sub_role' => 'super_admin']);
    }
};
