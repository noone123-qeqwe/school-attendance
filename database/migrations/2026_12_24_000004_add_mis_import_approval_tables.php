<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Holds what an admin decided about an MIS import and every live record an import changed. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mis_import_rows', function (Blueprint $table) {
            $table->json('choice')->nullable();
            $table->foreignId('chosen_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::table('mis_import_batches', function (Blueprint $table) {
            $table->foreignId('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('applied_at')->nullable();
            $table->foreignId('undone_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('undone_at')->nullable();
            // What an undo left as it was, because someone changed it after the import.
            $table->json('undo_notes')->nullable();
        });

        // A printed teacher name or a wrong student number that an admin linked to an account.
        Schema::create('mis_aliases', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20);
            $table->string('alias_key', 191);
            $table->string('printed');
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // Accounts that fitted the name when it was linked. A new one puts the link in doubt.
            $table->json('known_user_ids')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['type', 'alias_key']);
        });

        Schema::create('mis_import_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('mis_import_batches')->restrictOnDelete();
            $table->foreignId('subject_id')->constrained('subjects')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('action', 20);
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mis_import_changes');
        Schema::dropIfExists('mis_aliases');
        Schema::table('mis_import_batches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('applied_by');
            $table->dropConstrainedForeignId('undone_by');
            $table->dropColumn(['applied_at', 'undone_at', 'undo_notes']);
        });
        Schema::table('mis_import_rows', function (Blueprint $table) {
            $table->dropConstrainedForeignId('chosen_by');
            $table->dropColumn('choice');
        });
    }
};
