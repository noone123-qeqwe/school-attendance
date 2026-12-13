<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class DatabaseBackupService
{
    public const ENVELOPE_MAGIC = "OCBK1\n";
    private const CIPHER = 'aes-256-gcm';
    private const CHUNK_BYTES = 65536;
    private const IV_BYTES = 12;
    private const TAG_BYTES = 16;

    /**
     * Create a consistent database snapshot, validate its SQL, encrypt it with
     * streaming AES-256-GCM (OCBK1 envelope) when enabled, and persist with 0600 perms.
     *
     * @return array{filename: string, path: string, filepath: string, size: int, checksum: string, encrypted: bool}
     */
    public function createBackup(string $prefix = 'backup', bool $verify = false, bool $replicate = true): array
    {
        $cleanPrefix = trim($prefix);
        if ($cleanPrefix === '' || !preg_match('/\A[a-zA-Z0-9_]+\z/', $cleanPrefix)) {
            throw new \InvalidArgumentException('Backup filename prefix is invalid.');
        }

        $driver = DB::connection()->getDriverName();
        if (!in_array($driver, ['pgsql', 'mysql', 'mariadb', 'sqlite'], true)) {
            throw new RuntimeException('Database backups are not supported for this driver.');
        }

        $encrypt = (bool) config('services.backup.encrypt', true);
        $backupDir = $this->ensureBackupDirectory();
        $baseName = $cleanPrefix . '_' . date('Y_m_d_His') . '_' . bin2hex(random_bytes(8));
        $finalFilename = $baseName . ($encrypt ? '.sql.enc' : '.sql');
        $finalPath = $backupDir . DIRECTORY_SEPARATOR . $finalFilename;
        $stagingPlainPath = $backupDir . DIRECTORY_SEPARATOR . '.tmp_' . bin2hex(random_bytes(12)) . '.sql';

        try {
            $this->dumpPlaintextSqlTo($stagingPlainPath, $driver);

            if (!is_file($stagingPlainPath) || filesize($stagingPlainPath) === 0) {
                throw new RuntimeException('Generated database backup file is empty.');
            }

            if ($verify) {
                $this->assertSafeSqlFile($stagingPlainPath, $driver);
            }

            if ($encrypt) {
                $this->encryptFile($stagingPlainPath, $finalPath);
                @unlink($stagingPlainPath);
            } else {
                @chmod($stagingPlainPath, 0600);
                if (!@rename($stagingPlainPath, $finalPath)) {
                    throw new RuntimeException('Failed to finalize database backup file.');
                }
                @chmod($finalPath, 0600);
            }

            $size = @filesize($finalPath);
            if ($size === false || $size <= 0) {
                throw new RuntimeException('Final database backup file is empty.');
            }

            $checksum = @hash_file('sha256', $finalPath);
            if (!is_string($checksum) || $checksum === '') {
                throw new RuntimeException('Unable to compute SHA-256 integrity checksum for backup.');
            }

            $relativePath = 'backups/' . $finalFilename;
            if ($replicate) {
                $this->persistToRemoteDisk($finalPath, $relativePath);
            }

            return [
                'filename'  => $finalFilename,
                'path'      => $relativePath,
                'filepath'  => $finalPath,
                'size'      => $size,
                'checksum'  => $checksum,
                'encrypted' => $encrypt,
            ];
        } catch (\Throwable $e) {
            if (is_file($stagingPlainPath)) {
                @unlink($stagingPlainPath);
            }
            if (is_file($finalPath)) {
                @unlink($finalPath);
            }
            throw $e;
        }
    }

    /**
     * Dump plaintext SQL into a newly created 0600 file using a consistent snapshot.
     */
    public function dumpPlaintextSqlTo(string $filepath, ?string $driver = null): void
    {
        $driver ??= DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            $this->touchPrivateFile($filepath);
            app(PostgresBackupService::class)->dumpTo($filepath);
            @chmod($filepath, 0600);
            return;
        }

        $handle = $this->openPrivateWriteHandle($filepath);
        $inTransaction = false;

        try {
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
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
                        $values = array_map(static fn ($v) => is_null($v) ? 'NULL' : $pdo->quote((string) $v), array_values($rowArr));
                        fwrite($handle, "INSERT INTO `{$escapedTable}` (" . implode(', ', $keys) . ') VALUES (' . implode(', ', $values) . ");\n");
                    }
                    if ($hasRows) {
                        fwrite($handle, "\n");
                    }
                }
                // Preserve standalone SQLite indexes and UNIQUE constraints (stored as type='index' in sqlite_master)
                $indexes = DB::select("SELECT sql FROM sqlite_master WHERE type = 'index' AND tbl_name NOT LIKE 'sqlite_%' AND sql IS NOT NULL ORDER BY tbl_name, name");
                if (!empty($indexes)) {
                    fwrite($handle, "-- Standalone indexes and unique constraints\n\n");
                    foreach ($indexes as $index) {
                        $indexSql = trim((string) $index->sql);
                        if ($indexSql !== '') {
                            fwrite($handle, "{$indexSql};\n");
                        }
                    }
                    fwrite($handle, "\n");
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
                        $values = array_map(static fn ($v) => is_null($v) ? 'NULL' : $pdo->quote((string) $v), array_values($rowArr));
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
        } catch (\Throwable $e) {
            if ($inTransaction && DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            throw $e;
        } finally {
            fclose($handle);
            @chmod($filepath, 0600);
        }
    }

    /**
     * Check whether a backup file is wrapped in the OCBK1 authenticated encryption envelope.
     */
    public function isEncryptedFile(string $filepath): bool
    {
        $handle = @fopen($filepath, 'rb');
        if ($handle === false) {
            return false;
        }
        try {
            $header = fread($handle, strlen(self::ENVELOPE_MAGIC));
            return $header === self::ENVELOPE_MAGIC;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Encrypt a plaintext SQL dump using streaming AES-256-GCM chunks with
     * chunk-index & finality AAD to prevent tampering, reordering, or truncation.
     */
    public function encryptFile(string $plainPath, string $encryptedPath): void
    {
        $key = $this->resolveEncryptionKey();
        $in = @fopen($plainPath, 'rb');
        if ($in === false) {
            throw new RuntimeException('Unable to open staging backup for encryption.');
        }

        $tmpEncrypted = $encryptedPath . '.enc.tmp.' . bin2hex(random_bytes(8));
        $out = $this->openPrivateWriteHandle($tmpEncrypted);

        try {
            $fileSalt = random_bytes(16);
            $chunkKey = hash_hkdf('sha256', $key, 32, 'ocbk1-chunk-key', $fileSalt);

            if (fwrite($out, self::ENVELOPE_MAGIC . $fileSalt) === false) {
                throw new RuntimeException('Failed to write encrypted backup header.');
            }

            $chunkIndex = 0;
            $nextChunk = fread($in, self::CHUNK_BYTES);
            if ($nextChunk === false) {
                throw new RuntimeException('Failed reading backup stream.');
            }

            while ($nextChunk !== '') {
                $current = $nextChunk;
                $nextChunk = fread($in, self::CHUNK_BYTES);
                if ($nextChunk === false) {
                    throw new RuntimeException('Failed reading backup stream.');
                }

                $isFinal = ($nextChunk === '');
                $iv = random_bytes(self::IV_BYTES);
                $aad = 'OCBK1:' . pack('N', $chunkIndex) . ':' . ($isFinal ? 'FINAL' : 'CONT');
                $tag = '';

                $ciphertext = openssl_encrypt($current, self::CIPHER, $chunkKey, OPENSSL_RAW_DATA, $iv, $tag, $aad, self::TAG_BYTES);
                if ($ciphertext === false || strlen($tag) !== self::TAG_BYTES) {
                    throw new RuntimeException('Backup chunk encryption failed.');
                }

                $frameHeader = pack('NC', strlen($ciphertext), $isFinal ? 1 : 0);
                if (fwrite($out, $frameHeader . $iv . $tag . $ciphertext) === false) {
                    throw new RuntimeException('Failed writing encrypted backup chunk.');
                }
                $chunkIndex++;
            }

            if ($chunkIndex === 0) {
                throw new RuntimeException('Cannot encrypt an empty backup file.');
            }
        } catch (\Throwable $e) {
            fclose($in);
            fclose($out);
            @unlink($tmpEncrypted);
            throw $e;
        }

        fclose($in);
        fclose($out);
        @chmod($tmpEncrypted, 0600);

        if (!@rename($tmpEncrypted, $encryptedPath)) {
            @unlink($tmpEncrypted);
            throw new RuntimeException('Failed to move encrypted backup into place.');
        }
        @chmod($encryptedPath, 0600);
    }

    /**
     * Verify AEAD authenticity and decrypt an OCBK1 backup into a 0600 temp file.
     * Caller MUST delete the returned file in a finally block.
     */
    public function decryptToTempFile(string $encryptedPath): string
    {
        $key = $this->resolveEncryptionKey();
        $in = @fopen($encryptedPath, 'rb');
        if ($in === false) {
            throw new RuntimeException('Encrypted backup file could not be opened.');
        }

        $backupDir = $this->ensureBackupDirectory();
        $tmpPlain = $backupDir . DIRECTORY_SEPARATOR . '.dec_' . bin2hex(random_bytes(12)) . '.sql';
        $out = $this->openPrivateWriteHandle($tmpPlain);

        try {
            $magic = fread($in, strlen(self::ENVELOPE_MAGIC));
            if ($magic !== self::ENVELOPE_MAGIC) {
                throw new RuntimeException('Backup file header is invalid.');
            }

            $fileSalt = fread($in, 16);
            if (!is_string($fileSalt) || strlen($fileSalt) !== 16) {
                throw new RuntimeException('Encrypted backup salt is truncated.');
            }

            $chunkKey = hash_hkdf('sha256', $key, 32, 'ocbk1-chunk-key', $fileSalt);
            $chunkIndex = 0;
            $sawFinal = false;

            while (!feof($in)) {
                $frameHeader = fread($in, 5);
                if ($frameHeader === '' || $frameHeader === false) {
                    break;
                }
                if (strlen($frameHeader) !== 5) {
                    throw new RuntimeException('Backup integrity check failed: truncated frame header.');
                }

                $meta = unpack('Nlen/Cfinal', $frameHeader);
                $cipherLen = (int) ($meta['len'] ?? 0);
                $isFinal = ((int) ($meta['final'] ?? 0)) === 1;

                if ($cipherLen <= 0 || $cipherLen > self::CHUNK_BYTES * 2) {
                    throw new RuntimeException('Backup integrity check failed: invalid chunk length.');
                }
                if ($sawFinal) {
                    throw new RuntimeException('Backup integrity check failed: trailing data after final chunk.');
                }

                $iv = $this->readExact($in, self::IV_BYTES);
                $tag = $this->readExact($in, self::TAG_BYTES);
                $ciphertext = $this->readExact($in, $cipherLen);
                if ($iv === null || $tag === null || $ciphertext === null) {
                    throw new RuntimeException('Backup integrity check failed: truncated chunk payload.');
                }

                $aad = 'OCBK1:' . pack('N', $chunkIndex) . ':' . ($isFinal ? 'FINAL' : 'CONT');
                $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $chunkKey, OPENSSL_RAW_DATA, $iv, $tag, $aad);
                if ($plaintext === false) {
                    throw new RuntimeException('Backup integrity check failed: ciphertext authentication invalid.');
                }

                if (fwrite($out, $plaintext) === false) {
                    throw new RuntimeException('Failed writing decrypted backup stream.');
                }

                $chunkIndex++;
                if ($isFinal) {
                    $sawFinal = true;
                }
            }

            if (!$sawFinal || $chunkIndex === 0) {
                throw new RuntimeException('Backup integrity check failed: missing final authenticated chunk.');
            }
        } catch (\Throwable $e) {
            fclose($in);
            fclose($out);
            @unlink($tmpPlain);
            throw $e;
        }

        fclose($in);
        fclose($out);
        @chmod($tmpPlain, 0600);

        return $tmpPlain;
    }

    /**
     * Quote-, dollar-quote-, and comment-aware SQL safety scanner.
     * Prevents:
     *  - Multi-line split directives (e.g. INTO\nOUTFILE, ATTACH\nDATABASE, COPY ... FROM\nPROGRAM)
     *  - Block-comment-wrapped "COPY ... FROM stdin;" state poisoning
     *  - MySQL conditional comments hiding dangerous directives (/*!50000 INTO OUTFILE ... *\/)
     *  - Bare psql backslash meta-commands anywhere outside quoted literals/comments/COPY-stdin
     *  - Persistence/privilege-escalation statements (CREATE TRIGGER/FUNCTION/EVENT, GRANT/ALTER ROLE)
     */
    public function assertSafeSqlFile(string $filepath, ?string $driver = null): void
    {
        $handle = @fopen($filepath, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Backup file could not be opened for validation.');
        }

        $isMysql = in_array($driver, ['mysql', 'mariadb'], true);
        $isPgsql = ($driver === 'pgsql' || $driver === null);
        $allowMysqlConditional = $isMysql || $driver === null;
        $allowNestedBlockComments = $isPgsql;
        $allowBacktick = in_array($driver, ['mysql', 'mariadb', 'sqlite'], true);
        $isSqlite = ($driver === 'sqlite' || $driver === null);

        $inSingleQuote = false;
        $singleQuoteEscapeAllowed = false;
        $lastTokenWasPgEscapeString = false;
        $newlineSinceLastPgEscapeString = false;
        $inPgIdentifier = false;
        $inDoubleQuote = false;
        $doubleQuoteEscapeAllowed = false;
        $inBacktick = false;
        $inBracketIdent = false;
        $inLineComment = false;
        $blockCommentDepth = 0;
        $inMysqlConditionalComment = false;
        $expectStatementSemicolon = false;
        $escapeNext = false;
        $expectCopyNewline = false;
        $inCopyStdin = false;
        $copyLineBuffer = '';
        $atLineStart = true;
        $statement = '';
        $rawPrefix = '';
        $rawPrefixTruncated = false;
        $pending = '';

        try {
            while (true) {
                $chunk = fread($handle, self::CHUNK_BYTES);
                $eof = ($chunk === false || $chunk === '');
                $data = $pending . ($eof ? '' : $chunk);
                $pending = '';
                $len = strlen($data);

                if ($len === 0 && $eof) {
                    break;
                }

                // Keep a 128-byte lookahead tail unless at EOF so multi-char tokens (/*!, /*M!, --, \restrict <key>) never split across chunks.
                $limit = $eof ? $len : max(0, $len - 128);

                for ($i = 0; $i < $limit; $i++) {
                    $ch = $data[$i];
                    $next = ($i + 1 < $len) ? $data[$i + 1] : '';
                    $next2 = ($i + 2 < $len) ? $data[$i + 2] : '';

                    if ($ch === "\0") {
                        throw new RuntimeException('Backup file contains disallowed binary NUL bytes.');
                    }

                    if ($expectCopyNewline) {
                        if ($ch === "\n") {
                            $expectCopyNewline = false;
                            $inCopyStdin = true;
                            $copyLineBuffer = '';
                            $atLineStart = true;
                            continue;
                        }
                        if ($ch === ' ' || $ch === "\t" || $ch === "\r") {
                            continue;
                        }
                        throw new RuntimeException('Backup file contains disallowed trailing content after COPY ... FROM stdin;.');
                    }

                    if ($inCopyStdin) {
                        if ($ch === "\n") {
                            if (rtrim($copyLineBuffer, "\r") === '\.') {
                                $inCopyStdin = false;
                            }
                            $copyLineBuffer = '';
                            $atLineStart = true;
                        } else {
                            if (strlen($copyLineBuffer) < 16) {
                                $copyLineBuffer .= $ch;
                            }
                            $atLineStart = false;
                        }
                        continue;
                    }

                    if ($expectStatementSemicolon) {
                        if ($ch === ';') {
                            $expectStatementSemicolon = false;
                            $this->inspectNormalizedStatement($statement, $driver, $rawPrefix, $rawPrefixTruncated);
                            $statement = '';
                            $rawPrefix = '';
                            $rawPrefixTruncated = false;
                            $inPgIdentifier = false;
                            $atLineStart = false;
                            continue;
                        }
                        if ($ch === ' ' || $ch === "\t" || $ch === "\r" || $ch === "\n") {
                            if ($ch === "\n") {
                                $atLineStart = true;
                            }
                            continue;
                        }
                        throw new RuntimeException('Backup file contains disallowed trailing SQL after conditional comment.');
                    }

                    if ($inLineComment) {
                        if ($ch === "\n" || ($isPgsql && $ch === "\r")) {
                            $inLineComment = false;
                            if ($ch === "\n") {
                                $atLineStart = true;
                            }
                            if ($lastTokenWasPgEscapeString) {
                                $newlineSinceLastPgEscapeString = true;
                            }
                            $statement .= ' ';
                            if ($rawPrefix !== '' && strlen($rawPrefix) < 256) {
                                $rawPrefix .= ' ';
                            }
                        }
                        continue;
                    }

                    if ($blockCommentDepth > 0) {
                        if ($ch === "\n") {
                            $atLineStart = true;
                        } elseif ($allowNestedBlockComments && $ch === '/' && $next === '*') {
                            $blockCommentDepth++;
                            $i++;
                        } elseif ($ch === '*' && $next === '/') {
                            $blockCommentDepth--;
                            if ($blockCommentDepth === 0) {
                                $statement .= ' ';
                                if ($rawPrefix !== '' && strlen($rawPrefix) < 256) {
                                    $rawPrefix .= ' ';
                                }
                            }
                            $i++;
                        }
                        continue;
                    }

                    if ($inSingleQuote) {
                        if ($inMysqlConditionalComment && $ch === '*' && $next === '/') {
                            throw new RuntimeException('Backup file contains disallowed comment terminator inside quoted conditional SQL block.');
                        }
                        if ($ch === "\n") {
                            $atLineStart = true;
                        } else {
                            $atLineStart = false;
                        }
                        if (strlen($rawPrefix) < 256) {
                            $rawPrefix .= $ch;
                        } else {
                            $rawPrefixTruncated = true;
                        }
                        if ($escapeNext) {
                            $escapeNext = false;
                        } elseif ($ch === '\\' && $singleQuoteEscapeAllowed) {
                            $escapeNext = true;
                        } elseif ($ch === "'") {
                            if ($next === "'") {
                                if (strlen($rawPrefix) < 256) {
                                    $rawPrefix .= $next;
                                } else {
                                    $rawPrefixTruncated = true;
                                }
                                $i++;
                            } else {
                                $inSingleQuote = false;
                                if ($isPgsql && $singleQuoteEscapeAllowed) {
                                    $lastTokenWasPgEscapeString = true;
                                    $newlineSinceLastPgEscapeString = false;
                                }
                                $singleQuoteEscapeAllowed = false;
                            }
                        }
                        continue;
                    }

                    if ($inDoubleQuote) {
                        if ($inMysqlConditionalComment && $ch === '*' && $next === '/') {
                            throw new RuntimeException('Backup file contains disallowed comment terminator inside quoted conditional SQL block.');
                        }
                        $atLineStart = ($ch === "\n");
                        if ($escapeNext) {
                            $escapeNext = false;
                            $statement .= '_';
                        } elseif ($ch === '\\' && $doubleQuoteEscapeAllowed) {
                            $escapeNext = true;
                        } elseif ($ch === '"') {
                            if ($next === '"') {
                                $i++;
                            } else {
                                $inDoubleQuote = false;
                                $doubleQuoteEscapeAllowed = false;
                                $statement .= ' ';
                            }
                        } else {
                            // Preserve identifier characters so quoted dangerous functions ("pg_read_file", "load_extension") cannot bypass inspection
                            $statement .= (ctype_alnum($ch) || $ch === '_') ? $ch : '_';
                        }
                        continue;
                    }

                    if ($inBacktick) {
                        if ($inMysqlConditionalComment && $ch === '*' && $next === '/') {
                            throw new RuntimeException('Backup file contains disallowed comment terminator inside quoted conditional SQL block.');
                        }
                        $atLineStart = ($ch === "\n");
                        if ($ch === '`') {
                            if ($next === '`') {
                                $i++;
                            } else {
                                $inBacktick = false;
                                $statement .= ' ';
                            }
                        } else {
                            $statement .= (ctype_alnum($ch) || $ch === '_') ? $ch : '_';
                        }
                        continue;
                    }

                    if ($inBracketIdent) {
                        if ($inMysqlConditionalComment && $ch === '*' && $next === '/') {
                            throw new RuntimeException('Backup file contains disallowed comment terminator inside quoted conditional SQL block.');
                        }
                        $atLineStart = ($ch === "\n");
                        if ($ch === ']') {
                            $inBracketIdent = false;
                            $statement .= ' ';
                        } else {
                            $statement .= (ctype_alnum($ch) || $ch === '_') ? $ch : '_';
                        }
                        continue;
                    }

                    // Outside strings and comments: close MySQL/MariaDB conditional comment cleanly
                    if ($inMysqlConditionalComment && $ch === '*' && $next === '/') {
                        $inMysqlConditionalComment = false;
                        $expectStatementSemicolon = true;
                        $statement .= ' ';
                        if ($rawPrefix !== '' && strlen($rawPrefix) < 256) {
                            $rawPrefix .= ' ';
                        }
                        $inPgIdentifier = false;
                        $atLineStart = false;
                        $i++;
                        continue;
                    }

                    // Skip leading UTF-8 BOM outside strings/comments so it cannot defeat anchored statement checks
                    if ($ch === "\xEF" && $next === "\xBB" && $next2 === "\xBF") {
                        $inPgIdentifier = false;
                        $i += 2;
                        continue;
                    }

                    // Allow modern mariadb-dump line-1 sandbox directive (CVE-2024-21096) strictly as an exact standalone literal at statement start
                    if ($allowMysqlConditional && trim($statement) === '' && $ch === '/' && $next === '*' && ($next2 === '!' || $next2 === 'M')) {
                        $slice = substr($data, $i, 42);
                        if (str_starts_with($slice, '/*!999999\\- enable the sandbox mode */')) {
                            $i += strlen('/*!999999\\- enable the sandbox mode */') - 1;
                            $statement .= ' ';
                            $inPgIdentifier = false;
                            $atLineStart = false;
                            continue;
                        }
                        if (str_starts_with($slice, '/*M!999999\\- enable the sandbox mode */')) {
                            $i += strlen('/*M!999999\\- enable the sandbox mode */') - 1;
                            $statement .= ' ';
                            $inPgIdentifier = false;
                            $atLineStart = false;
                            continue;
                        }
                    }

                    // Line comments: "--" (MySQL/MariaDB require following whitespace/control/DEL/EOF) or "#" (MySQL/MariaDB only)
                    $isDashComment = ($ch === '-' && $next === '-') && (!$isMysql || $next2 === '' || ord($next2) <= 0x20 || ord($next2) === 0x7F);
                    if ($isDashComment || ($isMysql && $ch === '#')) {
                        if ($inMysqlConditionalComment) {
                            throw new RuntimeException('Backup file contains disallowed line comment inside conditional SQL block.');
                        }
                        $inLineComment = true;
                        $inPgIdentifier = false;
                        $atLineStart = false;
                        if ($ch === '-') {
                            $i++;
                        }
                        continue;
                    }

                    // Block comments: "/* ... */", unwrapping whole-statement MySQL/MariaDB conditional "/*!NNNNN ... */" & "/*M!NNNNN ... */"
                    if ($ch === '/' && $next === '*') {
                        if ($inMysqlConditionalComment) {
                            throw new RuntimeException('Backup file contains disallowed nested comment inside conditional SQL block.');
                        }
                        $next3 = ($i + 3 < $len) ? $data[$i + 3] : '';
                        if ($allowMysqlConditional && ($next2 === '!' || ($next2 === 'M' && $next3 === '!'))) {
                            if (trim($statement) !== '') {
                                throw new RuntimeException('Backup file contains disallowed mid-statement conditional SQL comment.');
                            }
                            $inMysqlConditionalComment = true;
                            $i += ($next2 === 'M') ? 3 : 2;
                            // Skip optional version prefix digits after "/*!" or "/*M!"
                            while ($i + 1 < $len && ctype_digit($data[$i + 1])) {
                                $i++;
                            }
                            $statement .= ' ';
                            if ($rawPrefix !== '' && strlen($rawPrefix) < 256) {
                                $rawPrefix .= ' ';
                            }
                        } else {
                            // In PostgreSQL, /* ... */ terminates E'...' quotecontinue (unlike -- comments)
                            $lastTokenWasPgEscapeString = false;
                            $newlineSinceLastPgEscapeString = false;
                            $blockCommentDepth = 1;
                            $i++;
                        }
                        $inPgIdentifier = false;
                        $atLineStart = false;
                        continue;
                    }

                    // Any bare backslash outside quotes/comments/COPY-stdin is a psql meta-command.
                    // Allow ONLY modern pg_dump (PG 13.22+/17.6+/18+) standalone \restrict / \unrestrict <alnum-key> lines.
                    if ($ch === '\\') {
                        if ($isPgsql && $atLineStart && trim($statement) === '') {
                            $rest = substr($data, $i, 128);
                            if (preg_match('/\A\\\\(?:restrict|unrestrict)\s+[A-Za-z0-9]{1,96}\r?(?:\n|\z)/', $rest, $m)) {
                                $matchedLen = strlen($m[0]);
                                $endsLine = str_ends_with($m[0], "\n") || ($eof && ($i + $matchedLen === $len));
                                if ($endsLine) {
                                    $i += $matchedLen - 1;
                                    $inPgIdentifier = false;
                                    $atLineStart = str_ends_with($m[0], "\n");
                                    continue;
                                }
                            }
                        }
                        throw new RuntimeException('Backup file contains disallowed shell/meta commands.');
                    }

                    // Track whitespace/newlines for PostgreSQL E'...' multi-line quotecontinue parity and line-start detection
                    if ($ch === ' ' || $ch === "\t" || $ch === "\r" || $ch === "\n" || $ch === "\f" || $ch === "\v") {
                        $inPgIdentifier = false;
                        if ($ch === "\n" || $ch === "\r") {
                            if ($ch === "\n") {
                                $atLineStart = true;
                            }
                            if ($lastTokenWasPgEscapeString) {
                                $newlineSinceLastPgEscapeString = true;
                            }
                        }
                        $statement .= $ch;
                        if (strlen($rawPrefix) < 256) {
                            $rawPrefix .= $ch;
                        } else {
                            $rawPrefixTruncated = true;
                        }
                        continue;
                    }

                    // PostgreSQL escape string literal E'...' / e'...' (only when NOT continuing an identifier, matching psqlscan.l)
                    if ($isPgsql && !$inPgIdentifier && ($ch === 'E' || $ch === 'e') && $next === "'") {
                        $inSingleQuote = true;
                        $singleQuoteEscapeAllowed = true;
                        $lastTokenWasPgEscapeString = false;
                        $newlineSinceLastPgEscapeString = false;
                        $inPgIdentifier = false;
                        $atLineStart = false;
                        $statement .= " '' ";
                        $i++;
                        continue;
                    }

                    // Reject PostgreSQL Unicode-escaped identifiers/strings (U&"..." / U&'...') so escape sequences
                    // like U&"\0073et_config" or U&"\0070g_read_file" cannot bypass identifier/function inspection.
                    if ($isPgsql && !$inPgIdentifier && ($ch === 'U' || $ch === 'u') && $next === '&' && ($next2 === '"' || $next2 === "'")) {
                        throw new RuntimeException('Backup file contains disallowed Unicode-escaped SQL literals or identifiers.');
                    }

                    // Single-quoted literal -> replace contents with placeholder ''
                    if ($ch === "'") {
                        $inSingleQuote = true;
                        $singleQuoteEscapeAllowed = $isMysql || ($isPgsql && $lastTokenWasPgEscapeString && $newlineSinceLastPgEscapeString);
                        $lastTokenWasPgEscapeString = false;
                        $newlineSinceLastPgEscapeString = false;
                        $inPgIdentifier = false;
                        $atLineStart = false;
                        $statement .= " '' ";
                        if (strlen($rawPrefix) < 256) {
                            $rawPrefix .= "'";
                        } else {
                            $rawPrefixTruncated = true;
                        }
                        continue;
                    }

                    $lastTokenWasPgEscapeString = false;
                    $newlineSinceLastPgEscapeString = false;
                    $atLineStart = false;

                    // Double-quoted identifier (or MySQL double-quoted string when ANSI_QUOTES is off)
                    if ($ch === '"') {
                        $inDoubleQuote = true;
                        $doubleQuoteEscapeAllowed = $isMysql;
                        $inPgIdentifier = false;
                        $statement .= ' ';
                        continue;
                    }

                    // Backtick-quoted identifier (MySQL/MariaDB/SQLite ONLY — PostgreSQL treats ` as an operator)
                    if ($allowBacktick && $ch === '`') {
                        $inBacktick = true;
                        $inPgIdentifier = false;
                        $statement .= ' ';
                        continue;
                    }

                    // SQLite bracket-quoted identifier [...]
                    if ($isSqlite && $ch === '[') {
                        $inBracketIdent = true;
                        $inPgIdentifier = false;
                        $statement .= ' ';
                        continue;
                    }

                    // Reject PostgreSQL dollar-quoted tags ($tag$ / $$) including arbitrary-length or UTF-8 tags
                    // so lexer desync cannot hide psql meta-commands (\!) or procedural blocks (DO $$).
                    if ($isPgsql && $ch === '$' && $next !== '' && ($next === '$' || ctype_alpha($next) || $next === '_' || ord($next) >= 0x80)) {
                        throw new RuntimeException('Backup file contains disallowed dollar-quoted SQL blocks.');
                    }

                    if ($ch === ';') {
                        $normalized = $this->inspectNormalizedStatement($statement, $driver, $rawPrefix, $rawPrefixTruncated);
                        $statement = '';
                        $rawPrefix = '';
                        $rawPrefixTruncated = false;
                        $inPgIdentifier = false;
                        if ($normalized !== '' && preg_match('/\ACOPY\b.+\bFROM\s+stdin\z/i', $normalized)) {
                            if ($driver !== null && $driver !== 'pgsql') {
                                throw new RuntimeException('Backup file contains PostgreSQL COPY stdin blocks incompatible with this engine.');
                            }
                            $expectCopyNewline = true;
                            $copyLineBuffer = '';
                        }
                        continue;
                    }

                    // Maintain exact PostgreSQL identifier-token state (ident_start=[A-Za-z_\x80-\xFF], ident_cont=ident_start|[0-9$])
                    if ($inPgIdentifier) {
                        $inPgIdentifier = ctype_alnum($ch) || $ch === '_' || $ch === '$' || ord($ch) >= 0x80;
                    } else {
                        $inPgIdentifier = ctype_alpha($ch) || $ch === '_' || ord($ch) >= 0x80;
                    }

                    $statement .= $ch;
                    if (strlen($rawPrefix) < 256) {
                        $rawPrefix .= $ch;
                    } else {
                        $rawPrefixTruncated = true;
                    }
                }

                if ($i < $len) {
                    $pending = substr($data, $i);
                }

                if ($eof) {
                    break;
                }
            }

            if ($inCopyStdin && rtrim($copyLineBuffer, "\r") === '\.') {
                $inCopyStdin = false;
            }

            if ($inSingleQuote || $inDoubleQuote || $inBacktick || $inBracketIdent || $blockCommentDepth > 0 || $inMysqlConditionalComment || $expectCopyNewline || $inCopyStdin) {
                throw new RuntimeException('Backup SQL contains an unterminated literal, comment, or COPY block.');
            }

            $this->inspectNormalizedStatement($statement, $driver, $rawPrefix, $rawPrefixTruncated);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Validate a single comment-stripped, quote-masked SQL statement.
     */
    private function inspectNormalizedStatement(string $rawStatement, ?string $driver, string $rawPrefix = '', bool $rawPrefixTruncated = false): string
    {
        $cleanStatement = str_replace("\xEF\xBB\xBF", '', $rawStatement);
        $normalized = trim((string) preg_replace('/\s+/', ' ', $cleanStatement));
        if ($normalized === '') {
            return '';
        }

        $normalizedRaw = trim((string) preg_replace('/\s+/', ' ', str_replace("\xEF\xBB\xBF", '', $rawPrefix)));

        // Strict PRAGMA allowlist: only PRAGMA foreign_keys = ON|OFF|0|1 is permitted in dumps.
        if (preg_match('/\bPRAGMA\b/i', $normalized)
            && !preg_match('/\APRAGMA\s+foreign_keys\s*=\s*(?:ON|OFF|0|1)\z/i', $normalized)) {
            throw new RuntimeException('Backup file contains disallowed SQL directives.');
        }

        // Prevent parser-mode shifts (standard_conforming_strings=off, sql_mode, backslash_quote, arbitrary set_config)
        // that could cause quote-escape lexer desync between validation and execution.
        if (preg_match('/\bstandard_conforming_strings\b/i', $normalized)
            && !preg_match('/\ASET\s+(?:SESSION\s+)?standard_conforming_strings\s*=\s*on\z/i', $normalized)) {
            throw new RuntimeException('Backup file contains disallowed SQL parser-mode directives.');
        }
        if (preg_match('/\bset_config\s*\(/i', $normalized)) {
            if (
                $rawPrefixTruncated
                || !preg_match('/\ASELECT\s+pg_catalog\.set_config\(\s*\'\'\s*,\s*\'\'\s*,\s*false\s*\)\z/i', $normalized)
                || !preg_match('/\ASELECT\s+pg_catalog\.set_config\(\s*\'search_path\'\s*,\s*\'\'\s*,\s*false\s*\)\z/i', $normalizedRaw)
            ) {
                throw new RuntimeException('Backup file contains disallowed SQL parser-mode directives.');
            }
        }
        if (preg_match('/\bsql_mode\b/i', $normalized)) {
            $safeSqlMode = !$rawPrefixTruncated && (
                preg_match('/\ASET\s+@OLD_SQL_MODE\s*=\s*@@SQL_MODE\s*,\s*SQL_MODE\s*=\s*\'(?:NO_AUTO_VALUE_ON_ZERO)?\'\z/i', $normalizedRaw)
                || preg_match('/\ASET\s+SQL_MODE\s*=\s*@OLD_SQL_MODE\z/i', $normalizedRaw)
            );
            if (!$safeSqlMode) {
                throw new RuntimeException('Backup file contains disallowed SQL parser-mode directives.');
            }
        }

        // Restrict client character-set / encoding directives strictly to ASCII-safe encodings
        // so multibyte 0x5C trail bytes (SJIS/GBK/BIG5/GB18030) cannot desync quote escaping.
        if (preg_match('/\bclient_encoding\b/i', $normalized)) {
            if ($rawPrefixTruncated || !preg_match('/\ASET\s+(?:SESSION\s+)?client_encoding\s*(?:=|TO)\s*\'?(?:UTF8|UTF-8|LATIN1|ASCII|SQL_ASCII)\'?\z/i', $normalizedRaw)) {
                throw new RuntimeException('Backup file contains disallowed client encoding directives.');
            }
        }
        if (preg_match('/\b(?:SET\s+(?:NAMES|CHARACTER\s+SET)|character_set_client)\b/i', $normalized)) {
            $safeCharset = !$rawPrefixTruncated && (
                preg_match('/\ASET\s+NAMES\s+\'?(?:utf8mb4|utf8mb3|utf8|latin1|ascii)\'?(?:\s+COLLATE\s+\'?[A-Za-z0-9_]+\'?)?\z/i', $normalizedRaw)
                || preg_match('/\ASET\s+CHARACTER\s+SET\s+\'?(?:utf8mb4|utf8mb3|utf8|latin1|ascii)\'?\z/i', $normalizedRaw)
                || preg_match('/\ASET\s+@(?:OLD_CHARACTER_SET_CLIENT|saved_cs_client)\s*=\s*@@character_set_client\z/i', $normalizedRaw)
                || preg_match('/\ASET\s+character_set_client\s*=\s*@(?:OLD_CHARACTER_SET_CLIENT|saved_cs_client)\z/i', $normalizedRaw)
                || preg_match('/\ASET\s+(?:SESSION\s+)?character_set_client\s*=\s*\'?(?:utf8mb4|utf8mb3|utf8|latin1|ascii)\'?\z/i', $normalizedRaw)
            );
            if (!$safeCharset) {
                throw new RuntimeException('Backup file contains disallowed client encoding directives.');
            }
        }

        $disallowedPatterns = [
            '/\bbackslash_quote\b/i',
            '/\bDEFINER\s*=/i',
            '/\bINTO\s+(?:OUTFILE|DUMPFILE)\b/i',
            '/\bLOAD_FILE\s*\(/i',
            '/\bLOAD\s+(?:DATA|XML)\b/i',
            '/\ALOAD\s+\'\'/i',
            '/\bINSTALL\s+(?:PLUGIN|COMPONENT)\b/i',
            '/\b(?:ATTACH|DETACH)\b/i',
            '/\bLOAD_EXTENSION\s*\(/i',
            '/\bCOPY\b.*\b(?:FROM|TO)\s+PROGRAM\b/i',
            '/\bCOPY\b.*\b(?:FROM|TO)\s+\'\'/i',
            '/\ADO\b/i',
            '/\A(?:PREPARE|EXECUTE|DEALLOCATE)\b/i',
            '/\bALTER\s+SYSTEM\b/i',
            '/\bLANGUAGE\s+(?:c|internal|plpgsql|plpython\w*|plperl\w*|plsh|plruby|pltcl\w*)\b/i',
            '/\b(?:pg_read_file|pg_read_binary_file|pg_ls_dir|pg_stat_file|lo_import|lo_export|pg_execute_server_program|dblink|dblink_exec)\s*\(/i',
            '/\ASET\b.*\b(?:GLOBAL|PERSIST|PERSIST_ONLY)\b/i',
            '/@@(?:GLOBAL|PERSIST|PERSIST_ONLY)\b/i',
            '/\bCREATE\s+(?:OR\s+REPLACE\s+)?(?:(?:TEMP|TEMPORARY|CONSTRAINT|AGGREGATE|TRUSTED|PROCEDURAL|ALGORITHM\s*=\s*\w+|SQL\s+SECURITY\s+\w+)\s+)*(?:FUNCTION|PROCEDURE|TRIGGER|EVENT|RULE|EXTENSION|LANGUAGE)\b/i',
            '/\b(?:GRANT|REVOKE|CREATE\s+USER|ALTER\s+USER|CREATE\s+ROLE|ALTER\s+ROLE)\b/i',
        ];

        foreach ($disallowedPatterns as $pattern) {
            if (preg_match($pattern, $normalized)) {
                throw new RuntimeException('Backup file contains disallowed SQL directives.');
            }
        }

        return $normalized;
    }

    public function safeBackupFilename(?string $filename): ?string
    {
        if (!is_string($filename) || trim($filename) === '') {
            return null;
        }

        $trimmed = trim($filename);
        $base = basename(str_replace('\\', '/', $trimmed));
        if ($base !== $trimmed || !preg_match('/\A[A-Za-z0-9._-]+\.sql(?:\.enc)?\z/', $base) || str_contains($base, '..')) {
            return null;
        }

        return $base;
    }

    public function containedLocalBackupPath(string $safeFilename): ?string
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

    public function remoteBackupDisk(): ?string
    {
        try {
            $disk = app(ExcuseAttachmentStorage::class)->diskName();
            return $disk !== 'local' ? $disk : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Replicate a backup artifact to private remote storage without silently
     * downgrading server-side encryption when require_remote_sse is enabled.
     */
    public function persistToRemoteDisk(string $localPath, string $relativePath, bool $throwOnFailure = false): bool
    {
        $disk = $this->remoteBackupDisk();
        if (!$disk || !is_file($localPath)) {
            return false;
        }

        $stream = @fopen($localPath, 'rb');
        if ($stream === false) {
            return false;
        }

        try {
            $requireSse = (bool) config('services.backup.require_remote_sse', true);
            $options = $disk === 's3'
                ? ['visibility' => 'private', 'ServerSideEncryption' => 'AES256']
                : ['visibility' => 'private'];

            $stored = Storage::disk($disk)->put($relativePath, $stream, $options);
            if (!$stored && $disk === 's3' && !$requireSse && $this->isEncryptedFile($localPath)) {
                rewind($stream);
                $stored = Storage::disk($disk)->put($relativePath, $stream, ['visibility' => 'private']);
            }

            if (!$stored) {
                throw new RuntimeException("Remote storage disk [{$disk}] failed to store backup with required encryption.");
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('Failed to persist database backup to remote storage disk.', [
                'disk' => $disk,
                'exception' => get_class($e),
            ]);
            if ($throwOnFailure) {
                throw $e;
            }
            return false;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    public function resolveLocalBackupPath(string $safeFilename, string $relativePath): ?string
    {
        $contained = $this->containedLocalBackupPath($safeFilename);
        if ($contained !== null && is_file($contained)) {
            return $contained;
        }

        $disk = $this->remoteBackupDisk();
        if (!$disk) {
            return null;
        }

        $backupDir = $this->ensureBackupDirectory();
        $localPath = $backupDir . DIRECTORY_SEPARATOR . $safeFilename;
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

            $target = $this->openPrivateWriteHandle($tmpPath);
            try {
                stream_copy_to_stream($stream, $target);
            } finally {
                fclose($target);
                fclose($stream);
            }
            @chmod($tmpPath, 0600);

            if (!@rename($tmpPath, $localPath)) {
                @unlink($tmpPath);
                return null;
            }
            @chmod($localPath, 0600);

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

    public function deleteFromRemoteDisk(string $relativePath): void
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

    public function ensureBackupDirectory(): string
    {
        $path = storage_path('app/backups');
        if (!is_dir($path)) {
            File::ensureDirectoryExists($path, 0700, true);
        }
        @chmod($path, 0700);

        return $path;
    }

    private function resolveEncryptionKey(): string
    {
        $configured = (string) config('services.backup.encryption_key', '');
        if ($configured !== '') {
            $raw = $this->decodeKeyMaterial($configured);
            if (strlen($raw) < 16) {
                throw new RuntimeException('BACKUP_ENCRYPTION_KEY is too short (minimum 16 bytes required).');
            }
            return hash_hkdf('sha256', $raw, 32, 'osmena-db-backup-master-v1');
        }

        $appKey = (string) config('app.key', '');
        $rawAppKey = $this->decodeKeyMaterial($appKey);
        if (strlen($rawAppKey) < 16) {
            throw new RuntimeException('Application key or BACKUP_ENCRYPTION_KEY is required to encrypt database backups.');
        }

        return hash_hkdf('sha256', $rawAppKey, 32, 'osmena-db-backup-appkey-v1');
    }

    private function decodeKeyMaterial(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }
        if (str_starts_with($trimmed, 'base64:')) {
            $decoded = base64_decode(substr($trimmed, 7), true);
            return is_string($decoded) ? $decoded : '';
        }

        return $trimmed;
    }

    /** @return resource */
    private function openPrivateWriteHandle(string $filepath)
    {
        $this->touchPrivateFile($filepath);
        $handle = @fopen($filepath, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Cannot open backup file for writing.');
        }
        @chmod($filepath, 0600);

        return $handle;
    }

    private function touchPrivateFile(string $filepath): void
    {
        $prevUmask = @umask(0077);
        try {
            $fp = @fopen($filepath, 'c+b');
            if (is_resource($fp)) {
                fclose($fp);
            }
            @chmod($filepath, 0600);
        } finally {
            @umask($prevUmask);
        }
    }

    /** @param resource $handle */
    private function readExact($handle, int $length): ?string
    {
        $buffer = '';
        while (strlen($buffer) < $length) {
            $chunk = fread($handle, $length - strlen($buffer));
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $buffer .= $chunk;
        }

        return $buffer;
    }
}
