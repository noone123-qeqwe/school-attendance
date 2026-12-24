<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subjects', function (Blueprint $table) {
            // Null means the class has no term and always runs, as before this column existed.
            $table->foreignId('academic_year_id')->nullable()->constrained('academic_years')->restrictOnDelete();
            $table->string('mis_section_no', 20)->nullable();
            $table->string('mis_subject_code', 50)->nullable();

            // MIS may use a section number again in a later term.
            $table->unique(['academic_year_id', 'mis_section_no'], 'subjects_term_mis_section_unique');
        });
    }

    public function down(): void
    {
        Schema::table('subjects', function (Blueprint $table) {
            $table->dropForeign(['academic_year_id']);
            $table->dropUnique('subjects_term_mis_section_unique');
            $table->dropColumn(['academic_year_id', 'mis_section_no', 'mis_subject_code']);
        });
    }
};
