<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The administrator's attendance list shows the newest records of the whole school. Without this
 * index the database reads and sorts every record ever made for each page of 30.
 */
return new class extends Migration
{
    private const NAME = 'perf_att_newest_idx';

    public function up(): void
    {
        if (!Schema::hasIndex('attendances', self::NAME)) {
            Schema::table('attendances', fn (Blueprint $table) => $table->index(['date', 'time_in', 'id'], self::NAME));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('attendances', self::NAME)) {
            Schema::table('attendances', fn (Blueprint $table) => $table->dropIndex(self::NAME));
        }
    }
};
