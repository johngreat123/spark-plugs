<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Database.php';
require_once __DIR__ . '/../../core/Env.php';
require_once __DIR__ . '/TableRegistry.php';

/**
 * Full-database backup. Tries mysqldump first (fast, exact); falls back to a
 * PHP-native SHOW CREATE TABLE + batched INSERT export when proc_open or the
 * mysqldump binary isn't available — the likely case on shared hosting, so
 * the fallback is built with equal care, not as an afterthought.
 */
final class BackupService
{
    /** BACKUP_DIR in .env, else storage/backups (BackupCrypt::dir(), 2026-12-07). */
    private static function storageDir(): string
    {
        require_once __DIR__ . '/BackupCrypt.php';
        return BackupCrypt::dir();
    }

    /**
     * A backup's file name: a password ZIP <base>.sql.zip / .xlsx.zip /
     * .sql-xlsx.zip (2026-12-09), or an older plain .sql / .xlsx; sealed
     * ones end .enc.
     */
    public const NAME = '/^[A-Za-z0-9_\-]+\.(sql|xlsx|sql-xlsx)(\.zip)?(\.enc)?$/';

    private static function mysqldumpAvailable(): bool
    {
        if (!function_exists('proc_open')) {
            return false;
        }
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        if (in_array('proc_open', $disabled, true)) {
            return false;
        }

        $path = Env::get('MYSQLDUMP_PATH', 'mysqldump');
        $result = self::runProcess([$path, '--version']);
        return $result['ok'];
    }

