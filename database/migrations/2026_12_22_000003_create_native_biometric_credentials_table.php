<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('native_biometric_credentials', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('device_id', 128)->index();
            $table->string('device_name', 100);
            $table->string('platform', 16)->index(); // android | ios
            $table->string('auth_modality', 32)->index(); // fingerprint_only | device_biometric
            $table->string('modality_evidence', 80);
            $table->string('key_algorithm', 16)->default('ES256');
            $table->text('public_key_pem');
            $table->string('public_key_fingerprint', 64)->index();
            $table->boolean('hardware_backed')->default(false);
            $table->unsignedInteger('sign_count')->default(0);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revoked_reason', 120)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'device_id', 'revoked_at'], 'native_bio_user_device_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('native_biometric_credentials');
    }
};
