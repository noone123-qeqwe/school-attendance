<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The class of this session met in another room than the one on its schedule. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('attendance_sessions', 'other_room')) {
            return;
        }
        Schema::table('attendance_sessions', fn (Blueprint $table) => $table->boolean('other_room')->default(false));
    }

    public function down(): void
    {
        Schema::table('attendance_sessions', fn (Blueprint $table) => $table->dropColumn('other_room'));
    }
};
