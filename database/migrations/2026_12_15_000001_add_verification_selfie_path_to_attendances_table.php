<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('attendances', 'verification_selfie_path')) {
            Schema::table('attendances', function (Blueprint $table) {
                $table->string('verification_selfie_path', 255)->nullable()->after('verification_channel');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('attendances', 'verification_selfie_path')) {
            Schema::table('attendances', function (Blueprint $table) {
                $table->dropColumn('verification_selfie_path');
            });
        }
    }
};
