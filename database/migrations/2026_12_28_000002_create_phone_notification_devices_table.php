<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('phone_notification_devices')) {
            Schema::create('phone_notification_devices', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                // The sign-in this phone belongs to. Alerts stop when it is signed out or removed.
                $table->uuid('login_device_id')->index();
                $table->char('token_hash', 64)->unique();
                $table->text('token');
                $table->timestamps();
            });
        }

        if (!Schema::hasColumn('notifications', 'pushed_at')) {
            Schema::table('notifications', function (Blueprint $table) {
                $table->timestamp('pushed_at')->nullable();
                $table->index(['pushed_at', 'created_at'], 'notifications_push_queue_index');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('notifications', 'pushed_at')) {
            Schema::table('notifications', function (Blueprint $table) {
                $table->dropIndex('notifications_push_queue_index');
                $table->dropColumn('pushed_at');
            });
        }
        Schema::dropIfExists('phone_notification_devices');
    }
};
