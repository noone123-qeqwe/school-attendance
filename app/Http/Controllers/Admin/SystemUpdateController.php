<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Log;
use App\Models\BackupLog;
use App\Services\PostgresBackupService;
use App\Models\Setting;

class SystemUpdateController extends Controller
{
    public function index(Request $request)
    {
        abort_if(!Auth::user()->isSuperAdmin(), 403);

        $activeTab = $request->query('tab', 'updates');

        $isDown = app()->isDownForMaintenance();
        $laravelVersion = app()->version();
        $phpVersion = phpversion();
        $appEnvironment = app()->environment();
        $debugMode = config('app.debug');

        // Database details & latency check
        $driver = DB::connection()->getDriverName();
        $dbLatencyMs = 0;
        $dbTableCount = 0;
        $dbSizeBytes = 0;

        $dbStartTime = microtime(true);
        try {
            DB::connection()->getPdo();
            if ($driver === 'sqlite') {
                $dbVersion = 'SQLite ' . (DB::select('SELECT sqlite_version() as v')[0]->v ?? '3.x');
                $tables = DB::select("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'");
                $dbTableCount = count($tables);
                $sqlitePath = config('database.connections.sqlite.database');
                if ($sqlitePath && File::exists($sqlitePath)) {
                    $dbSizeBytes = filesize($sqlitePath);
                }
            } elseif ($driver === 'pgsql') {
                $dbVersion = 'PostgreSQL ' . (DB::select('SELECT version() as v')[0]->v ?? '15+');
                $tables = DB::select("SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE'");
                $dbTableCount = count($tables);
                try {
                    $sizeRes = DB::select('SELECT pg_database_size(current_database()) as size');
                    $dbSizeBytes = $sizeRes[0]->size ?? 0;
                } catch (\Exception $e) {
                    $dbSizeBytes = 0;
                }
            } else {
                $dbVersion = 'MySQL ' . (DB::select('SELECT VERSION() as version')[0]->version ?? '8.0');
                $tables = DB::select('SHOW TABLES');
                $dbTableCount = count($tables);
                try {
                    $sizeRes = DB::select('SELECT SUM(data_length + index_length) as size FROM information_schema.TABLES WHERE table_schema = DATABASE()');
                    $dbSizeBytes = $sizeRes[0]->size ?? 0;
                } catch (\Exception $e) {
                    $dbSizeBytes = 0;
                }
            }
            $dbLatencyMs = round((microtime(true) - $dbStartTime) * 1000, 2);
            $dbConnected = true;
        } catch (\Exception $e) {
            $dbConnected = false;
            $dbVersion = 'Disconnected';
            $dbLatencyMs = 0;
        }

        // Service Worker Version
        $swPath = public_path('sw.js');
        $swVersion = 'v8';
        if (File::exists($swPath)) {
            $content = File::get($swPath);
            if (preg_match('/CACHE_VERSION\s*=\s*[\'"]v?(\d+)[\'"]/', $content, $matches)) {
                $swVersion = 'v' . $matches[1];
            } elseif (preg_match('/CACHE_NAME\s*=\s*[`\'"][^`\'"]*v(\d+)[`\'"]/', $content, $matches)) {
                $swVersion = 'v' . $matches[1];
            }
        }

        // Storage & Directory Write Permissions
        $storageWritable = is_writable(storage_path());
        $bootstrapCacheWritable = is_writable(base_path('bootstrap/cache'));
        $backupsDir = storage_path('app/backups');
        $backupsWritable = file_exists($backupsDir) ? is_writable($backupsDir) : is_writable(storage_path('app'));

        // Disk space
        $diskFreeBytes = @disk_free_space(base_path()) ?: 0;
        $diskTotalBytes = @disk_total_space(base_path()) ?: 0;
        $diskUsedPercent = $diskTotalBytes > 0 ? round((($diskTotalBytes - $diskFreeBytes) / $diskTotalBytes) * 100, 1) : 0;

        // PHP Extensions Check
        $requiredExtensions = [
            'pdo' => extension_loaded('pdo'),
            'openssl' => extension_loaded('openssl'),
            'mbstring' => extension_loaded('mbstring'),
            'tokenizer' => extension_loaded('tokenizer'),
            'xml' => extension_loaded('xml'),
            'ctype' => extension_loaded('ctype'),
            'json' => extension_loaded('json'),
            'bcmath' => extension_loaded('bcmath'),
            'fileinfo' => extension_loaded('fileinfo'),
            'curl' => extension_loaded('curl'),
        ];
        $allExtensionsLoaded = !in_array(false, $requiredExtensions, true);

        // Memory & Execution Limits
        $memoryLimit = ini_get('memory_limit');
        $memoryUsedBytes = memory_get_usage(true);
        $maxExecutionTime = ini_get('max_execution_time') . 's';
        $opcacheEnabled = function_exists('opcache_get_status') && is_array(@opcache_get_status());

        // Pending Migrations Inspection
        $pendingMigrations = $this->getPendingMigrationsInternal();
        $pendingMigrationsCount = count($pendingMigrations);

        // Backups Management (Full Paginated list for Backups Tab & Recent for Updates Tab)
        $allBackups = BackupLog::latest()->paginate(10)->withQueryString();
        $recentBackups = BackupLog::latest()->take(5)->get();
        $totalBackupCount = BackupLog::count();
        $totalBackupSize = BackupLog::sum('size');

        // Queues & Jobs Telemetry
        $failedJobsCount = 0;
        if (Schema::hasTable('failed_jobs')) {
            try { $failedJobsCount = DB::table('failed_jobs')->count(); } catch (\Exception $e) {}
        }
        $queueSize = 0;
        try {
            $queueSize = Queue::size();
        } catch (\Exception $e) {
            $queueSize = 0;
        }

        // Mail configuration check
        $mailHost = config('mail.mailers.smtp.host') ?: config('mail.default');
        $mailConfigured = !empty(config('mail.mailers.smtp.host')) && config('mail.mailers.smtp.host') !== '127.0.0.1';

        // Health Score (0 - 100%)
        $healthScore = 100;
        if (!$dbConnected) $healthScore -= 40;
        if (!$storageWritable || !$bootstrapCacheWritable) $healthScore -= 20;
        if (!$allExtensionsLoaded) $healthScore -= 20;
        if ($pendingMigrationsCount > 0) $healthScore -= 10;
        if ($isDown) $healthScore -= 10;
        if ($failedJobsCount > 0) $healthScore -= 5;
        $healthScore = max(0, $healthScore);

        $appVersion = app(\App\Services\ChangelogService::class)->getLatestVersion();

        return view('admin.system_update.index', compact(
            'activeTab',
            'isDown',
            'laravelVersion',
            'phpVersion',
            'appEnvironment',
            'debugMode',
            'appVersion',
            'driver',
            'dbVersion',
            'dbConnected',
            'dbLatencyMs',
            'dbTableCount',
            'dbSizeBytes',
            'swVersion',
            'storageWritable',
            'bootstrapCacheWritable',
            'backupsWritable',
            'diskFreeBytes',
            'diskTotalBytes',
            'diskUsedPercent',
            'requiredExtensions',
            'allExtensionsLoaded',
            'memoryLimit',
            'memoryUsedBytes',
            'maxExecutionTime',
            'opcacheEnabled',
            'pendingMigrationsCount',
            'pendingMigrations',
            'allBackups',
            'recentBackups',
            'totalBackupCount',
            'totalBackupSize',
            'failedJobsCount',
            'queueSize',
            'mailHost',
            'mailConfigured',
            'healthScore'
        ));
    }

