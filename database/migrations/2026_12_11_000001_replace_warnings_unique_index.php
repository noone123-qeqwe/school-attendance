<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('warnings')) {
            return;
        }

        if (Schema::hasIndex('warnings', 'warnings_user_id_subject_code_unique')) {
            Schema::table('warnings', function (Blueprint $table) {
                $table->dropUnique('warnings_user_id_subject_code_unique');
            });
        } elseif (Schema::hasIndex('warnings', ['user_id', 'subject_code'], 'unique')) {
            Schema::table('warnings', function (Blueprint $table) {
                $table->dropUnique(['user_id', 'subject_code']);
            });
        }

        if (!Schema::hasIndex('warnings', 'idx_warnings_user_subject_type_created')) {
            Schema::table('warnings', function (Blueprint $table) {
                $table->index(['user_id', 'subject_code', 'type', 'created_at'], 'idx_warnings_user_subject_type_created');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('warnings')) {
            return;
        }

        if (Schema::hasIndex('warnings', 'idx_warnings_user_subject_type_created')) {
            Schema::table('warnings', function (Blueprint $table) {
                $table->dropIndex('idx_warnings_user_subject_type_created');
            });
        }
    }
};
