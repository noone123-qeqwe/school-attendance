<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;

class PostgresBackupService
{
    public function dumpTo(string $filepath): void
    {
        $connection = $this->connectionDetails();

        $this->runProcess(new Process([
            'pg_dump',
            '--host', $connection['host'],
            '--port', $connection['port'],
            '--username', $connection['username'],
            '--dbname', $connection['database'],
            '--no-password',
            '--no-owner',
            '--no-privileges',
            '--clean',
            '--if-exists',
            '--format=plain',
            '--file', $filepath,
        ], null, $this->processEnvironment($connection), null, $this->timeout()));

        $this->normalizeDumpForServer($filepath);
    }

    public function restoreFrom(string $filepath): void
    {
        $this->assertSafeSqlFile($filepath);
        $connection = $this->connectionDetails();

        $this->runProcess(new Process([
            'psql',
            '--host', $connection['host'],
            '--port', $connection['port'],
            '--username', $connection['username'],
            '--dbname', $connection['database'],
            '--no-password',
            '--set=ON_ERROR_STOP=1',
            '--single-transaction',
            '--file', $filepath,
        ], null, $this->processEnvironment($connection), null, $this->timeout()));
    }

    /**
     * Strictly inspect plain-SQL PostgreSQL dumps before invoking psql so
     * interactive backslash meta-commands (\!, \i, \o, \copy) or COPY PROGRAM
     * payloads cannot achieve OS command execution on the application host.
     */
    public function assertSafeSqlFile(string $filepath): void
    {
        $handle = @fopen($filepath, 'rb');
        if ($handle === false) {
            throw new RuntimeException('PostgreSQL backup file could not be opened for validation.');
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

                // Outside COPY ... FROM stdin blocks, ANY backslash line is a psql meta-command
                if (str_starts_with($trimmed, '\\')) {
                    throw new RuntimeException('Backup file contains disallowed psql meta-commands.');
                }

                if (preg_match('/^\s*COPY\b.*\bFROM\s+stdin\s*;/i', $line)) {
                    $inCopyStdin = true;
                    continue;
                }

                if (preg_match('/\bCOPY\b.*\b(?:FROM|TO)\s+PROGRAM\b/i', $line)
                    || preg_match('/\bLANGUAGE\s+(?:c|internal|plpython\w*|plperl\w*|plsh)\b/i', $line)
                    || preg_match('/\b(?:pg_read_file|pg_read_binary_file|pg_ls_dir|lo_import|lo_export)\s*\(/i', $line)) {
                    throw new RuntimeException('Backup file contains disallowed PostgreSQL directives.');
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /** @return array{host: string, port: string, database: string, username: string, password: string, sslmode: string} */
    protected function connectionDetails(): array
    {
        $connection = config('database.connections.pgsql', []);
        $url = $connection['url'] ?? null;

        if (is_string($url) && $url !== '') {
            $parts = parse_url($url);
            if (!is_array($parts) || empty($parts['host']) || empty($parts['path'])) {
                throw new RuntimeException('PostgreSQL backup connection URL is invalid.');
            }

            parse_str($parts['query'] ?? '', $query);
            $connection = array_merge($connection, [
                'host' => $parts['host'],
                'port' => $parts['port'] ?? 5432,
                'database' => ltrim(rawurldecode($parts['path']), '/'),
                'username' => rawurldecode($parts['user'] ?? ''),
                'password' => rawurldecode($parts['pass'] ?? ''),
                'sslmode' => $query['sslmode'] ?? ($connection['sslmode'] ?? 'prefer'),
            ]);
        }

        $details = [
            'host' => (string) ($connection['host'] ?? 'localhost'),
            'port' => (string) ($connection['port'] ?? 5432),
            'database' => (string) ($connection['database'] ?? ''),
            'username' => (string) ($connection['username'] ?? ''),
            'password' => (string) ($connection['password'] ?? ''),
            'sslmode' => (string) ($connection['sslmode'] ?? ''),
        ];

        if ($details['database'] === '' || $details['username'] === '') {
            throw new RuntimeException('PostgreSQL backup connection is incomplete.');
        }

        if (!ctype_digit($details['port']) || (int) $details['port'] < 1 || (int) $details['port'] > 65535) {
            throw new RuntimeException('PostgreSQL backup connection port is invalid.');
        }

        return $details;
    }

    /** @param array{password: string, sslmode: string} $connection */
    protected function processEnvironment(array $connection): array
    {
        $environment = [];

        if ($connection['password'] !== '') {
            $environment['PGPASSWORD'] = $connection['password'];
        }

        if ($connection['sslmode'] !== '') {
            $environment['PGSSLMODE'] = $connection['sslmode'];
        }

        return $environment;
    }

    protected function runProcess(Process $process): void
    {
        try {
            $process->mustRun();
        } catch (\Throwable $exception) {
            // Do not surface process output: it can contain database names or SQL details.
            throw new RuntimeException('PostgreSQL backup process failed.', 0, $exception);
        }
    }

    protected function timeout(): int
    {
        return max(30, (int) config('services.backup.process_timeout', 300));
    }

    /** Remove session settings emitted by newer pg_dump clients that an older target server cannot parse. */
    protected function normalizeDumpForServer(string $filepath): void
    {
        if (!is_file($filepath) || $this->serverMajorVersion() >= 18) {
            return;
        }

        $readHandle = @fopen($filepath, 'rb');
        if ($readHandle === false) {
            throw new RuntimeException('PostgreSQL backup file could not be read after creation.');
        }

        $tmpPath = $filepath . '.norm.' . bin2hex(random_bytes(6));
        $writeHandle = @fopen($tmpPath, 'wb');
        if ($writeHandle === false) {
            fclose($readHandle);
            throw new RuntimeException('PostgreSQL backup file could not be normalized.');
        }

        $changed = false;
        try {
            while (($line = fgets($readHandle)) !== false) {
                if (rtrim($line, "\r\n") === 'SET transaction_timeout = 0;') {
                    $changed = true;
                    continue;
                }
                if (fwrite($writeHandle, $line) === false) {
                    throw new RuntimeException('PostgreSQL backup file could not be normalized.');
                }
            }
        } catch (\Throwable $e) {
            fclose($readHandle);
            fclose($writeHandle);
            @unlink($tmpPath);
            throw $e;
        }

        fclose($readHandle);
        fclose($writeHandle);

        if ($changed) {
            @chmod($tmpPath, 0600);
            if (!@rename($tmpPath, $filepath)) {
                @unlink($tmpPath);
                throw new RuntimeException('PostgreSQL backup file could not be normalized.');
            }
        } else {
            @unlink($tmpPath);
        }
    }

    protected function serverMajorVersion(): int
    {
        $row = DB::connection('pgsql')->selectOne('SHOW server_version_num');
        $versionNumber = (int) ($row->server_version_num ?? 0);

        if ($versionNumber < 10000) {
            throw new RuntimeException('PostgreSQL server version could not be determined.');
        }

        return intdiv($versionNumber, 10000);
    }
}
