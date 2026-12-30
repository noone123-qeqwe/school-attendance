<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Tells a place the teacher set on purpose from one saved by itself when a class started. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('class_locations', 'set_by_teacher')) {
            return;
        }
        Schema::table('class_locations', fn (Blueprint $table) => $table->boolean('set_by_teacher')->default(false));
    }

    public function down(): void
    {
        Schema::table('class_locations', fn (Blueprint $table) => $table->dropColumn('set_by_teacher'));
    }
};
