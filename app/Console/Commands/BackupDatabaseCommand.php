<?php

namespace App\Console\Commands;

use App\Models\BackupLog;
use App\Services\DatabaseBackupService;
use App\Services\SecurityAlertService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class BackupDatabaseCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:backup-database {--days=14 : Days of backup history to retain} {--prune : Delete backups older than the retention period} {--verify : Verify backup file integrity and SQL safety after creation} {--prefix=backup_auto : Safe filename prefix for this backup}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create an encrypted database snapshot, replicate to remote private storage when configured, and optionally verify & prune old backups';

    /**
     * Execute the console command.
     */
    public function handle(DatabaseBackupService $backupService): int
    {
        $lock = \Illuminate\Support\Facades\Cache::lock('admin:db-backup-restore', 300);
        if (!$lock->get()) {
            $this->warn('Another database backup or restore operation is already in progress. Skipping.');
            return self::FAILURE;
        }

        $this->info('Starting automated database backup snapshot...');

        try {
            $prefix = trim((string) $this->option('prefix'));
            $verify = (bool) $this->option('verify');

            $result = $backupService->createBackup($prefix, $verify, false);

            if ($verify) {
                $this->info('Backup integrity verified (SHA-256: ' . substr($result['checksum'], 0, 16) . '...).');
            }

            $remoteDisk = $backupService->remoteBackupDisk();
            if ($remoteDisk) {
                try {
                    $backupService->persistToRemoteDisk($result['filepath'], $result['path'], true);
                    $this->info("Replicated backup to private remote storage disk [{$remoteDisk}].");
                } catch (\Throwable $e) {
                    app(SecurityAlertService::class)->alert(
                        'backup_replication_failed',
                        'Offsite Backup Replication Failed',
                        "Local snapshot succeeded, but replication to remote storage disk [{$remoteDisk}] failed.",
                        [
                            'disk' => $remoteDisk,
                            'exception' => get_class($e),
                        ]
                    );
                }
            }

            BackupLog::create([
                'filename' => $result['filename'],
                'path'     => $result['path'],
                'size'     => $result['size'],
            ]);

            $this->info("Backup created successfully: {$result['filename']} (" . round($result['size'] / 1024 / 1024, 2) . ' MB)');

            if ($this->option('prune')) {
                $retentionDays = max(1, (int) $this->option('days'));
                $cutoffDate = now()->subDays($retentionDays);
                $backupDir = $backupService->ensureBackupDirectory();

                $oldBackups = BackupLog::where('created_at', '<', $cutoffDate)->get();
                $prunedCount = 0;

                foreach ($oldBackups as $old) {
                    $safeName = $backupService->safeBackupFilename($old->filename);
                    if ($safeName !== null) {
                        $oldLocalPath = $backupDir . DIRECTORY_SEPARATOR . $safeName;
                        if (File::exists($oldLocalPath)) {
                            File::delete($oldLocalPath);
                        }
                        $backupService->deleteFromRemoteDisk('backups/' . $safeName);
                    }
                    $old->delete();
                    $prunedCount++;
                }

                if ($prunedCount > 0) {
                    $this->info("Pruned {$prunedCount} old backup(s) older than {$retentionDays} days.");
                }
            }

            return self::SUCCESS;
        } catch (\Throwable $e) {
            app(SecurityAlertService::class)->alert(
                'backup_failed',
                'Automated Database Backup Failed',
                'The scheduled database backup failed. Inspect server logs and verify database/storage availability immediately.',
                [
                    'exception' => get_class($e),
                    'connection' => config('database.default'),
                ]
            );

            $this->error('Failed to create database backup.');
            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