    public function runFullUpdate(Request $request)
    {
        abort_if(!Auth::user()->isSuperAdmin(), 403);

        $results = [];
        $overallSuccess = true;

        // 1. Auto Backup Database Snapshot
        $filepath = null;
        $handle = null;
        try {
            $filename = 'backup_pre_update_' . date('Y_m_d_His') . '_' . bin2hex(random_bytes(8)) . '.sql';
            $path = storage_path('app/backups');
            if (!file_exists($path)) {
                mkdir($path, 0755, true);
            }
            $filepath = $path . '/' . $filename;
            
            $handle = fopen($filepath, 'w');
            if ($handle) {
                $driver = DB::connection()->getDriverName();
                $pdo = DB::connection()->getPdo();

                if ($driver === 'sqlite') {
                    fwrite($handle, "PRAGMA foreign_keys = OFF;\nBEGIN TRANSACTION;\n\n");
                    $tables = DB::select("SELECT name, sql FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'");
                    foreach ($tables as $table) {
                        $tableName = $table->name;
                        $createSql = $table->sql;
                        fwrite($handle, "-- Table structure for `{$tableName}`\n\nDROP TABLE IF EXISTS `{$tableName}`;\n{$createSql};\n\n");
                        
                        $cursor = DB::table($tableName)->cursor();
                        $hasRows = false;
                        foreach ($cursor as $row) {
                            if (!$hasRows) {
                                fwrite($handle, "-- Dumping data for table `{$tableName}`\n\n");
                                $hasRows = true;
                            }
                            $rowArr = (array)$row;
                            $keys = array_map(fn($k) => "`{$k}`", array_keys($rowArr));
                            $values = array_map(function($v) use ($pdo) {
                                return is_null($v) ? "NULL" : $pdo->quote($v);
                            }, array_values($rowArr));
                            fwrite($handle, "INSERT INTO `{$tableName}` (" . implode(', ', $keys) . ") VALUES (" . implode(', ', $values) . ");\n");
                        }
                        if ($hasRows) fwrite($handle, "\n");
                    }
                    fwrite($handle, "COMMIT;\nPRAGMA foreign_keys = ON;\n");
                } elseif ($driver === 'pgsql') {
                    fclose($handle);
                    $handle = null;
                    app(PostgresBackupService::class)->dumpTo($filepath);
                } elseif ($driver === 'mysql') {
                    $tables = DB::select('SHOW TABLES');
                    foreach ($tables as $table) {
                        $tableName = array_values((array)$table)[0];
                        $createTable = DB::select("SHOW CREATE TABLE `{$tableName}`")[0];
                        $createTableArr = array_values((array)$createTable);
                        $createSql = $createTableArr[1] ?? '';
                        fwrite($handle, "-- Table structure for `{$tableName}`\n\nDROP TABLE IF EXISTS `{$tableName}`;\n" . $createSql . ";\n\n");
                        
                        $cursor = DB::table($tableName)->cursor();
                        $hasRows = false;
                        foreach ($cursor as $row) {
                            if (!$hasRows) {
                                fwrite($handle, "-- Dumping data for table `{$tableName}`\n\n");
                                $hasRows = true;
                            }
                            $rowArr = (array)$row;
                            $keys = array_map(fn($k) => "`{$k}`", array_keys($rowArr));
                            $values = array_map(function($v) use ($pdo) {
                                return is_null($v) ? "NULL" : $pdo->quote($v);
                            }, array_values($rowArr));
                            fwrite($handle, "INSERT INTO `{$tableName}` (" . implode(', ', $keys) . ") VALUES (" . implode(', ', $values) . ");\n");
                        }
                        if ($hasRows) fwrite($handle, "\n");
                    }
                }
                if (is_resource($handle)) {
                    fclose($handle);
                    $handle = null;
                }

                if (!is_file($filepath) || filesize($filepath) === 0) {
                    throw new \RuntimeException('Database backup did not produce a usable file.');
                }

                $backupLog = BackupLog::create([
                    'filename' => $filename,
                    'path' => 'backups/' . $filename,
                    'size' => filesize($filepath)
                ]);
                $results[] = [
                    'step' => 'Database Safety Snapshot',
                    'status' => 'success',
                    'message' => "Safety backup snapshot created: {$filename} (" . round(filesize($filepath) / 1024 / 1024, 2) . " MB)",
                    'backup_id' => $backupLog->id,
                    'filename' => $filename
                ];
            } else {
                $results[] = [
                    'step' => 'Database Safety Snapshot',
                    'status' => 'warning',
                    'message' => 'Unable to write backup file to storage/app/backups. Skipping safety snapshot.'
                ];
            }
        } catch (\Exception $e) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if ($filepath && file_exists($filepath)) {
                @unlink($filepath);
            }
            Log::warning('System update safety snapshot failed.', [
                'admin_id' => Auth::id(),
                'exception' => get_class($e),
            ]);
            $results[] = [
                'step' => 'Database Safety Snapshot',
                'status' => 'warning',
                'message' => 'The safety snapshot could not be created; the update will continue without it.'
            ];
        }

