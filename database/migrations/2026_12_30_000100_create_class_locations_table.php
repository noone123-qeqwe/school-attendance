<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The last exact place of a class in one room, for teachers whose laptop cannot find it. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('class_locations')) {
            return;
        }
        Schema::create('class_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subject_id')->constrained('subjects')->cascadeOnDelete();
            $table->string('room', 100)->default('');
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->decimal('accuracy', 8, 2);
            $table->timestamps();
            $table->unique(['subject_id', 'room']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('class_locations');
    }
};
