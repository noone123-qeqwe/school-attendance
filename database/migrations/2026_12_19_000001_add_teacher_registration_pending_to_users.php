<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'teacher_registration_pending')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('teacher_registration_pending')->default(false)->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'teacher_registration_pending')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropIndex(['teacher_registration_pending']);
                $table->dropColumn('teacher_registration_pending');
            });
        }
    }
};
