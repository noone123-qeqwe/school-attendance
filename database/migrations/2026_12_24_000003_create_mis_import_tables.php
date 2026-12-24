<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Holds MIS files and what was read from them, apart from live classes, schedules and class lists. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mis_documents', function (Blueprint $table) {
            $table->id();
            $table->string('original_name');
            $table->string('disk', 50);
            $table->string('path');
            $table->char('sha256', 64)->index();
            $table->string('format', 10);
            $table->unsignedInteger('size_bytes');
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            // A suggestion only. Nothing deletes files yet.
            $table->date('retain_until')->nullable();
            $table->timestamps();
        });

        Schema::create('mis_mapping_profiles', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->unsignedInteger('version');
            $table->json('rules');
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['name', 'version']);
        });

        Schema::create('mis_import_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained('mis_documents')->cascadeOnDelete();
            $table->foreignId('mapping_profile_id')->nullable()->constrained('mis_mapping_profiles')->nullOnDelete();
            $table->string('status', 20)->index();
            $table->string('category', 40)->nullable();
            $table->unsignedInteger('student_count')->default(0);
            $table->unsignedInteger('issue_count')->default(0);
            $table->json('labels')->nullable();
            $table->json('issues')->nullable();
            $table->string('error')->nullable();
            $table->timestamps();
        });

        Schema::create('mis_import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('mis_import_batches')->cascadeOnDelete();
            $table->unsignedInteger('group_no');
            $table->string('kind', 10);
            $table->string('sheet');
            $table->unsignedInteger('row_no')->nullable();
            $table->json('fields');
            $table->json('issues');
            $table->timestamps();
            $table->index(['batch_id', 'kind', 'group_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mis_import_rows');
        Schema::dropIfExists('mis_import_batches');
        Schema::dropIfExists('mis_mapping_profiles');
        Schema::dropIfExists('mis_documents');
    }
};
