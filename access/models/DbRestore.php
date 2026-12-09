<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Database.php';
require_once __DIR__ . '/../../core/Env.php';
require_once __DIR__ . '/BackupCrypt.php';
require_once __DIR__ . '/BackupJob.php';
require_once __DIR__ . '/BackupService.php';
require_once __DIR__ . '/InterfaceRegistry.php';

/**
 * Restore from a database backup ZIP (2026-12-09), for the Console's
 * Monitoring page only.
 *
 *   inspect()  opens the ZIP with its password and lists the tables in its
 *              .sql (with rows). ATL's own tables (those an interface maps,
 *              the 5_priv_* ones left out) are the ones ticked by default:
 *              the database is shared with the main site, whose tables are
 *              in a full backup too and stay unticked unless chosen.
 *   restore()  loads each chosen table under a new name (zz_bkr<stamp>_n),
 *              then swaps them in with one RENAME TABLE: the current tables
 *              become zz_bko<stamp>_n, set aside, so the restore can be
 *              undone. If anything fails before the swap, nothing changed.
 *   undo()     puts the set-aside tables back (the restored ones dropped).
 *   purge()    drops the set-aside tables for good; the cron does it after
 *              IFACE_GRACE_DAYS (default 7).
 *
 * Its records are files (storage/backups/.restores/<stamp>.json): no table
 * of its own. Only backups this app made (BackupJob's .sql) are read.
 */
final class DbRestore
{
    /** Never replaced by a restore: the audit trail and the Interface Manager's own tables. */
    private const BLOCKED = '/^(5_priv_admin_activity_log|5_priv_iface_.*)$/i';

    private static function pdo(): PDO
    {
        return Database::connection()->pdo;
    }

    private static function dir(): string
    {
        $dir = BackupCrypt::dir() . '/.restores';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return $dir;
    }

    private static function raw(string $sql): void
    {
        $pdo = self::pdo();
        if ($pdo instanceof TablePdo) {
            (fn (string $s) => parent::exec($s))->call($pdo, $sql);
            return;
        }
        $pdo->exec($sql);
    }

    public static function graceDays(): int
    {
        return max(0, min(365, (int) Env::get('IFACE_GRACE_DAYS', '7')));
    }

    // ------------------------------------------------------------ reading a backup

