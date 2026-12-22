<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_profile_avatars')) {
            return;
        }

        Schema::create('user_profile_avatars', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->primary();
            $table->string('path', 255)->index();
            $table->string('mime_type', 40)->default('image/jpeg');
            $table->longText('image_base64');
            $table->timestamps();

            $table->foreign('user_id')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_profile_avatars');
    }
};
