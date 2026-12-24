<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BackupLog;
use App\Models\Setting;
use App\Services\AnalyticsService;
use App\Services\DatabaseBackupService;
use App\Services\PostgresBackupService;
use App\Services\SecurityAlertService;
use App\View\Composers\SidebarComposer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BackupController extends Controller
{
    public function index()
    {
        abort_if(!Auth::user()?->canMutateAsAdmin(), 403);
        return redirect()->route('admin.system-update.index', ['tab' => 'backups']);
    }

    public function create(DatabaseBackupService $backupService)
    {
        abort_if(!Auth::user()?->canMutateAsAdmin(), 403);

        $lock = Cache::lock('admin:db-backup-restore', 120);
        if (!$lock->get()) {
            if (request()->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Another backup or restore operation is already in progress.'], 409);
            }
            return back()->with('error', 'Another backup or restore operation is already in progress.');
        }

        try {
            $result = $backupService->createBackup('backup', true, true);

            $backup = BackupLog::create([
                'filename' => $result['filename'],
                'path' => $result['path'],
                'size' => $result['size'],
            ]);

            activity('system')
                ->performedOn($backup)
                ->causedBy(Auth::user())
                ->withProperties([
                    'filename' => $result['filename'],
                    'size' => $backup->size,
                    'encrypted' => $result['encrypted'],
                    'ip' => request()->ip(),
                ])
                ->log('Created database backup');

            if (request()->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Backup created successfully!',
                    'backup' => $backup,
                ], 200, ['Cache-Control' => 'private, no-store']);
            }

            return back()->with('success', 'Backup created successfully!');
        } catch (\Throwable $e) {
            Log::warning('Database backup failed.', [
                'admin_id' => Auth::id(),
                'exception' => get_class($e),
            ]);

            if (request()->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Backup creation failed.',
                ], 500);
            }
            return back()->with('error', 'Backup creation failed.');
        } finally {
            $lock->release();
        }
    }

    public function restore(BackupLog $backup, DatabaseBackupService $backupService)
    {
        abort_if(!Auth::user()?->canMutateAsAdmin(), 403);

        $safeFilename = $backupService->safeBackupFilename($backup->filename);
        if ($safeFilename === null) {
            return back()->with('error', 'Invalid backup filename.');
        }

        $lock = Cache::lock('admin:db-backup-restore', 120);
        if (!$lock->get()) {
            return back()->with('error', 'Another backup or restore operation is already in progress.');
        }

        try {
            $filepath = $backupService->resolveLocalBackupPath($safeFilename, 'backups/' . $safeFilename);
            if (!$filepath || !file_exists($filepath)) {
                return back()->with('error', 'Backup file not found on disk.');
            }

            $this->executeSqlFile($filepath);
            $this->revokeRestoredSessionsAndTokens(request());
            $this->flushPostRestoreCaches();

            activity('system')
                ->causedBy(Auth::user())
                ->withProperties(['filename' => $safeFilename, 'backup_id' => $backup->id, 'ip' => request()->ip()])
                ->log('Restored database from backup');
            $this->alertAdmins('database_restored', 'Database restored', "The database was replaced with {$safeFilename}");

            return back()->with('success', "Database successfully restored from {$safeFilename}!");
        } catch (\Throwable $e) {
            Log::warning('Database restore failed.', [
                'admin_id' => Auth::id(),
                'backup_id' => $backup->id,
                'exception' => get_class($e),
            ]);
            return back()->with('error', 'Database restore failed.');
        } finally {
            $lock->release();
        }
    }

    public function uploadRestore(Request $request, DatabaseBackupService $backupService)
    {
        abort_if(!Auth::user()?->canMutateAsAdmin(), 403);

        $request->validate([
            'backup_file' => 'required|file|max:10240',
        ]);

        $file = $request->file('backup_file');
        $originalName = strtolower((string) $file->getClientOriginalName());
        $ext = strtolower($file->getClientOriginalExtension());
        $isAllowedExt = in_array($ext, ['sql', 'txt', 'enc'], true) || str_ends_with($originalName, '.sql.enc');
        if (!$isAllowedExt) {
            return back()->with('error', 'Please upload a valid .sql or .sql.enc backup file.');
        }

        $lock = Cache::lock('admin:db-backup-restore', 120);
        if (!$lock->get()) {
            return back()->with('error', 'Another backup or restore operation is already in progress.');
        }

        $backupDir = $backupService->ensureBackupDirectory();
        // Never use a client supplied filename as part of a filesystem path.
        $stagingName = '.upload_' . date('Y_m_d_His') . '_' . bin2hex(random_bytes(16)) . '.tmp';
        $stagingPath = $backupDir . DIRECTORY_SEPARATOR . $stagingName;
        $storedPath = null;
        $restored = false;

        try {
            $file->move($backupDir, $stagingName);
            @chmod($stagingPath, 0600);

            $this->executeSqlFile($stagingPath);
            $restored = true;
            $this->revokeRestoredSessionsAndTokens($request);
            $this->flushPostRestoreCaches();

            $encrypt = (bool) config('services.backup.encrypt', true);
            $isAlreadyEncrypted = $backupService->isEncryptedFile($stagingPath);
            $finalExt = ($encrypt || $isAlreadyEncrypted) ? '.sql.enc' : '.sql';
            $filename = 'uploaded_restore_' . date('Y_m_d_His') . '_' . bin2hex(random_bytes(16)) . $finalExt;
            $storedPath = $backupDir . DIRECTORY_SEPARATOR . $filename;

            if ($encrypt && !$isAlreadyEncrypted) {
                $backupService->encryptFile($stagingPath, $storedPath);
                @unlink($stagingPath);
            } else {
                if (!@rename($stagingPath, $storedPath)) {
                    throw new \RuntimeException('Failed to archive uploaded backup file.');
                }
                @chmod($storedPath, 0600);
            }

            try {
                $backupLog = BackupLog::create([
                    'filename' => $filename,
                    'path' => 'backups/' . $filename,
                    'size' => filesize($storedPath),
                ]);
                $backupService->persistToRemoteDisk($storedPath, 'backups/' . $filename);

                activity('system')
                    ->performedOn($backupLog)
                    ->causedBy(Auth::user())
                    ->withProperties(['filename' => $filename, 'ip' => $request->ip()])
                    ->log('Restored database from uploaded backup');
            } catch (\Throwable $logErr) {
                Log::warning('Post-restore backup log warning.', ['exception' => get_class($logErr)]);
            }

            $this->alertAdmins('database_restored', 'Database restored', 'The database was replaced with an uploaded backup');

            return back()->with('success', 'Database successfully restored from uploaded file!');
        } catch (\Throwable $e) {
            if (file_exists($stagingPath)) {
                @unlink($stagingPath);
            }
            if (!$restored && $storedPath && file_exists($storedPath)) {
                @unlink($storedPath);
            }
            Log::warning('Uploaded database restore failed.', [
                'admin_id' => Auth::id(),
                'exception' => get_class($e),
            ]);
            return back()->with('error', 'Restore failed. The uploaded backup could not be restored.');
        } finally {
            $lock->release();
        }
    }

    private function alertAdmins(string $event, string $title, string $message): void
    {
        app(SecurityAlertService::class)->adminAction($event, $title, $message);
    }

    private function executeSqlFile(string $filepath): void
    {
        if (!file_exists($filepath) || filesize($filepath) === 0) {
            throw new \RuntimeException('Backup file is empty or does not exist.');
        }

        $maxRestoreSizeMb = max(1, (int) config('services.backup.max_restore_size_mb', 512));
        if (filesize($filepath) > $maxRestoreSizeMb * 1024 * 1024) {
            throw new \RuntimeException('Backup file exceeds the configured restore size limit.');
        }

        $backupService = app(DatabaseBackupService::class);
        $driver = DB::connection()->getDriverName();
        $decryptedTemp = null;
        $sqlPath = $filepath;

        try {
            if ($backupService->isEncryptedFile($filepath)) {
                $decryptedTemp = $backupService->decryptToTempFile($filepath);
                $sqlPath = $decryptedTemp;
                if (filesize($sqlPath) > $maxRestoreSizeMb * 1024 * 1024) {
                    throw new \RuntimeException('Decrypted backup exceeds the configured restore size limit.');
                }
            }

            $backupService->assertSafeSqlFile($sqlPath, $driver);

            if ($driver === 'pgsql') {
                app(PostgresBackupService::class)->restoreFrom($sqlPath);
                return;
            }

            $pdo = DB::connection()->getPdo();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::statement('SET FOREIGN_KEY_CHECKS=0;');
            } elseif ($driver === 'sqlite') {
                DB::statement('PRAGMA foreign_keys = OFF;');
            }

            $handle = fopen($sqlPath, 'rb');
            if (!$handle) {
                throw new \RuntimeException('Cannot open backup file for reading.');
            }

            $inTransaction = false;

            try {
                if ($driver === 'sqlite' && !$pdo->inTransaction()) {
                    $pdo->beginTransaction();
                    $inTransaction = true;
                }

                // Quote- and comment-aware state-machine SQL statement splitter
                $buffer = '';
                $inSingleQuote = false;
                $inDoubleQuote = false;
                $inBacktick = false;
                $inBracketIdent = false;
                $inBlockComment = false;
                $inLineComment = false;
                $escapeNext = false;
                $isSqlite = ($driver === 'sqlite');

                $executeStatement = static function (string $statement) use ($pdo, $driver): void {
                    $stmt = trim($statement);
                    if ($stmt === '') {
                        return;
                    }

                    // Skip standalone SQLite-incompatible directives / duplicate transaction statements ONLY at statement level
                    if ($driver === 'sqlite') {
                        if (preg_match('/^(?:BEGIN(?:\s+TRANSACTION)?|COMMIT|ROLLBACK|SET\s+FOREIGN_KEY_CHECKS\b.*|SET\s+@OLD_\w+\b.*|\/\*!\d+.*\*\/)\s*;?$/is', $stmt)) {
                            return;
                        }
                    }

                    $pdo->exec($stmt);
                };

                $pending = '';
                $isMysql = in_array($driver, ['mysql', 'mariadb'], true);

                while (true) {
                    $chunk = fread($handle, 65536);
                    if ($chunk === false) {
                        throw new \RuntimeException('Failed reading backup file during restore.');
                    }
                    $eof = feof($handle);
                    $data = $pending . $chunk;
                    $pending = '';
                    $len = strlen($data);
                    $limit = $eof ? $len : max(0, $len - 64);

                    for ($i = 0; $i < $limit; $i++) {
                        $ch = $data[$i];
                        $next = ($i + 1 < $len) ? $data[$i + 1] : '';

                        if ($inLineComment) {
                            if ($ch === "\n") {
                                $inLineComment = false;
                            }
                            continue;
                        }

                        if ($inBlockComment) {
                            if ($ch === '*' && $next === '/') {
                                $inBlockComment = false;
                                $i++;
                            }
                            continue;
                        }

                        if ($inSingleQuote) {
                            $buffer .= $ch;
                            if ($escapeNext) {
                                $escapeNext = false;
                            } elseif ($ch === '\\' && $isMysql) {
                                $escapeNext = true;
                            } elseif ($ch === "'") {
                                if ($next === "'") {
                                    $buffer .= $next;
                                    $i++;
                                } else {
                                    $inSingleQuote = false;
                                }
                            }
                            continue;
                        }

                        if ($inDoubleQuote) {
                            $buffer .= $ch;
                            if ($escapeNext) {
                                $escapeNext = false;
                            } elseif ($ch === '\\' && $isMysql) {
                                $escapeNext = true;
                            } elseif ($ch === '"') {
                                if ($next === '"') {
                                    $buffer .= $next;
                                    $i++;
                                } else {
                                    $inDoubleQuote = false;
                                }
                            }
                            continue;
                        }

                        if ($inBacktick) {
                            $buffer .= $ch;
                            if ($ch === '`') {
                                if ($next === '`') {
                                    $buffer .= $next;
                                    $i++;
                                } else {
                                    $inBacktick = false;
                                }
                            }
                            continue;
                        }

                        if ($inBracketIdent) {
                            $buffer .= $ch;
                            if ($ch === ']') {
                                $inBracketIdent = false;
                            }
                            continue;
                        }

                        // Outside quotes and comments
                        $next2 = ($i + 2 < $len) ? $data[$i + 2] : '';
                        if ($isMysql && trim($buffer) === '' && $ch === '/' && $next === '*' && ($next2 === '!' || $next2 === 'M')) {
                            $slice = substr($data, $i, 42);
                            if (str_starts_with($slice, '/*!999999\\- enable the sandbox mode */')) {
                                $i += strlen('/*!999999\\- enable the sandbox mode */') - 1;
                                continue;
                            }
                            if (str_starts_with($slice, '/*M!999999\\- enable the sandbox mode */')) {
                                $i += strlen('/*M!999999\\- enable the sandbox mode */') - 1;
                                continue;
                            }
                        }
                        $isDashComment = ($ch === '-' && $next === '-') && (!$isMysql || $next2 === '' || ord($next2) <= 0x20 || ord($next2) === 0x7F);
                        if ($isDashComment || ($isMysql && $ch === '#')) {
                            $inLineComment = true;
                            if ($ch === '-') {
                                $i++;
                            }
                            continue;
                        }
                        if ($ch === '/' && $next === '*') {
                            $next3 = ($i + 3 < $len) ? $data[$i + 3] : '';
                            if (!($isMysql && ($next2 === '!' || ($next2 === 'M' && $next3 === '!')))) {
                                $inBlockComment = true;
                                $i++;
                                continue;
                            }
                        }

                        if ($ch === "'") {
                            $inSingleQuote = true;
                            $buffer .= $ch;
                            continue;
                        }
                        if ($ch === '"') {
                            $inDoubleQuote = true;
                            $buffer .= $ch;
                            continue;
                        }
                        if ($ch === '`') {
                            $inBacktick = true;
                            $buffer .= $ch;
                            continue;
                        }
                        if ($isSqlite && $ch === '[') {
                            $inBracketIdent = true;
                            $buffer .= $ch;
                            continue;
                        }

                        if ($ch === ';') {
                            $buffer .= ';';
                            $executeStatement($buffer);
                            $buffer = '';
                            continue;
                        }

                        $buffer .= $ch;
                    }

                    if ($i < $len) {
                        $pending = substr($data, $i);
                    }

                    if ($eof) {
                        break;
                    }
                }

                if ($inSingleQuote || $inDoubleQuote || $inBacktick || $inBracketIdent || $inBlockComment) {
                    throw new \RuntimeException('Backup SQL contains an unterminated quoted literal or comment.');
                }

                $executeStatement($buffer);

                if ($inTransaction && DB::connection()->getPdo()->inTransaction()) {
                    $pdo->commit();
                    $inTransaction = false;
                }
            } catch (\Throwable $e) {
                if ($inTransaction && DB::connection()->getPdo()->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            } finally {
                if (is_resource($handle)) {
                    fclose($handle);
                }
                try {
                    if (in_array($driver, ['mysql', 'mariadb'], true)) {
                        DB::statement('SET FOREIGN_KEY_CHECKS=1;');
                    } elseif ($driver === 'sqlite') {
                        DB::statement('PRAGMA foreign_keys = ON;');
                    }
                } catch (\Throwable $ignored) {
                }
            }
        } finally {
            if ($decryptedTemp && file_exists($decryptedTemp)) {
                @unlink($decryptedTemp);
            }
        }
    }

    public function download(BackupLog $backup, DatabaseBackupService $backupService)
    {
        abort_if(!Auth::user()?->canMutateAsAdmin(), 403);

        $safeFilename = $backupService->safeBackupFilename($backup->filename);
        if ($safeFilename === null) {
            return back()->with('error', 'Invalid backup filename.');
        }

        $filepath = $backupService->resolveLocalBackupPath($safeFilename, 'backups/' . $safeFilename);

        if ($filepath && file_exists($filepath)) {
            activity('system')
                ->performedOn($backup)
                ->causedBy(Auth::user())
                ->withProperties(['filename' => $safeFilename, 'ip' => request()->ip()])
                ->log('Downloaded database backup');
            $this->alertAdmins('backup_downloaded', 'Backup downloaded', "{$safeFilename} was downloaded");

            return response()->download($filepath, $safeFilename, [
                'Content-Type' => 'application/octet-stream',
                'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
                'Pragma' => 'no-cache',
            ]);
        }

        return back()->with('error', 'Backup file not found.');
    }

    public function destroy(BackupLog $backup, DatabaseBackupService $backupService)
    {
        abort_if(!Auth::user()?->canMutateAsAdmin(), 403);

        $lock = Cache::lock('admin:db-backup-restore', 120);
        if (!$lock->get()) {
            return back()->with('error', 'A database backup or restore operation is already in progress. Please wait and try again.');
        }

        try {
            $safeFilename = $backupService->safeBackupFilename($backup->filename);
            if ($safeFilename !== null) {
                $relativePath = 'backups/' . $safeFilename;
                $filepath = $backupService->containedLocalBackupPath($safeFilename);
                if ($filepath !== null && is_file($filepath)) {
                    @unlink($filepath);
                }
                $backupService->deleteFromRemoteDisk($relativePath);
            }

            $deletedName = $backup->filename;
            $backup->delete();

            activity('system')
                ->causedBy(Auth::user())
                ->withProperties(['filename' => $deletedName, 'ip' => request()->ip()])
                ->log('Deleted database backup');
            $this->alertAdmins('backup_deleted', 'Backup deleted', "{$deletedName} was deleted");

            return back()->with('success', 'Backup deleted successfully!');
        } finally {
            $lock->release();
        }
    }

    /**
     * Revoke any restored Sanctum API tokens and stale sessions from the snapshot
     * so previously revoked/compromised credentials never regain access after restore.
     */
    private function revokeRestoredSessionsAndTokens(Request $request): void
    {
        $nowTs = microtime(true);

        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('personal_access_tokens')) {
                DB::table('personal_access_tokens')->delete();
            }
        } catch (\Throwable) {
        }

        try {
            // Invalidate restored remember-me cookies for all other accounts so pre-revocation tokens cannot log back in
            if (\Illuminate\Support\Facades\Schema::hasTable('users')) {
                $actorId = Auth::id();
                $query = DB::table('users');
                if ($actorId !== null) {
                    $query->where('id', '!=', (int) $actorId);
                }
                $query->update(['remember_token' => null]);
            }
        } catch (\Throwable) {
        }

        try {
            // Cross-driver global session invalidation (enforced in CheckAccountStatus for file/cookie/redis/database drivers)
            \Illuminate\Support\Facades\Cache::put('global_session_invalidated_at', $nowTs, now()->addDays(7));

            $sessionTable = (string) config('session.table', 'sessions');
            if (\Illuminate\Support\Facades\Schema::hasTable($sessionTable)) {
                $currentSessionId = $request->hasSession() ? $request->session()->getId() : null;
                $query = DB::table($sessionTable);
                if (is_string($currentSessionId) && $currentSessionId !== '') {
                    $query->where('id', '!=', $currentSessionId);
                }
                $query->delete();
            }
            if ($request->hasSession()) {
                $request->session()->regenerate();
                $request->session()->put('auth_session_established_at', $nowTs + 0.001);
            }
        } catch (\Throwable) {
        }
    }

    private function flushPostRestoreCaches(): void
    {
        try {
            Setting::flushCache();
            AnalyticsService::forgetAdminDashboardCache();
            AnalyticsService::forgetCalendarCache();
            SidebarComposer::forgetAllAdminCaches();
        } catch (\Throwable) {
        }
    }
}