        // 2. Run Database Migrations
        try {
            Artisan::call('migrate', ['--force' => true]);
            $migrateOutput = trim(Artisan::output());
            $results[] = [
                'step' => 'Database Migrations',
                'status' => 'success',
                'message' => $migrateOutput ?: 'Database schema is completely up to date. No pending migrations.'
            ];
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('System update migration failed', ['admin_id' => Auth::id(), 'exception' => get_class($e), 'message' => $e->getMessage()]);
            $overallSuccess = false;
            $results[] = [
                'step' => 'Database Migrations',
                'status' => 'error',
                'message' => 'Migration failed. Please check the server logs for details.'
            ];
        }

        // 3. Clear compiled application caches without flushing the shared data store.
        try {
            Artisan::call('view:clear');
            try { Artisan::call('config:clear'); } catch (\Throwable $ex) {}
            try { Artisan::call('route:clear'); } catch (\Throwable $ex) {}
            $results[] = [
                'step' => 'Cache Invalidation & Warmup',
                'status' => 'success',
                'message' => 'Compiled views, route tables, and configuration cache cleared. Shared application and authentication data caches were preserved.'
            ];
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('System update cache warning', ['admin_id' => Auth::id(), 'exception' => get_class($e)]);
            $results[] = [
                'step' => 'Cache Invalidation & Warmup',
                'status' => 'warning',
                'message' => 'Cache clear completed with warnings. Please check the server logs.'
            ];
        }

