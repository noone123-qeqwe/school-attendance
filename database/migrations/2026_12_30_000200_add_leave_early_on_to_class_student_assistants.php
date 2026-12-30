<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The one day on which the teacher lets this assistant leave early without asking. */
    public function up(): void
    {
        if (!Schema::hasColumn('class_student_assistants', 'leave_early_on')) {
            Schema::table('class_student_assistants', function (Blueprint $table) {
                $table->date('leave_early_on')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('class_student_assistants', 'leave_early_on')) {
            Schema::table('class_student_assistants', function (Blueprint $table) {
                $table->dropColumn('leave_early_on');
            });
        }
    }
};
