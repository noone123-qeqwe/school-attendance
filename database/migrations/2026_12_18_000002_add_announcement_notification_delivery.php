<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->timestamp('notification_sent_at')->nullable();
            $table->index(['notification_sent_at', 'scheduled_for'], 'announcements_notification_due_idx');
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->foreignId('announcement_id')->nullable()->after('related_user_id')->constrained('announcements')->cascadeOnDelete();
            $table->unique(['announcement_id', 'user_id'], 'notifications_announcement_recipient_unique');
        });

        // Existing announcements have already been visible on dashboards. Do not
        // surprise users with a backlog when this notification integration ships.
        DB::table('announcements')
            ->whereNull('deleted_at')
            ->where(function ($query) {
                $query->whereNull('scheduled_for')->orWhere('scheduled_for', '<=', now());
            })
            ->update(['notification_sent_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropUnique('notifications_announcement_recipient_unique');
            $table->dropForeign(['announcement_id']);
            $table->dropColumn('announcement_id');
        });

        Schema::table('announcements', function (Blueprint $table) {
            $table->dropIndex('announcements_notification_due_idx');
            $table->dropColumn('notification_sent_at');
        });
    }
};