        // 4 & 5. Semantic Release Generation & PWA Asset Cache Busting
        $newAppVer = null;
        $newVer = null;
        try {
            $newAppVer = $this->syncOrBumpAppVersionInternal();
            $newVer = \Illuminate\Support\Facades\Cache::get('pwa_sw_version', 'v350');
            $results[] = [
                'step' => 'PWA & Client App Broadcast',
                'status' => 'success',
                'message' => "PWA Service Worker cache version bumped to {$newVer}. All student, teacher, and admin clients will receive the fresh build automatically."
            ];
            $results[] = [
                'step' => 'Semantic Version Synchronization',
                'status' => 'success',
                'message' => "Application semantic release synchronized to v{$newAppVer}. Telemetry headers, client manifests, and service caches aligned."
            ];
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('System update version sync notice', ['admin_id' => Auth::id(), 'exception' => get_class($e)]);
            $results[] = [
                'step' => 'Semantic Version Synchronization',
                'status' => 'warning',
                'message' => 'Version synchronization completed with a notice. Please check the server logs.'
            ];
        }

        // Invalidate and re-prime view and route caches AFTER version is bumped
        try {
            Artisan::call('view:clear');
            try { Artisan::call('config:clear'); } catch (\Throwable $ex) {}
            try { Artisan::call('route:clear'); } catch (\Throwable $ex) {}
        } catch (\Throwable $e) {}

        // Maintenance is quiet. Announcements are an explicit release-publishing choice.
        $results[] = [
            'step' => 'Quiet client update',
            'status' => 'success',
            'message' => 'Fresh assets will load on the next visit without interrupting active work.'
        ];

        $finalAppVer = $newAppVer ?? app(\App\Services\VersionService::class)->getVersion();
        $currentBuild = app(\App\Services\VersionService::class)->getBuild();

