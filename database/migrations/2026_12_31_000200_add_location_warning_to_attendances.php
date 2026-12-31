<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Why the phone's location may not be real, for the teacher to look into. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('attendances', 'location_warning')) {
            return;
        }
        Schema::table('attendances', fn (Blueprint $table) => $table->string('location_warning', 20)->nullable());
    }

    public function down(): void
    {
        Schema::table('attendances', fn (Blueprint $table) => $table->dropColumn('location_warning'));
    }
};
