<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('face_biometric_enrollments')) {
            Schema::create('face_biometric_enrollments', function (Blueprint $table) {
                $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
                $table->string('status', 24)->default('enrolled')->index();
                $table->string('provider', 32)->index();
                $table->string('external_ref_id', 128)->unique();
                $table->string('reference_format', 64);
                $table->longText('template_ciphertext')->nullable();
                $table->string('reference_sha256', 64)->nullable();
                $table->unsignedTinyInteger('sample_count')->default(3);
                $table->string('consent_version', 32)->default('2026-12-biometric-v2');
                $table->timestamp('consented_at')->nullable();
                $table->timestamp('liveness_verified_at')->nullable();
                $table->timestamp('retention_expires_at')->nullable()->index();
                $table->timestamp('revoked_at')->nullable();
                $table->string('revoked_reason', 120)->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('face_biometric_sessions')) {
            Schema::create('face_biometric_sessions', function (Blueprint $table) {
                $table->string('id', 64)->primary();
                $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
                $table->string('purpose', 32)->index();
                $table->string('provider', 32)->index();
                $table->string('provider_session_id', 191)->nullable()->index();
                $table->string('go_session_id', 128)->nullable()->index();
                $table->string('device_fingerprint_hash', 64)->nullable();
                $table->string('session_binding_hash', 64)->index();
                $table->string('status', 24)->default('created')->index();
                $table->boolean('consent_accepted')->default(false);
                $table->boolean('replace_existing')->default(false);
                $table->json('sample_hashes')->nullable();
                $table->boolean('liveness_passed')->nullable();
                $table->boolean('match_passed')->nullable();
                $table->string('error_code', 64)->nullable();
                $table->timestamp('expires_at')->index();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('face_biometric_sessions');
        Schema::dropIfExists('face_biometric_enrollments');
    }
};