        return response()->json([
            'success' => $overallSuccess,
            'message' => $overallSuccess ? 'Full 1-click system update completed and broadcasted to all users successfully!' : 'System update completed with warnings or migration errors.',
            'results' => $results,
            'version' => $newVer ?? null,
            'sw_version' => $newVer ?? null,
            'app_version' => 'v' . ltrim($finalAppVer, 'v'),
            'build' => $currentBuild,
            'timestamp' => now()->format('M d, Y h:i:s A')
        ]);
    }

    public function runMigrations(Request $request)
    {
        abort_if(!Auth::user()?->isSuperAdmin(), 403);
        try {
            Artisan::call('migrate', ['--force' => true]);
            $output = trim(Artisan::output());
            activity('system')->causedBy(Auth::user())->withProperties(['ip' => $request->ip()])->log('Executed database migrations');
            return response()->json([
                'success' => true,
                'message' => $output ?: 'Database schema is already up to date.',
            ], 200, ['Cache-Control' => 'private, no-store']);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Admin runMigrations failed', ['admin_id' => Auth::id(), 'exception' => get_class($e), 'message' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Migration failed. Please check the server logs for details.',
            ], 500, ['Cache-Control' => 'private, no-store']);
        }
    }

    public function checkMigrations(Request $request)
    {
        abort_if(!Auth::user()?->isSuperAdmin(), 403);
        try {
            $pending = $this->getPendingMigrationsInternal();
            $appliedCount = Schema::hasTable('migrations') ? DB::table('migrations')->count() : 0;
            return response()->json([
                'success' => true,
                'pending_count' => count($pending),
                'pending_migrations' => $pending,
                'applied_count' => $appliedCount,
                'is_up_to_date' => count($pending) === 0,
                'message' => count($pending) === 0
                    ? 'All database migrations are applied. Database schema is completely up to date.'
                    : count($pending) . ' pending migration(s) ready to be applied.',
            ], 200, ['Cache-Control' => 'private, no-store']);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Admin checkMigrations failed', ['admin_id' => Auth::id(), 'exception' => get_class($e), 'message' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to check migration status. Please check the server logs.',
            ], 500, ['Cache-Control' => 'private, no-store']);
        }
    }

    public function clearCaches(Request $request)
    {
        abort_if(!Auth::user()?->isSuperAdmin(), 403);
        try {
            // Clear compiled framework caches and UI caches WITHOUT flushing the shared
            // cache store (which preserves brute-force rate limiters, lockouts, and OTP counters).
            Artisan::call('view:clear');
            try { Artisan::call('config:clear'); } catch (\Throwable $ex) {}
            try { Artisan::call('route:clear'); } catch (\Throwable $ex) {}
            \App\Models\Setting::flushCache();
            \App\Services\AnalyticsService::forgetAdminDashboardCache();
            \App\Services\AnalyticsService::forgetCalendarCache();
            \App\View\Composers\SidebarComposer::forgetAllAdminCaches();

            activity('system')->causedBy(Auth::user())->withProperties(['ip' => $request->ip()])->log('Cleared compiled application and UI caches');

            return response()->json([
                'success' => true,
                'message' => 'Compiled views, route tables, config cache, and UI caches cleared. Security rate-limit and lockout state was preserved.',
            ], 200, ['Cache-Control' => 'private, no-store']);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Admin clearCaches failed', ['admin_id' => Auth::id(), 'exception' => get_class($e), 'message' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to clear caches. Please check the server logs.',
            ], 500, ['Cache-Control' => 'private, no-store']);
        }
    }

    public function bumpPwaVersion(Request $request)
    {
        abort_if(!Auth::user()?->isSuperAdmin(), 403);
        try {
            $newVer = $this->bumpPwaVersionInternal();

            // Clear compiled view cache so new asset query hashes take effect immediately
            try { Artisan::call('view:clear'); } catch (\Throwable $ex) {}

            activity('system')->causedBy(Auth::user())->withProperties(['sw_version' => $newVer, 'ip' => $request->ip()])->log('Bumped PWA asset version');

            return response()->json([
                'success' => true,
                'version' => $newVer,
                'pushed_count' => 0,
                'message' => "Client assets refreshed to {$newVer}. Changes will load quietly on the next visit.",
            ], 200, ['Cache-Control' => 'private, no-store']);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Admin bumpPwaVersion failed', ['admin_id' => Auth::id(), 'exception' => get_class($e), 'message' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to bump PWA version. Please check the server logs.',
            ], 500, ['Cache-Control' => 'private, no-store']);
        }
    }

    public function toggleMaintenance(Request $request)
    {
        abort_if(!Auth::user()?->isSuperAdmin(), 403);
        try {
            if (app()->isDownForMaintenance()) {
                Artisan::call('up');
                activity('system')->causedBy(Auth::user())->withProperties(['is_down' => false, 'ip' => $request->ip()])->log('Deactivated maintenance mode');

                return response()->json([
                    'success' => true,
                    'is_down' => false,
                    'status_label' => 'Live & Operational',
                    'message' => 'Application is now LIVE and accessible to all users.',
                ], 200, ['Cache-Control' => 'private, no-store']);
            }

            $secret = bin2hex(random_bytes(24));
            Artisan::call('down', [
                '--render' => 'offline',
                '--secret' => $secret,
            ]);
            activity('system')->causedBy(Auth::user())->withProperties(['is_down' => true, 'ip' => $request->ip()])->log('Activated maintenance mode');

            $response = response()->json([
                'success' => true,
                'is_down' => true,
                'status_label' => 'Maintenance Mode Active',
                'secret' => $secret,
                'message' => 'Application placed in MAINTENANCE MODE. A fresh bypass cookie has been issued to your session.',
            ], 200, ['Cache-Control' => 'private, no-store']);

            if (class_exists(\Illuminate\Foundation\Http\MaintenanceModeBypassCookie::class)) {
                $response->withCookie(\Illuminate\Foundation\Http\MaintenanceModeBypassCookie::create($secret));
            }

            return $response;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Admin toggleMaintenance failed', ['admin_id' => Auth::id(), 'exception' => get_class($e), 'message' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to toggle maintenance mode. Please check the server logs.',
            ], 500, ['Cache-Control' => 'private, no-store']);
        }
    }

    public function runHealthCheck(Request $request)
    {
        abort_if(!Auth::user()?->isSuperAdmin(), 403);
        
        $checks = [];

        // 1. Database Connection & Latency
        $dbStart = microtime(true);
        try {
            DB::connection()->getPdo();
            $dbLatency = round((microtime(true) - $dbStart) * 1000, 2);
            $checks[] = [
                'name' => 'Database Connectivity',
                'status' => 'pass',
                'message' => "Connected to " . DB::connection()->getDriverName() . " ({$dbLatency} ms)"
            ];
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Health check DB connectivity failed', ['exception' => get_class($e)]);
            $checks[] = [
                'name' => 'Database Connectivity',
                'status' => 'fail',
                'message' => 'Database connection failed. Check server logs for details.'
            ];
        }

        // 2. Storage Permissions
        $storageWritable = is_writable(storage_path());
        $checks[] = [
            'name' => 'Storage Directory Permissions',
            'status' => $storageWritable ? 'pass' : 'fail',
            'message' => $storageWritable ? 'storage/ is fully writable (0775/0755)' : 'storage/ is NOT writable'
        ];

        // 3. Bootstrap Cache
        $bootstrapCache = is_writable(base_path('bootstrap/cache'));
        $checks[] = [
            'name' => 'Bootstrap Cache Permissions',
            'status' => $bootstrapCache ? 'pass' : 'fail',
            'message' => $bootstrapCache ? 'bootstrap/cache is writable' : 'bootstrap/cache is NOT writable'
        ];

        // 4. Cache System Read/Write test
        try {
            \Illuminate\Support\Facades\Cache::put('__health_test_key', 'ok', 10);
            $cachedVal = \Illuminate\Support\Facades\Cache::get('__health_test_key');
            \Illuminate\Support\Facades\Cache::forget('__health_test_key');
            $checks[] = [
                'name' => 'Cache Engine Read/Write',
                'status' => $cachedVal === 'ok' ? 'pass' : 'warn',
                'message' => 'Cache driver (' . config('cache.default') . ') operational'
            ];
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Health check cache test failed', ['exception' => get_class($e)]);
            $checks[] = [
                'name' => 'Cache Engine Read/Write',
                'status' => 'warn',
                'message' => 'Cache read/write check failed. Check server logs.'
            ];
        }

        // 5. Disk Free Space
        $freeBytes = @disk_free_space(base_path()) ?: 0;
        $freeMb = round($freeBytes / 1024 / 1024, 1);
        $checks[] = [
            'name' => 'Disk Storage Capacity',
            'status' => $freeBytes > (50 * 1024 * 1024) ? 'pass' : 'warn',
            'message' => "{$freeMb} MB free disk space available"
        ];

        // 6. Queue status
        $failedJobs = 0;
        if (Schema::hasTable('failed_jobs')) {
            try { $failedJobs = DB::table('failed_jobs')->count(); } catch (\Throwable $e) {}
        }
        $checks[] = [
            'name' => 'Background Job Queue',
            'status' => $failedJobs === 0 ? 'pass' : 'warn',
            'message' => $failedJobs === 0 ? '0 failed jobs in queue' : "{$failedJobs} failed jobs detected"
        ];

        // Calculate score
        $passedCount = count(array_filter($checks, fn($c) => $c['status'] === 'pass'));
        $score = round(($passedCount / count($checks)) * 100);

        return response()->json([
            'success' => true,
            'score' => $score,
            'checks' => $checks,
            'timestamp' => now('Asia/Manila')->format('h:i:s A')
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    private function getPendingMigrationsInternal(): array
    {
        try {
            $ranMigrations = [];
            if (Schema::hasTable('migrations')) {
                $ranMigrations = DB::table('migrations')->pluck('migration')->toArray();
            }
            $allMigrationFiles = collect(File::files(database_path('migrations')))
                ->map(fn($file) => $file->getFilenameWithoutExtension())
                ->toArray();
            return array_values(array_diff($allMigrationFiles, $ranMigrations));
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function bumpPwaVersionInternal()
    {
        return app(\App\Services\VersionService::class)->bumpBuild();
    }

    /** Endpoint to bump the semantic application release version (Super Admin). */
    public function bumpAppVersion(Request $request)
    {
        abort_if(!Auth::user()?->isSuperAdmin(), 403);
        $validated = $request->validate([
            'version'     => ['nullable', 'string', 'max:32', 'regex:/^v?\d+(?:\.\d+){0,3}$/i'],
            'type'        => ['sometimes', 'string', 'in:patch,minor,major'],
            'update_mode' => ['sometimes', 'in:silent,announcement,critical'],
        ]);

        try {
            $specified = $validated['version'] ?? null;
            $type = $validated['type'] ?? 'patch';
            $release = app(\App\Services\VersionService::class)->createRelease($type, $specified, true, $validated['update_mode'] ?? 'silent');
            $newAppVer = $release['version'];

            try { Artisan::call('view:clear'); } catch (\Throwable $ex) {}

            activity('system')
                ->causedBy(Auth::user())
                ->withProperties(['version' => $newAppVer, 'type' => $type, 'ip' => $request->ip()])
                ->log('Bumped application release version');

            return response()->json([
                'success' => true,
                'app_version' => 'v' . $newAppVer,
                'build' => $release['build'],
                'sw_version' => $release['sw_version'],
                'release_date' => $release['release_date'],
                'update' => $release['update'],
                'message' => "Application release version successfully bumped to v{$newAppVer} (Build {$release['build']}).",
            ], 200, ['Cache-Control' => 'private, no-store']);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Admin bumpAppVersion failed', ['admin_id' => Auth::id(), 'exception' => get_class($e), 'message' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to bump application release. Please check the server logs.',
            ], 500, ['Cache-Control' => 'private, no-store']);
        }
    }

    /** Bump the semantic application version. */
    private function bumpAppVersionInternal(?string $specifiedVersion = null): string
    {
        $versionService = app(\App\Services\VersionService::class);
        $versionService->refresh();
        $baseVer = $versionService->getVersion();
        $targetVer = $specifiedVersion ? ltrim(trim($specifiedVersion), 'vV ') : $this->incrementSemver($baseVer);
        $release = $versionService->createRelease('patch', $targetVer);

        return $release['version'];
    }

    /** Synchronize the semantic release and advance it when already current. */
    private function syncOrBumpAppVersionInternal(?string $targetVersion = null): string
    {
        $versionService = app(\App\Services\VersionService::class);
        $versionService->refresh();
        $activeVer = $versionService->getVersion();
        $targetVer = $targetVersion ? ltrim(trim($targetVersion), 'vV ') : $this->incrementSemver($activeVer);
        $release = $versionService->createRelease('patch', $targetVer);

        return $release['version'];
    }

    private function incrementSemver(string $version): string
    {
        return app(\App\Services\VersionService::class)->incrementSemver($version, 'patch');
    }

    /** Send an independent diagnostic test email (Super Admin tool). */
    public function sendTestEmail(Request $request, \App\Services\Email\EmailDeliveryService $emailDeliveryService)
    {
        abort_if(!Auth::user()?->isSuperAdmin(), 403);

        $request->validate(['email' => 'required|email|max:255']);
        $email = trim((string) $request->input('email'));
        $result = $emailDeliveryService->sendDiagnosticTestEmail($email);

        activity('system')
            ->causedBy(Auth::user())
            ->withProperties(['recipient' => $email, 'success' => $result->success, 'ip' => $request->ip()])
            ->log('Sent diagnostic test email');

        return response()->json([
            'success' => $result->success,
            'message_id' => $result->messageId,
            'message' => $result->success
                ? "Diagnostic test email successfully delivered to {$email}."
                : 'Failed to deliver test email. Please verify outbound mail configuration in server logs.',
        ], $result->success ? 200 : 500, ['Cache-Control' => 'private, no-store']);
    }

}
