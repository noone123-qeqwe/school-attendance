<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('authorized_login_devices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('key_id', 64);
            $table->text('public_key');
            $table->string('label', 64);
            $table->timestamp('last_used_at');
            $table->char('remember_hash', 64)->nullable();
            $table->timestamp('remember_until')->nullable();
            $table->double('signed_in_at')->nullable();
            $table->unsignedBigInteger('api_token_id')->nullable()->unique();
            $table->timestamps();
            $table->unique(['user_id', 'key_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('authorized_login_devices');
    }
};
