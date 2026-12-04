<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Widen otps.code so keyed HMAC-SHA256 digests (66 chars, "h:<hex>") can be stored instead of plaintext 6-digit codes.
     */
    public function up(): void
    {
        if (!Schema::hasTable('otps') || !Schema::hasColumn('otps', 'code')) {
            return;
        }

        Schema::table('otps', function (Blueprint $table) {
            $table->string('code', 128)->change();
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('otps') || !Schema::hasColumn('otps', 'code')) {
            return;
        }

        Schema::table('otps', function (Blueprint $table) {
            $table->string('code', 6)->change();
        });
    }
};