    /**
     * Runs $fn over every line of the backup's .sql.
     *
     * @param callable(string): void $fn
     */
    private static function eachLine(string $file, string $password, callable $fn): void
    {
        if (!BackupJob::zipSupported()) {
            throw new RuntimeException('This server’s PHP cannot open password-protected (AES-256) ZIP files.');
        }
        $path = BackupService::resolveDownloadPath($file);
        if ($path === null || !is_file($path)) {
            throw new RuntimeException('That backup is no longer on the server.');
        }
        if (!str_contains(basename($path), '.zip')) {
            throw new RuntimeException('Only the password ZIP backups can be restored here.');
        }
        $tmp = null;
        if (str_ends_with($path, '.enc')) {
            $tmp = self::dir() . '/.open_' . bin2hex(random_bytes(6)) . '.zip';
            $fh = fopen($tmp, 'wb');
            if ($fh === false) {
                throw new RuntimeException('The backup could not be opened on the server.');
            }
            try {
                BackupCrypt::open($path, $fh);
            } finally {
                fclose($fh);
            }
            $path = $tmp;
        }
        try {
            $zip = new ZipArchive();
            if ($zip->open($path) !== true) {
                throw new RuntimeException('The backup ZIP could not be opened.');
            }
            $entry = null;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $n = (string) $zip->getNameIndex($i);
                if (str_ends_with($n, '.sql') && !str_contains($n, '/')) {
                    $entry = $n;
                }
            }
            if ($entry === null) {
                throw new RuntimeException('This backup holds no .sql file (an Excel-only backup cannot be restored).');
            }
            $zip->setPassword($password);
            $in = $zip->getStream($entry);
            $first = $in !== false ? fgets($in) : false;
            if ($first === false || !str_starts_with($first, '-- ATL database backup')) {
                throw new RuntimeException('Wrong password, or not a backup made by this app.');
            }
            while (($line = fgets($in)) !== false) {
                $fn($line);
            }
            fclose($in);
            $zip->close();
        } finally {
            if ($tmp !== null) {
                @unlink($tmp);
            }
        }
    }

    /**
     * The tables in a backup.
     *
     * @return list<array{name: string, rows: int, exists: bool, atl: bool, blocked: bool}>
     */
    public static function inspect(string $file, string $password): array
    {
        $found = [];
        self::eachLine($file, $password, static function (string $line) use (&$found): void {
            if ($line[0] === '-' && preg_match('/^-- Table `([A-Za-z0-9_]+)`: (\d+) rows/', $line, $m)) {
                $found[$m[1]] = (int) $m[2];
            }
        });
        if ($found === []) {
            throw new RuntimeException('No tables were found in this backup.');
        }
        $atl = [];
        foreach (InterfaceRegistry::all() as $i) {
            foreach ($i['tables'] as $t) {
                $atl[strtolower($t)] = true;
            }
        }
        $real = array_flip(array_map('strtolower', InterfaceRegistry::realTables()));
        $out = [];
        foreach ($found as $name => $rows) {
            $lc = strtolower($name);
            $blocked = preg_match(self::BLOCKED, $name) === 1;
            $out[] = [
                'name' => $name, 'rows' => $rows, 'exists' => isset($real[$lc]),
                'atl' => !$blocked && isset($atl[$lc]) && !str_starts_with($lc, '5_priv_'),
                'blocked' => $blocked,
            ];
        }
        return $out;
    }

    // ------------------------------------------------------------ restoring

    /**
     * @param list<string> $chosen
     * @return array<string, mixed> the restore's record
     */
    public static function restore(string $file, string $password, array $chosen, string $by): array
    {
        $list = [];
        foreach (self::inspect($file, $password) as $t) {
            $list[strtolower($t['name'])] = $t;
        }
        $want = [];
        foreach ($chosen as $c) {
            $t = $list[strtolower((string) $c)] ?? null;
            if ($t === null) {
                throw new RuntimeException('"' . $c . '" is not in this backup.');
            }
            if ($t['blocked']) {
                throw new RuntimeException('"' . $t['name'] . '" is never replaced by a restore.');
            }
            $want[$t['name']] = true;
        }
        if ($want === []) {
            throw new RuntimeException('Tick at least one table to restore.');
        }
        @set_time_limit(1800);
        $stamp = date('YmdHis');
        $pdo = self::pdo();
        $saved = $pdo->query('SELECT @@SESSION.sql_mode, @@SESSION.time_zone, @@SESSION.foreign_key_checks')->fetch(PDO::FETCH_NUM);
        // As the backup was written (BackupJob::start's header).
        self::raw("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
        self::raw("SET SESSION time_zone = '+00:00'");
        self::raw('SET SESSION foreign_key_checks = 0');
        self::raw('SET NAMES utf8mb4');

        $temps = [];
        $n = 0;
        try {
            $cur = null;
            $buf = '';
            self::eachLine($file, $password, static function (string $line) use (&$cur, &$buf, &$temps, &$n, $want, $stamp): void {
                if ($buf === '') {
                    if (str_starts_with($line, '-- Table `') && preg_match('/^-- Table `([A-Za-z0-9_]+)`/', $line, $m)) {
                        $cur = isset($want[$m[1]]) ? $m[1] : null;
                        return;
                    }
                    if ($cur === null || !(str_starts_with($line, 'CREATE TABLE `') || str_starts_with($line, 'INSERT INTO `'))) {
                        return;
                    }
                }
                $buf .= $line;
                if (!str_ends_with(rtrim($line), ';')) {
                    return;
                }
                $stmt = $buf;
                $buf = '';
                $head = 'CREATE TABLE `' . $cur . '`';
                if (str_starts_with($stmt, $head)) {
                    $temp = 'zz_bkr' . $stamp . '_' . $n++;
                    // Constraint names are unique per database: the copy gets new ones.
                    $body = preg_replace('/CONSTRAINT `[^`]+` /', '', substr($stmt, strlen($head)));
                    self::raw('CREATE TABLE `' . $temp . '`' . $body);
                    $temps[$cur] = $temp;
                    return;
                }
                $head = 'INSERT INTO `' . $cur . '` ';
                if (str_starts_with($stmt, $head) && isset($temps[$cur])) {
                    self::raw('INSERT INTO `' . $temps[$cur] . '` ' . substr($stmt, strlen($head)));
                }
            });
            foreach (array_keys($want) as $t) {
                if (!isset($temps[$t])) {
                    throw new RuntimeException('"' . $t . '" could not be read from the backup.');
                }
            }
            // The swap: one statement, so it happens all at once or not at all.
            $parts = [];
            $pairs = [];
            $i = 0;
            foreach ($temps as $t => $temp) {
                $real = InterfaceRegistry::realName($t);
                $old = null;
                if ($real !== null) {
                    $old = 'zz_bko' . $stamp . '_' . $i;
                    $parts[] = '`' . $real . '` TO `' . $old . '`';
                }
                $parts[] = '`' . $temp . '` TO `' . ($real ?? $t) . '`';
                $pairs[] = ['table' => $real ?? $t, 'old' => $old];
                $i++;
            }
            self::raw('RENAME TABLE ' . implode(', ', $parts));
        } catch (Throwable $e) {
            foreach ($temps as $temp) {
                try {
                    self::raw('DROP TABLE IF EXISTS `' . $temp . '`');
                } catch (Throwable $ignored) {
                }
            }
            throw $e;
        } finally {
            $pdo->prepare('SET SESSION sql_mode = ?, SESSION time_zone = ?')->execute([(string) $saved[0], (string) $saved[1]]);
            self::raw('SET SESSION foreign_key_checks = ' . ((int) $saved[2] === 0 ? 0 : 1));
            if (class_exists('TablePdo') && method_exists($pdo, 'forgetTables')) {
                $pdo->forgetTables();
            }
        }
        $record = [
            'stamp' => $stamp, 'file' => basename($file), 'by' => $by, 'at' => date('Y-m-d H:i:s'),
            'pairs' => $pairs, 'status' => 'restored',
            'purge_after' => date('Y-m-d H:i:s', time() + self::graceDays() * 86400),
        ];
        self::save($record);
        return $record;
    }

    /** Puts back the tables a restore set aside. @return array<string, mixed> */
    public static function undo(string $stamp): array
    {
        $r = self::find($stamp);
        if ($r === null || $r['status'] !== 'restored') {
            throw new RuntimeException('That restore can no longer be undone.');
        }
        $parts = [];
        $drop = [];
        foreach ($r['pairs'] as $i => $p) {
            $current = InterfaceRegistry::realName($p['table']);
            if ($p['old'] !== null && InterfaceRegistry::realName($p['old']) === null) {
                throw new RuntimeException('The set-aside copy of "' . $p['table'] . '" is gone; this restore cannot be undone.');
            }
            if ($current !== null) {
                $gone = 'zz_bku' . $stamp . '_' . $i;
                $parts[] = '`' . $current . '` TO `' . $gone . '`';
                $drop[] = $gone;
            }
            if ($p['old'] !== null) {
                $parts[] = '`' . $p['old'] . '` TO `' . $p['table'] . '`';
            }
        }
        if ($parts !== []) {
            self::raw('RENAME TABLE ' . implode(', ', $parts));
        }
        foreach ($drop as $t) {
            self::raw('DROP TABLE IF EXISTS `' . $t . '`');
        }
        self::forget();
        $r['status'] = 'undone';
        $r['undone_at'] = date('Y-m-d H:i:s');
        self::save($r);
        return $r;
    }

    /** Drops the tables a restore set aside: it can no longer be undone. @return array<string, mixed> */
    public static function purge(string $stamp): array
    {
        $r = self::find($stamp);
        if ($r === null || $r['status'] !== 'restored') {
            throw new RuntimeException('Nothing of that restore is waiting to be deleted.');
        }
        foreach ($r['pairs'] as $p) {
            if ($p['old'] !== null && preg_match('/^zz_bko\d{14}_\d+$/', $p['old'])) {
                self::raw('DROP TABLE IF EXISTS `' . $p['old'] . '`');
            }
        }
        self::forget();
        $r['status'] = 'kept';
        $r['purged_at'] = date('Y-m-d H:i:s');
        self::save($r);
        return $r;
    }

    /** The cron: purges restores past their grace period. */
    public static function purgeDue(callable $log): void
    {
        foreach (self::all() as $r) {
            if ($r['status'] === 'restored' && strtotime((string) $r['purge_after']) <= time()) {
                try {
                    self::purge((string) $r['stamp']);
                    $log('Restore ' . $r['stamp'] . ': set-aside tables deleted after the grace period.');
                } catch (Throwable $e) {
                    $log('Restore ' . $r['stamp'] . ': ' . $e->getMessage());
                }
            }
        }
    }

    // ------------------------------------------------------------ records

    /** @return list<array<string, mixed>> newest first */
    public static function all(): array
    {
        $out = [];
        foreach (glob(self::dir() . '/*.json') ?: [] as $f) {
            $r = json_decode((string) file_get_contents($f), true);
            if (is_array($r) && isset($r['stamp'])) {
                $out[] = $r;
            }
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) $b['stamp'], (string) $a['stamp']));
        return $out;
    }

    /** @return array<string, mixed>|null */
    private static function find(string $stamp): ?array
    {
        if (!preg_match('/^\d{14}$/', $stamp)) {
            return null;
        }
        $raw = @file_get_contents(self::dir() . '/' . $stamp . '.json');
        $r = $raw !== false ? json_decode($raw, true) : null;
        return is_array($r) ? $r : null;
    }

    /** @param array<string, mixed> $r */
    private static function save(array $r): void
    {
        file_put_contents(self::dir() . '/' . $r['stamp'] . '.json', json_encode($r, JSON_PRETTY_PRINT), LOCK_EX);
    }

    private static function forget(): void
    {
        $pdo = self::pdo();
        if (method_exists($pdo, 'forgetTables')) {
            $pdo->forgetTables();
        }
    }

    /**
     * An uploaded backup ZIP, checked with its password and kept with the
     * other backups (…_upload.sql.zip) so it can be restored like them.
     *
     * @param array<string, mixed> $up one entry of $_FILES
     * @return array{file: string, tables: list<array<string, mixed>>}
     */
    public static function upload(array $up, string $password): array
    {
        if (($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($up['tmp_name'] ?? ''))) {
            $code = (int) ($up['error'] ?? UPLOAD_ERR_NO_FILE);
            throw new RuntimeException($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE
                ? 'The file is bigger than this server accepts (' . ini_get('upload_max_filesize') . ').'
                : 'Choose the backup ZIP to upload.');
        }
        if (!preg_match('/\.zip$/i', (string) ($up['name'] ?? ''))) {
            throw new RuntimeException('Upload a backup .zip file.');
        }
        $creds = Database::credentials();
        $name = preg_replace('/[^A-Za-z0-9_\-]/', '_', (string) $creds['database']) . '_' . date('Ymd_His') . '_upload.sql.zip';
        $path = BackupCrypt::dir() . '/' . $name;
        if (!move_uploaded_file((string) $up['tmp_name'], $path)) {
            throw new RuntimeException('The upload could not be kept on the server.');
        }
        try {
            $tables = self::inspect($name, $password);
        } catch (Throwable $e) {
            @unlink($path);
            throw $e;
        }
        return ['file' => $name, 'tables' => $tables];
    }
}