    /**
     * @param array<int, string> $argv
     * @return array{ok: bool, output: string}
     */
    private static function runProcess(array $argv): array
    {
        $spec = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = @proc_open($argv, $spec, $pipes);
        if (!is_resource($proc)) {
            return ['ok' => false, 'output' => ''];
        }
        $out = stream_get_contents($pipes[1]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        return ['ok' => $code === 0, 'output' => $out];
    }

    /**
     * @return array{ok: bool, file: string|null, method: string, message: string}
     */
    public static function run(string $password): array
    {
        require_once __DIR__ . '/BackupJob.php';
        if ($password === '' || !BackupJob::zipSupported()) {
            return ['ok' => false, 'file' => null, 'method' => 'none', 'message' => $password === '' ? 'A backup needs a password for its ZIP.' : 'This server cannot make AES-encrypted ZIP files.'];
        }
        $creds = Database::credentials();
        $dir = self::storageDir();
        $filename = $creds['database'] . '_' . date('Ymd_His') . '.sql';
        $filePath = $dir . '/' . $filename;

        if (self::mysqldumpAvailable()) {
            $ok = self::runMysqldump($creds, $filePath);
            if ($ok) {
                try {
                    $zipPath = $dir . '/' . substr($filename, 0, -4) . '.sql.zip';
                    BackupJob::zipEncrypted($zipPath, [$filename => $filePath], $password);
                } finally {
                    @unlink($filePath);
                }
                $filename = basename(BackupCrypt::seal($zipPath));
                return ['ok' => true, 'file' => $filename, 'method' => 'mysqldump', 'message' => 'Backup completed via mysqldump.'];
            }
            @unlink($filePath);
        }

        // Every table in the database (the old native export took only the
        // tables the admin console lists).
        try {
            require_once __DIR__ . '/BackupJob.php';
            $state = BackupJob::runToEnd('sql', (string) ($_SESSION['user']['username'] ?? 'system'), '', $password);
            return ['ok' => true, 'file' => $state['files'][0], 'method' => 'php-native', 'message' => 'Backup completed via PHP-native export.'];
        } catch (\Throwable $e) {
            error_log('BackupService::run — ' . $e->getMessage());
        }

        @unlink($filePath);
        return ['ok' => false, 'file' => null, 'method' => 'none', 'message' => 'Backup failed — neither mysqldump nor the PHP-native export could complete.'];
    }

    /**
     * @param array{host:string,port:mixed,database:string,username:string,password:string} $creds
     */
    private static function runMysqldump(array $creds, string $filePath): bool
    {
        $path = Env::get('MYSQLDUMP_PATH', 'mysqldump');

        // Credentials go into a --defaults-extra-file rather than argv —
        // argv is visible via the process list for the duration of the call
        // regardless of escaping.
        $iniFile = @tempnam(sys_get_temp_dir(), 'mysqldump_');
        if ($iniFile === false) {
            return false;
        }

        $ini = "[client]\n"
            . 'user=' . $creds['username'] . "\n"
            . 'password=' . $creds['password'] . "\n"
            . 'host=' . $creds['host'] . "\n"
            . 'port=' . $creds['port'] . "\n";
        file_put_contents($iniFile, $ini);
        chmod($iniFile, 0600);

        try {
            $argv = [$path, '--defaults-extra-file=' . $iniFile, '--single-transaction', '--routines', '--triggers', $creds['database']];

            $spec = [1 => ['file', $filePath, 'w'], 2 => ['pipe', 'w']];
            $proc = @proc_open($argv, $spec, $pipes);
            if (!is_resource($proc)) {
                return false;
            }
            fclose($pipes[2]);
            $code = proc_close($proc);

            return $code === 0 && is_file($filePath) && filesize($filePath) > 0;
        } finally {
            @unlink($iniFile);
        }
    }

    private static function runPhpNativeExport(string $filePath): bool
    {
        $pdo = Database::connection()->pdo;
        $tables = TableRegistry::listTables();

        $fh = @fopen($filePath, 'w');
        if ($fh === false) {
            return false;
        }

        // Medoo runs this connection with ANSI_QUOTES, and SHOW CREATE TABLE
        // follows it: it wrote CREATE TABLE "1v_enginelayouts" ("id" ...), which
        // a normal import rejects right after its DROP TABLE has run — a
        // restore that deletes the table and cannot recreate it. The mode is
        // taken off for the export and put back after, so the file comes out
        // with backticks like mysqldump's.
        $savedMode = (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        $plainMode = implode(',', array_filter(explode(',', $savedMode), static fn($m) => strcasecmp(trim($m), 'ANSI_QUOTES') !== 0));
        $pdo->prepare('SET SESSION sql_mode = ?')->execute([$plainMode]);

        try {
            fwrite($fh, "-- PHP-native export (mysqldump unavailable)\n-- Generated: " . date('c') . "\n\n");
            fwrite($fh, "SET FOREIGN_KEY_CHECKS=0;\n\n");

            foreach ($tables as $t) {
                $name = $t['name'];
                if (!TableRegistry::isValidTable($name)) {
                    continue;
                }

                $create = $pdo->query("SHOW CREATE TABLE `{$name}`")->fetch(PDO::FETCH_ASSOC);
                $createSql = $create['Create Table'] ?? null;
                if ($createSql === null) {
                    continue;
                }

                fwrite($fh, "DROP TABLE IF EXISTS `{$name}`;\n{$createSql};\n\n");

                $offset = 0;
                $chunk = 500;
                while (true) {
                    $stmt = $pdo->query("SELECT * FROM `{$name}` LIMIT {$chunk} OFFSET {$offset}");
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    if (!$rows) {
                        break;
                    }

                    $cols = array_keys($rows[0]);
                    $colList = implode(', ', array_map(static fn($c) => "`{$c}`", $cols));

                    $valueLines = [];
                    foreach ($rows as $row) {
                        $vals = array_map(static function ($v) use ($pdo) {
                            return $v === null ? 'NULL' : $pdo->quote((string) $v);
                        }, $row);
                        $valueLines[] = '(' . implode(', ', $vals) . ')';
                    }

                    fwrite($fh, "INSERT INTO `{$name}` ({$colList}) VALUES\n" . implode(",\n", $valueLines) . ";\n");

                    $offset += $chunk;
                    if (count($rows) < $chunk) {
                        break;
                    }
                }
                fwrite($fh, "\n");
            }

            fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");

            return true;
        } finally {
            fclose($fh);
            $pdo->prepare('SET SESSION sql_mode = ?')->execute([$savedMode]);
        }
    }

    /**
     * @return array<int, array{file: string, size: int, size_fmt: string, created_at: string}>
     */
    public static function list(): array
    {
        $dir = self::storageDir();
        $files = @scandir($dir) ?: [];
        $out = [];

        // Cross-referenced against 5_priv_admin_activity_log in PHP (not a
        // SQL JOIN or JSON function) to stay portable across an unknown
        // production MySQL/MariaDB version — each backup_run row's
        // `details` carries the filename and method it produced, so a
        // plain PHP array lookup by filename is enough to say who ran it
        // and which method (mysqldump vs PHP-native — i.e. whether this
        // environment has shell access or not) actually completed it.
        //
        // Leading-digit-named, so Medoo's own query builder can't address
        // it (it errors with "Incorrect table name"); raw PDO instead.
        $byFile = [];
        try {
            $stmt = Database::connection()->pdo->prepare(
                'SELECT `username`, `details` FROM `5_priv_admin_activity_log`
                 WHERE `action` = :action ORDER BY `id` DESC LIMIT 200'
            );
            $stmt->execute(['action' => 'backup_run']);
            $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $details = json_decode((string) ($row['details'] ?? '{}'), true);
                // One backup can make two files (SQL + Excel): `files` lists both.
                $logged = is_array($details) ? (array) ($details['files'] ?? [$details['file'] ?? null]) : [];
                foreach ($logged as $file) {
                    if (is_string($file) && $file !== '' && !isset($byFile[$file])) {
                        $byFile[$file] = [
                            'method'       => $details['method'] ?? null,
                            'triggered_by' => $row['username'] ?? null,
                        ];
                    }
                }
            }
        } catch (\Throwable $e) {
            // Activity log unavailable — the file listing below still works.
        }

        foreach ($files as $f) {
            if (!preg_match(self::NAME, $f)) {
                continue;
            }
            $full = $dir . '/' . $f;
            $meta = $byFile[$f] ?? ['method' => null, 'triggered_by' => null];
            $out[] = [
                'file'         => $f,
                'size'         => filesize($full) ?: 0,
                'size_fmt'     => self::formatBytes(filesize($full) ?: 0),
                'created_at'   => date('Y-m-d H:i:s', filemtime($full) ?: time()),
                'method'       => $meta['method'],
                'triggered_by' => $meta['triggered_by'],
                'type'         => str_contains($f, '.sql-xlsx') ? 'both' : (str_contains($f, '.xlsx') ? 'xlsx' : 'sql'),
                'locked'       => str_contains($f, '.zip'),
                'encrypted'    => str_ends_with($f, '.enc'),
                'schedule_id'  => preg_match('/_auto(\d+)\.(sql|xlsx|sql-xlsx)(\.zip)?(\.enc)?$/', $f, $m) ? (int) $m[1] : null,
            ];
        }

        usort($out, static fn($a, $b) => strcmp($b['created_at'], $a['created_at']));

        return $out;
    }

    public static function resolveDownloadPath(string $file): ?string
    {
        $file = basename($file);
        if (!preg_match(self::NAME, $file)) {
            return null;
        }

        $dir = realpath(self::storageDir());
        $full = realpath(self::storageDir() . '/' . $file);

        if ($dir === false || $full === false || !str_starts_with($full, $dir)) {
            return null;
        }

        return $full;
    }

    /**
     * Deletes one backup file. Reuses resolveDownloadPath()'s own name
     * validation and realpath-inside-storageDir() containment check — the
     * same two guards that make the download endpoint safe against path
     * traversal apply equally to delete.
     */
    public static function delete(string $file): bool
    {
        $path = self::resolveDownloadPath($file);
        if ($path === null || !is_file($path)) {
            return false;
        }

        return @unlink($path);
    }

    private static function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        if ($bytes < 1024 * 1024) {
            return round($bytes / 1024, 1) . ' KB';
        }
        return round($bytes / (1024 * 1024), 2) . ' MB';
    }
}
