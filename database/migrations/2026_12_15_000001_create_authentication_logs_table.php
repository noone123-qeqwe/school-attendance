<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('authentication_logs')) {
            return;
        }

        Schema::create('authentication_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('credential_id')->nullable();
            $table->string('event_type', 24);
            $table->string('authentication_status', 24);
            $table->string('authentication_method', 64);
            $table->timestamp('timestamp')->useCurrent();
            $table->string('failure_reason', 120)->nullable();
            $table->index(['user_id', 'timestamp'], 'authentication_logs_user_time_idx');
            $table->index(['event_type', 'timestamp'], 'authentication_logs_event_time_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('authentication_logs');
    }
};
