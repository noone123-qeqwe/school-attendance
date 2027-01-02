<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

// Lets the health check see that these tasks are running.
Schedule::call(fn () => \Illuminate\Support\Facades\Cache::put('scheduler_last_run', now()->timestamp, now()->addDay()))
    ->everyMinute()->name('scheduler-heartbeat');

// Bound verification requests become unusable at expiry even if the browser closes.
Schedule::call(function () {
    \App\Models\PeerVouchRequest::whereIn('status', ['pending', 'processing'])
        ->where('expires_at', '<=', now())
        ->update(['status' => 'expired', 'failure_reason' => 'expired', 'consumed_at' => now()]);
})->everyMinute()->name('peer-snap-expire')->onOneServer()->withoutOverlapping();

// Students on an approved MIS class list join when their account is ready. This catches what the account change itself missed.
Schedule::call(fn () => app(\App\Services\MisImport\MisClassLists::class)->addRegistered())
    ->everyTenMinutes()->name('mis-class-lists')->onOneServer()->withoutOverlapping();

// Auto-close expired QR sessions and mark absent students (every minute).
// Each command here starts a program of its own, which is a tenth of a small server's minute: only start it for a class that is running.
Schedule::command('attendance:auto-close')->everyMinute()
    ->when(fn () => \App\Models\AttendanceSession::where('active', true)->exists())
    ->onOneServer()->withoutOverlapping();

// Mark absent students every 30 minutes for reliable coverage, plus a 00:05 Manila sweep for late-night classes
Schedule::command('attendance:mark-absent')->everyThirtyMinutes()->onOneServer()->withoutOverlapping();
Schedule::command('attendance:mark-absent')->dailyAt('00:05')->timezone('Asia/Manila')->name('attendance-mark-absent-midnight-sweep')->onOneServer()->withoutOverlapping();

// Flag chronic absence patterns; the separate check-rate command handles low rates.
Schedule::command('attendance:check-warnings')->dailyAt('19:00')->onOneServer()->withoutOverlapping();

// Process unexcused absence count warnings
Schedule::command('attendance:warnings')->dailyAt('19:15')->onOneServer()->withoutOverlapping();

// Check students with low attendance rate
Schedule::command('attendance:check-rate')->dailyAt('20:00')->onOneServer()->withoutOverlapping(); // Evening rate check

// Announce each newly deployed app release once to active student, parent, teacher, and admin accounts.
Schedule::call(function () {
    app(\App\Services\ReleaseNotificationService::class)->announceCurrentRelease();
})->everyMinute()->name('app-release-notifications')->onOneServer()->withoutOverlapping();

// Deliver role and class-targeted announcements when their scheduled publish time arrives.
Schedule::call(function () {
    app(\App\Services\AnnouncementNotificationService::class)->dispatchDueAnnouncements();
})->everyMinute()->name('announcement-notifications')->onOneServer()->withoutOverlapping();

// Send new alerts to phones with the Android app. In the background, so a slow reply from Firebase cannot delay the tasks above.
Schedule::command('notifications:send-to-phones')->everyMinute()
    ->when(fn () => app(\App\Services\PhoneNotifications\PhoneNotificationService::class)->hasPending())
    ->onOneServer()->withoutOverlapping(5)->runInBackground();

// Make long PDF reports. In the background and on their own queue, so attendance alerts and the tasks here never wait for them.
Schedule::command('queue:work', ['--queue' => \App\Jobs\BuildReportFile::QUEUE, '--stop-when-empty' => true, '--timeout' => 900, '--max-time' => 600, '--memory' => 224])
    ->everyMinute()->name('report-files')
    ->when(fn () => \App\Models\ReportFile::whereIn('status', [\App\Models\ReportFile::WAITING, \App\Models\ReportFile::WORKING])->exists())
    // Stops taking new reports after 10 minutes, and one report has at most 15: always done before this lock ends.
    ->onOneServer()->withoutOverlapping(30)->runInBackground();

// Finished reports hold student records, so they are kept for a day only.
Schedule::call(function () {
    \App\Models\ReportFile::where('created_at', '<=', now()->subDay())->get()->each->deleteWithFiles();
})->hourly()->name('report-files-prune')->onOneServer()->withoutOverlapping();

// Send daily attendance digest to parents
Schedule::command('app:send-parent-digests')->dailyAt('18:00')->onOneServer()->withoutOverlapping(); // Evening digest

// Automated Database Backup (Daily at 02:00 with integrity verification, remote S3 replication & 14-day pruning)
Schedule::command('app:backup-database --prune --days=14 --verify')->dailyAt('02:00')->onOneServer()->withoutOverlapping();

// Hourly SQLite WAL Checkpoint & Query Plan Optimization
Schedule::command('app:wal-checkpoint')->hourly()->onOneServer()->withoutOverlapping();

// Automated Pruning of Failed Queue Jobs, Expired Password Tokens, Sanctum Tokens, OTPs & High-Growth Security Tables
Schedule::command('queue:prune-failed --hours=48')->daily()->onOneServer()->withoutOverlapping();
Schedule::command('sanctum:prune-expired --hours=24')->dailyAt('02:30')->onOneServer()->withoutOverlapping();
Schedule::command('auth:clear-resets')->everyFifteenMinutes()->onOneServer()->withoutOverlapping();
Schedule::call(function () {
    \App\Models\Otp::where('used', true)
        ->orWhere('expires_at', '<=', now())
        ->delete();
})->everyFifteenMinutes()->name('otp-purge-expired')->onOneServer()->withoutOverlapping();

Schedule::call(function () {
    \App\Models\AttendanceQrToken::whereNull('active_session_id')
        ->where('expires_at', '<=', now()->subDays(30))
        ->delete();
})->dailyAt('03:00')->name('qr-tokens-prune-expired')->onOneServer()->withoutOverlapping();

Schedule::call(function () {
    \App\Models\PeerVouchRequest::where('created_at', '<=', now()->subDays(30))
        ->whereIn('status', ['expired', 'approved', 'rejected', 'failed', 'completed'])
        ->delete();
})->dailyAt('03:15')->name('peer-vouch-prune-aged')->onOneServer()->withoutOverlapping();

Schedule::call(function () {
    \App\Models\FaceBiometricSession::where('expires_at', '<=', now()->subDays(30))
        ->delete();
})->dailyAt('03:20')->name('face-sessions-prune-expired')->onOneServer()->withoutOverlapping();

Schedule::call(function () {
    $retentionDays = max(30, (int) config('activitylog.delete_records_older_than_days', 365));
    \Spatie\Activitylog\Models\Activity::where('created_at', '<=', now()->subDays($retentionDays))
        ->delete();
})->dailyAt('03:30')->name('activity-log-prune-aged')->onOneServer()->withoutOverlapping();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Faces registered before templates were kept, so new registrations can be compared with them too.
Schedule::call(fn () => app(\App\Services\FaceOwnershipGuard::class)->prepareOlderFaces())
    ->everyTenMinutes()->name('face-templates-prepare')->onOneServer()->withoutOverlapping();
