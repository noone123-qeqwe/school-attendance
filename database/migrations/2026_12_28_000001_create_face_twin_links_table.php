<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Two students an admin confirmed as identical twins, so both may register a face. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('face_twin_links', function (Blueprint $table) {
            $table->id();
            // The lower user id always comes first, so a pair is stored once.
            $table->foreignId('first_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('second_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['first_user_id', 'second_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('face_twin_links');
    }
};
