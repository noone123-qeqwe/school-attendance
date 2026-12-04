<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BackupLog;
use App\Models\Setting;
use App\Services\AnalyticsService;
use App\Services\ExcuseAttachmentStorage;
use App\Services\PostgresBackupService;
use App\View\Composers\SidebarComposer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class BackupController extends Controller
{
    public function index()
    {
        abort_if(!Auth::user()?->isSuperAdmin(), 403);
        return redirect()->route('admin.system-update.index', ['tab' => 'backups']);
    }

    public function create()
    {
        abort_if(!Auth::user()?->isSuperAdmin(), 403);

        $lock = Cache::lock('admin:db-backup-restore', 120);
        if (!$lock->get()) {
            if (request()->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Another backup or restore operation is already in progress.'], 409);
            }
            return back()->with('error', 'Another backup or restore operation is already in progress.');
        }

        try {
            if (DB::connection()->getDriverName() === 'pgsql') {
                return $this->createPostgresBackup();
            }

            $handle = null;
            $inTransaction = false;
            $filepath = null;

            try {
                $filename = 'backup_' . date('Y_m_d_His') . '_' . bin2hex(random_bytes(8)) . '.sql';
                $path = storage_path('app/backups');
                if (!file_exists($path)) {
                    mkdir($path, 0700, true);
                }
                $filepath = $path . '/' . $filename;

                $handle = fopen($filepath, 'wb');
                if (!$handle) {
                    throw new \RuntimeException('Cannot open file for writing.');
                }
                @chmod($filepath, 0600);

                $driver = DB::connection()->getDriverName();
                if ($driver === 'mysql') {
                    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                }
                DB::beginTransaction();
                $inTransaction = true;

                $pdo = DB::connection()->getPdo();

                if ($driver === 'sqlite') {
                    fwrite($handle, "PRAGMA foreign_keys = OFF;\nBEGIN TRANSACTION;\n\n");
                    $tables = DB::select("SELECT name, sql FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'");
                    foreach ($tables as $table) {
                        $tableName = (string) $table->name;
                        $escapedTable = str_replace('`', '``', $tableName);
                        $createSql = (string) $table->sql;
                        fwrite($handle, "-- Table structure for `{$escapedTable}`\n\nDROP TABLE IF EXISTS `{$escapedTable}`;\n{$createSql};\n\n");

                        $cursor = DB::table($tableName)->cursor();
                        $hasRows = false;
                        foreach ($cursor as $row) {
                            if (!$hasRows) {
                                fwrite($handle, "-- Dumping data for table `{$escapedTable}`\n\n");
                                $hasRows = true;
                            }
                            $rowArr = (array) $row;
                            $keys = array_map(static fn ($k) => '`' . str_replace('`', '``', (string) $k) . '`', array_keys($rowArr));
                            $values = array_map(static function ($v) use ($pdo) {
                                return is_null($v) ? 'NULL' : $pdo->quote((string) $v);
                            }, array_values($rowArr));
                            fwrite($handle, "INSERT INTO `{$escapedTable}` (" . implode(', ', $keys) . ') VALUES (' . implode(', ', $values) . ");\n");
                        }
                        if ($hasRows) {
                            fwrite($handle, "\n");
                        }
                    }
                    fwrite($handle, "COMMIT;\nPRAGMA foreign_keys = ON;\n");
                } else {
                    fwrite($handle, "/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;\nSET FOREIGN_KEY_CHECKS=0;\n\n");
                    $tables = DB::select('SHOW TABLES');
                    foreach ($tables as $table) {
                        $tableName = (string) array_values((array) $table)[0];
                        $escapedTable = str_replace('`', '``', $tableName);
                        $createTable = DB::select("SHOW CREATE TABLE `{$escapedTable}`")[0];
                        fwrite($handle, "-- Table structure for `{$escapedTable}`\n\nDROP TABLE IF EXISTS `{$escapedTable}`;\n" . array_values((array) $createTable)[1] . ";\n\n");

                        $cursor = DB::table($tableName)->cursor();
                        $hasRows = false;
                        foreach ($cursor as $row) {
                            if (!$hasRows) {
                                fwrite($handle, "-- Dumping data for table `{$escapedTable}`\n\n");
                                $hasRows = true;
                            }
                            $rowArr = (array) $row;
                            $keys = array_map(static fn ($k) => '`' . str_replace('`', '``', (string) $k) . '`', array_keys($rowArr));
                            $values = array_map(static function ($v) use ($pdo) {
                                return is_null($v) ? 'NULL' : $pdo->quote((string) $v);
                            }, array_values($rowArr));
                            fwrite($handle, "INSERT INTO `{$escapedTable}` (" . implode(', ', $keys) . ') VALUES (' . implode(', ', $values) . ");\n");
                        }
                        if ($hasRows) {
                            fwrite($handle, "\n");
                        }
                    }
                    fwrite($handle, "SET FOREIGN_KEY_CHECKS=1;\n/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;\n");
                }

                DB::commit();
                $inTransaction = false;
                fclose($handle);
                $handle = null;

                $backup = BackupLog::create([
                    'filename' => $filename,
                    'path' => 'backups/' . $filename,
                    'size' => filesize($filepath),
                ]);
                $this->persistBackupToRemoteDisk($filepath, 'backups/' . $filename);

                activity('system')
                    ->performedOn($backup)
                    ->causedBy(Auth::user())
                    ->withProperties(['filename' => $filename, 'size' => $backup->size, 'ip' => request()->ip()])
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
                if ($inTransaction && DB::transactionLevel() > 0) {
                    DB::rollBack();
                }
                if ($handle && is_resource($handle)) {
                    fclose($handle);
                    $handle = null;
                }
                if ($filepath && file_exists($filepath)) {
                    @unlink($filepath);
                }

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
                if ($handle && is_resource($handle)) {
                    fclose($handle);
                }
            }
        } finally {
            $lock->release();
        }
    }

    private function createPostgresBackup()
    {
        $filepath = null;

        try {
            $filename = 'backup_' . date('Y_m_d_His') . '_' . bin2hex(random_bytes(8)) . '.sql';
            $path = storage_path('app/backups');
            File::ensureDirectoryExists($path, 0700, true);
            $filepath = $path . '/' . $filename;

            app(PostgresBackupService::class)->dumpTo($filepath);
            if (!is_file($filepath) || filesize($filepath) === 0) {
                throw new \RuntimeException('PostgreSQL backup did not produce a usable file.');
            }
            @chmod($filepath, 0600);

            $backup = BackupLog::create([
                'filename' => $filename,
                'path' => 'backups/' . $filename,
                'size' => filesize($filepath),
            ]);
            $this->persistBackupToRemoteDisk($filepath, 'backups/' . $filename);

            activity('system')
                ->performedOn($backup)
                ->causedBy(Auth::user())
                ->withProperties(['filename' => $filename, 'size' => $backup->size, 'ip' => request()->ip()])
                ->log('Created database backup');

            if (request()->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Backup created successfully!',
                    'backup' => $backup,
                ], 200, ['Cache-Control' => 'private, no-store']);
            }

            return back()->with('success', 'Backup created successfully!');
        } catch (\Throwable $exception) {
            if ($filepath && file_exists($filepath)) {
                @unlink($filepath);
            }

            Log::warning('PostgreSQL backup failed.', [
                'admin_id' => Auth::id(),
                'exception' => get_class($exception),
            ]);

            if (request()->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Backup creation failed.'], 500);
            }

            return back()->with('error', 'Backup creation failed.');
        }
    }

    public function restore(BackupLog $backup)
    {
        abort_if(!Auth::user()?->isSuperAdmin(), 403);

        $safeFilename = $this->safeBackupFilename($backup->filename);
        if ($safeFilename === null) {
            return back()->with('error', 'Invalid backup filename.');
        }

        $lock = Cache::lock('admin:db-backup-restore', 120);
        if (!$lock->get()) {
            return back()->with('error', 'Another backup or restore operation is already in progress.');
        }

        try {
            $filepath = $this->resolveLocalBackupPath($safeFilename, 'backups/' . $safeFilename);
            if (!$filepath || !file_exists($filepath)) {
                return back()->with('error', 'Backup file not found on disk.');
            }

            $this->executeSqlFile($filepath);
            $this->flushPostRestoreCaches();

            activity('system')
                ->causedBy(Auth::user())
                ->withProperties(['filename' => $safeFilename, 'backup_id' => $backup->id, 'ip' => request()->ip()])
                ->log('Restored database from backup');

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

    public function uploadRestore(Request $request)
    {
        abort_if(!Auth::user()?->isSuperAdmin(), 403);

        $request->validate([
            'backup_file' => 'required|file|max:10240',
        ]);

        $file = $request->file('backup_file');
        $ext = strtolower($file->getClientOriginalExtension());
        if (!in_array($ext, ['sql', 'txt'], true)) {
            return back()->with('error', 'Please upload a valid .sql backup file.');
        }

        $lock = Cache::lock('admin:db-backup-restore', 120);
        if (!$lock->get()) {
            return back()->with('error', 'Another backup or restore operation is already in progress.');
        }

        // Never use a client supplied filename as part of a filesystem path.
        $filename = 'uploaded_restore_' . date('Y_m_d_His') . '_' . bin2hex(random_bytes(16)) . '.sql';
        $path = storage_path('app/backups');
        $targetPath = $path . '/' . $filename;
        $restored = false;

        try {
            File::ensureDirectoryExists($path, 0700, true);
            $file->move($path, $filename);
            @chmod($targetPath, 0600);

            $this->executeSqlFile($targetPath);
            $restored = true;
            $this->flushPostRestoreCaches();

            try {
                $backupLog = BackupLog::create([
                    'filename' => $filename,
                    'path' => 'backups/' . $filename,
                    'size' => filesize($targetPath),
                ]);
                $this->persistBackupToRemoteDisk($targetPath, 'backups/' . $filename);

                activity('system')
                    ->performedOn($backupLog)
                    ->causedBy(Auth::user())
                    ->withProperties(['filename' => $filename, 'ip' => $request->ip()])
                    ->log('Restored database from uploaded backup');
            } catch (\Throwable $logErr) {
                Log::warning('Post-restore backup log warning.', ['exception' => get_class($logErr)]);
            }

            return back()->with('success', 'Database successfully restored from uploaded file!');
        } catch (\Throwable $e) {
            if (!$restored && file_exists($targetPath)) {
                @unlink($targetPath);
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

    /**
     * Validate SQL dump content before executing against any database engine.
     */
    private function assertSafeSqlFile(string $filepath): void
    {
        $handle = @fopen($filepath, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('Backup file could not be opened for validation.');
        }

        $inCopyStdin = false;
        try {
            while (($line = fgets($handle)) !== false) {
                $trimmed = ltrim($line);

                if ($inCopyStdin) {
                    if (rtrim($line, "\r\n") === '\.') {
                        $inCopyStdin = false;
                    }
                    continue;
                }

                // Reject psql meta-commands (\!, \i, \o, \g, \copy, etc.)
                if (str_starts_with($trimmed, '\\')) {
                    throw new \RuntimeException('Backup file contains disallowed shell/meta commands.');
                }

                if (preg_match('/^\s*COPY\b.*\bFROM\s+stdin\s*;/i', $line)) {
                    $inCopyStdin = true;
                    continue;
                }

                if (preg_match('/\bINTO\s+(?:OUTFILE|DUMPFILE)\b/i', $line)
                    || preg_match('/\bLOAD_FILE\s*\(/i', $line)
                    || preg_match('/\bLOAD\s+DATA\b/i', $line)
                    || preg_match('/\bATTACH\s+DATABASE\b/i', $line)
                    || preg_match('/\bLOAD_EXTENSION\s*\(/i', $line)
                    || preg_match('/\bCOPY\b.*\b(?:FROM|TO)\s+PROGRAM\b/i', $line)
                    || preg_match('/\bLANGUAGE\s+(?:c|internal|plpython\w*|plperl\w*|plsh)\b/i', $line)) {
                    throw new \RuntimeException('Backup file contains disallowed SQL directives.');
                }
            }
        } finally {
            fclose($handle);
        }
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

        $this->assertSafeSqlFile($filepath);

        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            app(PostgresBackupService::class)->restoreFrom($filepath);
            return;
        }

        $pdo = DB::connection()->getPdo();

        if ($driver === 'mysql') {
            DB::statement('SET FOREIGN_KEY_CHECKS=0;');
        } elseif ($driver === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = OFF;');
        }

        $handle = fopen($filepath, 'rb');
        if (!$handle) {
            throw new \RuntimeException("Cannot open backup file for reading.");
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
            $inBlockComment = false;
            $inLineComment = false;
            $escapeNext = false;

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

            while (($chunk = fread($handle, 65536)) !== false && $chunk !== '') {
                $len = strlen($chunk);
                for ($i = 0; $i < $len; $i++) {
                    $ch = $chunk[$i];
                    $next = ($i + 1 < $len) ? $chunk[$i + 1] : '';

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
                        } elseif ($ch === '\\' && $driver === 'mysql') {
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
                        if ($ch === '"') {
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

                    // Outside quotes and comments
                    if ($ch === '-' && $next === '-') {
                        $inLineComment = true;
                        $i++;
                        continue;
                    }
                    if ($ch === '/' && $next === '*') {
                        $next2 = ($i + 2 < $len) ? $chunk[$i + 2] : '';
                        if ($next2 !== '!') {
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

                    if ($ch === ';') {
                        $buffer .= ';';
                        $executeStatement($buffer);
                        $buffer = '';
                        continue;
                    }

                    $buffer .= $ch;
                }
            }

            if ($inSingleQuote || $inDoubleQuote || $inBacktick) {
                throw new \RuntimeException('Backup SQL contains an unterminated quoted literal.');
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
                if ($driver === 'mysql') {
                    DB::statement('SET FOREIGN_KEY_CHECKS=1;');
                } elseif ($driver === 'sqlite') {
                    DB::statement('PRAGMA foreign_keys = ON;');
                }
            } catch (\Throwable $ignored) {
            }
        }
    }

    public function download(BackupLog $backup)
    {
        abort_if(!Auth::user()?->isSuperAdmin(), 403);

        $safeFilename = $this->safeBackupFilename($backup->filename);
        if ($safeFilename === null) {
            return back()->with('error', 'Invalid backup filename.');
        }

        $filepath = $this->resolveLocalBackupPath($safeFilename, 'backups/' . $safeFilename);

        if ($filepath && file_exists($filepath)) {
            activity('system')
                ->performedOn($backup)
                ->causedBy(Auth::user())
                ->withProperties(['filename' => $safeFilename, 'ip' => request()->ip()])
                ->log('Downloaded database backup');

            return response()->download($filepath, $safeFilename, [
                'Content-Type' => 'application/octet-stream',
                'Cache-Control' => 'private, no-store, no-cache, must-revalidate',
                'Pragma' => 'no-cache',
            ]);
        }

        return back()->with('error', 'Backup file not found.');
    }

    public function destroy(BackupLog $backup)
    {
        abort_if(!Auth::user()?->isSuperAdmin(), 403);

        $safeFilename = $this->safeBackupFilename($backup->filename);
        if ($safeFilename !== null) {
            $relativePath = 'backups/' . $safeFilename;
            $filepath = $this->containedLocalBackupPath($safeFilename);
            if ($filepath !== null && is_file($filepath)) {
                @unlink($filepath);
            }
            $this->deleteBackupFromRemoteDisk($relativePath);
        }

        $deletedName = $backup->filename;
        $backup->delete();

        activity('system')
            ->causedBy(Auth::user())
            ->withProperties(['filename' => $deletedName, 'ip' => request()->ip()])
            ->log('Deleted database backup');

        return back()->with('success', 'Backup deleted successfully!');
    }

    private function safeBackupFilename(?string $filename): ?string
    {
        if (!is_string($filename) || trim($filename) === '') {
            return null;
        }

        $base = basename(str_replace('\\', '/', trim($filename)));
        if (!preg_match('/^[A-Za-z0-9._-]+\.sql$/', $base) || str_contains($base, '..')) {
            return null;
        }

        return $base;
    }

    private function containedLocalBackupPath(string $safeFilename): ?string
    {
        $baseDir = realpath(storage_path('app/backups'));
        if ($baseDir === false) {
            return null;
        }

        $candidate = storage_path('app/backups/' . $safeFilename);
        $real = realpath($candidate);
        if ($real === false) {
            return null;
        }

        $prefix = rtrim($baseDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (!str_starts_with($real, $prefix)) {
            return null;
        }

        return $real;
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

    private function remoteBackupDisk(): ?string
    {
        try {
            $disk = app(ExcuseAttachmentStorage::class)->diskName();
            return $disk !== 'local' ? $disk : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function persistBackupToRemoteDisk(string $localPath, string $relativePath): void
    {
        $disk = $this->remoteBackupDisk();
        if (!$disk || !is_file($localPath)) {
            return;
        }

        $stream = fopen($localPath, 'rb');
        if ($stream === false) {
            return;
        }

        try {
            $options = $disk === 's3'
                ? ['visibility' => 'private', 'ServerSideEncryption' => 'AES256']
                : ['visibility' => 'private'];
            $stored = Storage::disk($disk)->put($relativePath, $stream, $options);
            if (!$stored && $disk === 's3') {
                rewind($stream);
                Storage::disk($disk)->put($relativePath, $stream, ['visibility' => 'private']);
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to persist database backup to remote storage disk.', [
                'disk' => $disk,
                'exception' => get_class($e),
            ]);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function resolveLocalBackupPath(string $safeFilename, string $relativePath): ?string
    {
        $contained = $this->containedLocalBackupPath($safeFilename);
        if ($contained !== null && is_file($contained)) {
            return $contained;
        }

        $disk = $this->remoteBackupDisk();
        if (!$disk) {
            return null;
        }

        $localPath = storage_path('app/backups/' . $safeFilename);
        $tmpPath = $localPath . '.tmp.' . bin2hex(random_bytes(6));

        try {
            $storage = Storage::disk($disk);
            if (!$storage->exists($relativePath)) {
                return null;
            }

            $stream = $storage->readStream($relativePath);
            if (!is_resource($stream)) {
                return null;
            }

            File::ensureDirectoryExists(dirname($localPath), 0700, true);
            $target = fopen($tmpPath, 'wb');
            if ($target === false) {
                fclose($stream);
                return null;
            }

            stream_copy_to_stream($stream, $target);
            fclose($target);
            fclose($stream);
            @chmod($tmpPath, 0600);

            if (!@rename($tmpPath, $localPath)) {
                @unlink($tmpPath);
                return null;
            }

            return $this->containedLocalBackupPath($safeFilename);
        } catch (\Throwable $e) {
            if (file_exists($tmpPath)) {
                @unlink($tmpPath);
            }
            Log::warning('Failed to hydrate backup from remote storage disk.', [
                'disk' => $disk,
                'exception' => get_class($e),
            ]);
            return null;
        }
    }

    private function deleteBackupFromRemoteDisk(string $relativePath): void
    {
        $disk = $this->remoteBackupDisk();
        if (!$disk) {
            return;
        }

        try {
            $storage = Storage::disk($disk);
            if ($storage->exists($relativePath)) {
                $storage->delete($relativePath);
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to remove backup from remote storage disk.', [
                'disk' => $disk,
                'exception' => get_class($e),
            ]);
        }
    }
}
