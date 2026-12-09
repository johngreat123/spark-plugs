<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Database.php';
require_once __DIR__ . '/TableRegistry.php';
require_once __DIR__ . '/InterfaceCrypt.php';

/**
 * A backup done in steps, so it can show its progress (the Backup tab's bar,
 * 0-100 %) and run where a request may only last seconds (shared hosting).
 *
 *   start(format)  lists every table in the database with its row count and
 *                  makes a job folder (storage/backups/.jobs/<id>/state.json);
 *   step(id)       carries on for about $budget seconds: a few thousand rows,
 *                  table after table, then says how far it got;
 *   the last step  writes the file(s) into storage/backups/ and the job folder
 *                  is removed. runToEnd() does every step at once (the cron).
 *
 * Formats:
 *   sql   every table, structure and rows: the copy to restore from;
 *   xlsx  every table on its own sheet, for reading, with a Summary sheet
 *         first. Secrets are left out: password / 2FA columns, and the
 *         sessions, recovery-code and password-history tables;
 *   both  the two, from one read of the data.
 *
 * Password (2026-12-09): every backup is one ZIP, AES-256 encrypted with
 * the password given when it starts (or the schedule's): <base>.sql.zip,
 * <base>.xlsx.zip or <base>.sql-xlsx.zip. While the job runs the password
 * sits in its state file encrypted (InterfaceCrypt), and is gone when it
 * ends. The server does not keep it: without it the ZIP cannot be opened.
 *
 * Rows are read by primary key (WHERE id > last), so a long table costs the
 * same per step from start to end. Steps are separate requests, so a backup
 * is not one snapshot: a row saved while it runs may or may not be in it.
 */
final class BackupJob
{
    public const FORMATS = ['sql', 'xlsx', 'both'];
    private const CHUNK = 500;
    /** Excel's limits: rows per sheet (one is the head row) and characters per cell. */
    private const XLSX_MAX_ROWS = 1048575;
    private const XLSX_MAX_CELL = 32767;
    /** Tables that are only secrets: never in the Excel copy (the .sql has them). */
    private const XLSX_SKIP_TABLES = ['5_priv_user_sessions', '5_priv_user_recovery_codes', '5_priv_password_history'];
    /** Columns that are secrets, in any table: never in the Excel copy. */
    private const XLSX_SKIP_COLUMNS = ['password', 'password_hash', 'totp_secret', 'totp_enabled_at', 'totp_last_step', 'totp_required', 'token', 'token_hash', 'code_hash'];

    /** BACKUP_DIR in .env, else storage/backups (BackupCrypt::dir(), 2026-12-07). */
    public static function backupDir(): string
    {
        require_once __DIR__ . '/BackupCrypt.php';
        return BackupCrypt::dir();
    }

    /**
     * Work folders. The web server and the cron may run as different users
     * (Apache's "daemon" here, the account on cPanel), so each makes the
     * other's folders writable; a folder neither can write is reported.
     */
    private static function jobsDir(): string
    {
        $dir = self::backupDir() . '/.jobs';
        if (!is_dir($dir)) {
            $old = umask(0);
            @mkdir($dir, 0777, true);
            umask($old);
        }
        if (!is_writable($dir)) {
            throw new RuntimeException('storage/backups/.jobs is not writable by the web server — make it writable (chmod 777) or delete it so it is made again.');
        }
        return $dir;
    }

    private static function pdo(): PDO
    {
        return Database::connection()->pdo;
    }

    /**
     * A new job. $tag goes into the file name: '' for a backup run by hand,
     * "auto<id>" for schedule <id> (so its old files can be told apart).
     *
     * @return array<string, mixed> the job's state
     */
    public static function start(string $format, string $by, string $tag = '', string $password = ''): array
    {
        if (!in_array($format, self::FORMATS, true)) {
            throw new InvalidArgumentException('Unknown backup format.');
        }
        if ($password === '') {
            throw new InvalidArgumentException('A backup needs a password for its ZIP.');
        }
        if (!self::zipSupported()) {
            throw new RuntimeException('This server\'s PHP cannot make AES-encrypted ZIP files (the zip extension with libzip 1.2 or newer is needed).');
        }
        if (!InterfaceCrypt::ready()) {
            throw new RuntimeException('Set APP_ENC_KEY (or IFACE_ENC_KEY) in core/.env, so the password can be held encrypted while the backup runs.');
        }
        // Said now, not after the whole backup has been read.
        if (!is_writable(self::backupDir())) {
            throw new RuntimeException('storage/backups is not writable by the web server, so a backup could not be saved there. Make the folder writable (chmod 775 for the same owner, 777 otherwise).');
        }
        self::cleanStaleJobs();
        $pdo = self::pdo();
        $creds = Database::credentials();

        $tables = [];
        $names = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN, 0);
        sort($names, SORT_STRING | SORT_FLAG_CASE);
        foreach ($names as $name) {
            $name = (string) $name;
            if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
                continue;   // a name this file could not quote safely
            }
            if (preg_match('/^zz_(iface|bk)/i', $name)) {
                continue;   // copies set aside by a cleanup or a restore, not live data
            }
            $rows = (int) $pdo->query('SELECT COUNT(*) FROM `' . $name . '`')->fetchColumn();
            $tables[] = [
                'name'  => $name,
                'rows'  => $rows,
                'done'  => 0,
                'key'   => self::keysetColumn($pdo, $name),
                'last'  => null,       // keyset: the last key written
                'begun' => false,      // structure / sheet head written
                'xlsx'  => in_array(strtolower($name), self::XLSX_SKIP_TABLES, true) ? false : true,
                'part'  => 1,          // sheet number when a table outgrows one sheet
                'partRows' => 0,
            ];
        }

        $id = bin2hex(random_bytes(8));
        $stamp = date('Ymd_His');
        $base = preg_replace('/[^A-Za-z0-9_\-]/', '_', (string) $creds['database']) . '_' . $stamp . ($tag !== '' ? '_' . $tag : '');
        $state = [
            'id'         => $id,
            'format'     => $format,
            'by'         => $by,
            'tag'        => $tag,
            'base'       => $base,
            'started_at' => date('Y-m-d H:i:s'),
            'started_ts' => microtime(true),
            'tables'     => $tables,
            'at'         => 0,          // index of the table in hand
            'total'      => array_sum(array_column($tables, 'rows')) + count($tables),
            'units'      => 0,          // rows written + tables finished
            'sheets'     => [],         // [file, name] for the workbook
            'phase'      => 'rows',     // rows -> finish -> done
            'files'      => [],
            'pass'       => InterfaceCrypt::encrypt($password),
        ];
        $old = umask(0);
        $made = @mkdir(self::jobsDir() . '/' . $id, 0777, true);
        umask($old);
        if (!$made) {
            throw new RuntimeException('The backup could not make its work folder in storage/backups/.jobs.');
        }
        if (self::wantsSql($state)) {
            file_put_contents(self::jobPath($id, 'dump.sql'),
                "-- ATL database backup: every table, structure and rows.\n"
                . '-- Database: ' . $creds['database'] . '. Made ' . date('c') . ' by ' . $by . ".\n"
                . "-- Restore: import this file into an empty database (phpMyAdmin, Import).\n\n"
                . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\nSET time_zone = '+00:00';\n\n");
        }
        self::save($state);
        return $state;
    }

    /**
     * Carries a job on for about $budget seconds.
     *
     * @return array<string, mixed> its state
     */
    public static function step(string $id, float $budget = 1.5): array
    {
        $state = self::load($id);
        if ($state === null) {
            throw new RuntimeException('This backup is no longer running.');
        }
        if ($state['phase'] === 'done') {
            return $state;
        }
        @set_time_limit(300);
        $until = microtime(true) + $budget;
        $pdo = self::pdo();

        // SHOW CREATE TABLE follows ANSI_QUOTES (Medoo turns it on), which
        // would write "name" instead of `name`: off while this step runs.
        $savedMode = (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        $plain = implode(',', array_filter(explode(',', $savedMode), static fn($m) => strcasecmp(trim($m), 'ANSI_QUOTES') !== 0));
        $pdo->prepare('SET SESSION sql_mode = ?')->execute([$plain]);
        // TIMESTAMP columns are read in UTC, as the file restores them
        // (SET time_zone = '+00:00' at its top), so a restore gives back the
        // same moments whatever the server's own time zone is.
        $savedZone = (string) $pdo->query('SELECT @@SESSION.time_zone')->fetchColumn();
        $pdo->exec("SET SESSION time_zone = '+00:00'");
        try {
            while ($state['phase'] === 'rows' && microtime(true) < $until) {
                if ($state['at'] >= count($state['tables'])) {
                    $state['phase'] = 'finish';
                    break;
                }
                self::stepTable($pdo, $state);
            }
            if ($state['phase'] === 'finish' && microtime(true) < $until + 30) {
                self::finish($state);
            }
        } finally {
            $pdo->prepare('SET SESSION sql_mode = ?')->execute([$savedMode]);
            $pdo->prepare('SET SESSION time_zone = ?')->execute([$savedZone]);
        }
        if ($state['phase'] !== 'done') {
            self::save($state);
        }
        return $state;
    }

    /** Every step of a new job at once (the scheduler). @return array<string, mixed> */
    public static function runToEnd(string $format, string $by, string $tag, string $password): array
    {
        $state = self::start($format, $by, $tag, $password);
        try {
            while ($state['phase'] !== 'done') {
                $state = self::step($state['id'], 30.0);
            }
        } catch (Throwable $e) {
            self::cancel($state['id']);
            throw $e;
        }
        return $state;
    }

    /** A job's progress without changing it, or null. @return array<string, mixed>|null */
    public static function peek(string $id): ?array
    {
        $state = self::load($id);
        return $state === null ? null : self::progress($state);
    }

    public static function cancel(string $id): void
    {
        if (!self::validId($id)) {
            return;
        }
        self::removeDir(self::jobsDir() . '/' . $id);
    }

    /**
     * What the screen shows of a job.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    public static function progress(array $state): array
    {
        $done = $state['phase'] === 'done';
        $pct = $done ? 100 : (int) floor(min(99, 100 * $state['units'] / max(1, $state['total'])));
        $t = $state['tables'][$state['at']] ?? null;
        $elapsed = microtime(true) - (float) $state['started_ts'];
        return [
            'id'       => $state['id'],
            'format'   => $state['format'],
            'percent'  => $pct,
            'done'     => $done,
            'phase'    => $state['phase'],
            'table'    => $t ? $t['name'] : null,
            'tableRows' => $t ? $t['rows'] : 0,
            'tableDone' => $t ? $t['done'] : 0,
            'tableIndex' => min($state['at'] + 1, count($state['tables'])),
            'tableCount' => count($state['tables']),
            'rowsDone' => array_sum(array_column($state['tables'], 'done')),
            'rowsTotal' => array_sum(array_column($state['tables'], 'rows')),
            'elapsed'  => round($elapsed, 1),
            'files'    => $state['files'],
        ];
    }

    // ------------------------------------------------------------ the work

    /** @param array<string, mixed> $state */
    private static function stepTable(PDO $pdo, array &$state): void
    {
        $t = &$state['tables'][$state['at']];
        $name = $t['name'];
        $sql = self::wantsSql($state);
        $xlsx = self::wantsXlsx($state) && $t['xlsx'];

        if (!$t['begun']) {
            if ($sql) {
                $create = $pdo->query('SHOW CREATE TABLE `' . $name . '`')->fetch(PDO::FETCH_ASSOC);
                $createSql = (string) ($create['Create Table'] ?? '');
                self::append($state['id'], 'dump.sql',
                    "--\n-- Table `{$name}`: {$t['rows']} rows\n--\nDROP TABLE IF EXISTS `{$name}`;\n{$createSql};\n\n");
            }
            if ($xlsx) {
                self::beginSheet($pdo, $state, $t);
            }
            $t['begun'] = true;
        }

        $rows = self::readChunk($pdo, $t);
        if ($rows !== []) {
            if ($sql) {
                self::append($state['id'], 'dump.sql', self::insertSql($pdo, $name, $rows));
            }
            if ($xlsx) {
                self::sheetRows($pdo, $state, $t, $rows);
            }
            $t['done'] += count($rows);
            $state['units'] += count($rows);
        }
        if (count($rows) < self::CHUNK) {
            // The table is done (a count taken at the start may differ by a
            // row or two saved since: the rows are what was read).
            if ($sql) {
                self::append($state['id'], 'dump.sql', "\n");
            }
            if ($xlsx) {
                self::endSheet($state, $t);
            }
            $t['rows'] = max($t['rows'], $t['done']);
            $state['units'] += 1;
            $state['at']++;
        }
        unset($t);
    }

    /**
     * The next rows of a table: by its one numeric primary key when it has
     * one, else by position.
     *
     * @param array<string, mixed> $t
     * @return array<int, array<string, mixed>>
     */
    private static function readChunk(PDO $pdo, array &$t): array
    {
        $name = $t['name'];
        if ($t['key'] !== null) {
            $k = $t['key'];
            if ($t['last'] === null) {
                $stmt = $pdo->query("SELECT * FROM `{$name}` ORDER BY `{$k}` LIMIT " . self::CHUNK);
            } else {
                $stmt = $pdo->prepare("SELECT * FROM `{$name}` WHERE `{$k}` > ? ORDER BY `{$k}` LIMIT " . self::CHUNK);
                $stmt->execute([$t['last']]);
            }
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($rows !== []) {
                $t['last'] = $rows[count($rows) - 1][$k];
            }
            return $rows;
        }
        $stmt = $pdo->query("SELECT * FROM `{$name}` LIMIT " . self::CHUNK . ' OFFSET ' . (int) $t['done']);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** A table's primary key, when it is one numeric column. */
    private static function keysetColumn(PDO $pdo, string $name): ?string
    {
        $keys = $pdo->query("SHOW KEYS FROM `{$name}` WHERE Key_name = 'PRIMARY'")->fetchAll(PDO::FETCH_ASSOC);
        if (count($keys) !== 1) {
            return null;
        }
        $col = (string) $keys[0]['Column_name'];
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `{$name}` WHERE Field = ?");
        $stmt->execute([$col]);
        $type = strtolower((string) ($stmt->fetch(PDO::FETCH_ASSOC)['Type'] ?? ''));
        return preg_match('/^(tiny|small|medium|big)?int\b/', $type) && preg_match('/^[A-Za-z0-9_ ]+$/', $col) ? $col : null;
    }

    /** @param array<int, array<string, mixed>> $rows */
    private static function insertSql(PDO $pdo, string $name, array $rows): string
    {
        $cols = implode(', ', array_map(static fn($c) => '`' . str_replace('`', '``', (string) $c) . '`', array_keys($rows[0])));
        $out = '';
        foreach (array_chunk($rows, 250) as $part) {
            $lines = [];
            foreach ($part as $row) {
                $lines[] = '(' . implode(', ', array_map(static fn($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $row)) . ')';
            }
            $out .= "INSERT INTO `{$name}` ({$cols}) VALUES\n" . implode(",\n", $lines) . ";\n";
        }
        return $out;
    }

    // ------------------------------------------------------------ the workbook

    /** @param array<string, mixed> $state @param array<string, mixed> $t */
    private static function beginSheet(PDO $pdo, array &$state, array &$t): void
    {
        $cols = [];
        $numeric = [];
        foreach ($pdo->query('SHOW COLUMNS FROM `' . $t['name'] . '`')->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $col = (string) $c['Field'];
            if (in_array(strtolower($col), self::XLSX_SKIP_COLUMNS, true)) {
                continue;
            }
            $cols[] = $col;
            $numeric[$col] = preg_match('/^(tinyint|smallint|mediumint|int|bigint|decimal|float|double)\b/i', (string) $c['Type']) === 1;
        }
        $t['cols'] = $cols;
        $t['numeric'] = $numeric;
        self::openSheetFile($state, $t);
    }

    /** @param array<string, mixed> $state @param array<string, mixed> $t */
    private static function openSheetFile(array &$state, array &$t): void
    {
        $n = count($state['sheets']) + 2;   // sheet1 is the Summary
        $file = 'sheet' . $n . '.xml';
        $label = $t['name'] . ($t['part'] > 1 ? ' (' . $t['part'] . ')' : '');
        $state['sheets'][] = ['file' => $file, 'name' => self::sheetName($label, $state['sheets']), 'table' => $t['name']];
        $t['sheet'] = $file;
        $t['partRows'] = 0;
        $head = '<row r="1">';
        foreach ($t['cols'] as $i => $c) {
            $head .= '<c r="' . self::colName($i + 1) . '1" t="inlineStr" s="1"><is><t>' . self::xml((string) $c) . '</t></is></c>';
        }
        $head .= '</row>';
        $width = '';
        if ($t['cols'] !== []) {
            $width = '<cols><col min="1" max="' . count($t['cols']) . '" width="18" customWidth="1"/></cols>';
        }
        self::append($state['id'], $file,
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . $width . '<sheetData>' . $head);
    }

    /** @param array<string, mixed> $state @param array<string, mixed> $t @param array<int, array<string, mixed>> $rows */
    private static function sheetRows(PDO $pdo, array &$state, array &$t, array $rows): void
    {
        $buf = '';
        foreach ($rows as $row) {
            if ($t['partRows'] >= self::XLSX_MAX_ROWS) {
                self::append($state['id'], $t['sheet'], $buf);
                $buf = '';
                self::endSheet($state, $t);
                $t['part']++;
                self::openSheetFile($state, $t);
            }
            $r = $t['partRows'] + 2;
            $line = '<row r="' . $r . '">';
            foreach ($t['cols'] as $i => $c) {
                $v = $row[$c] ?? null;
                if ($v === null || $v === '') {
                    continue;
                }
                $ref = self::colName($i + 1) . $r;
                $s = (string) $v;
                if ($t['numeric'][$c] && is_numeric($s) && strlen($s) < 16) {
                    $line .= '<c r="' . $ref . '"><v>' . $s . '</v></c>';
                } else {
                    if (strlen($s) > self::XLSX_MAX_CELL) {
                        $s = mb_substr($s, 0, self::XLSX_MAX_CELL - 20) . ' …[cut for Excel]';
                    }
                    $line .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . self::xml($s) . '</t></is></c>';
                }
            }
            $buf .= $line . '</row>';
            $t['partRows']++;
        }
        self::append($state['id'], $t['sheet'], $buf);
    }

    /** @param array<string, mixed> $state @param array<string, mixed> $t */
    private static function endSheet(array &$state, array &$t): void
    {
        $last = self::colName(max(1, count($t['cols']))) . ($t['partRows'] + 1);
        self::append($state['id'], $t['sheet'], '</sheetData><autoFilter ref="A1:' . $last . '"/></worksheet>');
    }

    /** @param array<string, mixed> $state */
    private static function finish(array &$state): void
    {
        $id = $state['id'];
        $dir = self::backupDir();
        $password = InterfaceCrypt::decrypt($state['pass'] ?? null);
        if ($password === null || $password === '') {
            throw new RuntimeException('The backup password could not be read back; start the backup again.');
        }
        $inside = [];
        if (self::wantsSql($state)) {
            self::append($id, 'dump.sql', "SET FOREIGN_KEY_CHECKS = 1;\n-- End of backup.\n");
            $inside[$state['base'] . '.sql'] = self::jobPath($id, 'dump.sql');
        }
        if (self::wantsXlsx($state)) {
            self::buildWorkbook($state, self::jobPath($id, 'book.xlsx'));
            $inside[$state['base'] . '.xlsx'] = self::jobPath($id, 'book.xlsx');
        }
        $file = $state['base'] . '.' . ($state['format'] === 'both' ? 'sql-xlsx' : $state['format']) . '.zip';
        self::zipEncrypted($dir . '/' . $file, $inside, $password);
        // Also sealed at rest when BACKUP_ENC_KEY is set (BackupCrypt).
        $state['files'][] = basename(BackupCrypt::seal($dir . '/' . $file));
        unset($state['pass']);
        $state['phase'] = 'done';
        $state['units'] = $state['total'];
        self::removeDir(self::jobsDir() . '/' . $id);
    }

    public static function zipSupported(): bool
    {
        return class_exists('ZipArchive') && defined('ZipArchive::EM_AES_256')
            && method_exists('ZipArchive', 'setEncryptionName');
    }

    /**
     * Packs $inside (name in the ZIP => file on disk) into $target, every
     * entry AES-256 encrypted with $password, then opens it again with the
     * password and checks every entry against its source (SHA-256) before
     * it counts. A ZIP that fails is removed.
     *
     * @param array<string, string> $inside
     */
    public static function zipEncrypted(string $target, array $inside, string $password): void
    {
        if (!self::zipSupported()) {
            throw new RuntimeException('This server\'s PHP cannot make AES-encrypted ZIP files.');
        }
        $part = $target . '.part';
        @unlink($part);
        $zip = new ZipArchive();
        if ($zip->open($part, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The backup ZIP could not be made in storage/backups.');
        }
        $ok = true;
        foreach ($inside as $name => $path) {
            if (!$zip->addFile($path, $name) || !$zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password)) {
                $ok = false;
                break;
            }
        }
        if (!$ok || !$zip->close()) {
            @unlink($part);
            throw new RuntimeException('The backup ZIP could not be written (is the disk full?).');
        }
        $check = new ZipArchive();
        try {
            if ($check->open($part) !== true || $check->numFiles !== count($inside) || !$check->setPassword($password)) {
                throw new RuntimeException('The backup ZIP could not be opened again to check it.');
            }
            foreach ($inside as $name => $path) {
                $in = $check->getStream($name);
                if ($in === false) {
                    throw new RuntimeException("\"{$name}\" is missing from the backup ZIP.");
                }
                $h = hash_init('sha256');
                while (!feof($in)) {
                    $piece = fread($in, 1048576);
                    if ($piece === false) {
                        break;
                    }
                    hash_update($h, $piece);
                }
                fclose($in);
                if (!hash_equals((string) hash_file('sha256', $path), hash_final($h))) {
                    throw new RuntimeException("\"{$name}\" did not come out of the backup ZIP as it went in.");
                }
            }
            $check->close();
        } catch (Throwable $e) {
            @unlink($part);
            throw $e;
        }
        @unlink($target);
        if (!@rename($part, $target)) {
            @unlink($part);
            throw new RuntimeException('The backup ZIP could not be saved in storage/backups.');
        }
    }

    /** @param array<string, mixed> $state */
    private static function buildWorkbook(array $state, string $target): void
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('The PHP zip extension is needed for the Excel backup.');
        }
        $id = $state['id'];
        $tmp = $target . '.part';
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The Excel file could not be written.');
        }

        // The Summary sheet: what is in the workbook.
        $sum = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<cols><col min="1" max="1" width="38" customWidth="1"/><col min="2" max="3" width="16" customWidth="1"/></cols><sheetData>';
        $cell = static fn(string $ref, string $v, int $s = 0): string => '<c r="' . $ref . '" t="inlineStr"' . ($s ? ' s="' . $s . '"' : '') . '><is><t xml:space="preserve">' . self::xml($v) . '</t></is></c>';
        $creds = Database::credentials();
        $sum .= '<row r="1">' . $cell('A1', 'ATL backup — ' . $creds['database'], 1) . '</row>';
        $sum .= '<row r="2">' . $cell('A2', 'Made ' . $state['started_at'] . ' by ' . $state['by']) . '</row>';
        $sum .= '<row r="3">' . $cell('A3', 'One sheet per table. Passwords, 2FA secrets and sign-in sessions are left out; the .sql backup has everything.') . '</row>';
        $sum .= '<row r="5">' . $cell('A5', 'Table', 1) . $cell('B5', 'Rows', 1) . $cell('C5', 'Sheet', 1) . '</row>';
        $r = 6;
        foreach ($state['tables'] as $t) {
            $sheet = $t['xlsx'] ? implode(', ', array_column(array_filter($state['sheets'], static fn($s) => $s['table'] === $t['name']), 'name')) : 'not in Excel (secrets)';
            $sum .= '<row r="' . $r . '">' . $cell('A' . $r, $t['name']) . '<c r="B' . $r . '"><v>' . (int) $t['done'] . '</v></c>' . $cell('C' . $r, $sheet) . '</row>';
            $r++;
        }
        $sum .= '</sheetData></worksheet>';
        $zip->addFromString('xl/worksheets/sheet1.xml', $sum);

        $sheets = array_merge([['file' => 'sheet1.xml', 'name' => 'Summary']], $state['sheets']);
        $wbSheets = '';
        $rels = '';
        $types = '';
        foreach ($sheets as $i => $s) {
            $n = $i + 1;
            $wbSheets .= '<sheet name="' . self::xml($s['name']) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
            $rels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/' . $s['file'] . '"/>';
            $types .= '<Override PartName="/xl/worksheets/' . $s['file'] . '" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            if ($i > 0) {
                $zip->addFile(self::jobPath($id, $s['file']), 'xl/worksheets/' . $s['file']);
                // Fastest deflate: a big sheet packs several times quicker,
                // for a file only a little larger.
                $zip->setCompressionName('xl/worksheets/' . $s['file'], ZipArchive::CM_DEFLATE, 1);
            }
        }
        $styles = count($sheets) + 1;
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . $types . '</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $wbSheets . '</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rels
            . '<Relationship Id="rId' . $styles . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF3F0E9"/><bgColor indexed="64"/></patternFill></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/></cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>');
        if (!$zip->close()) {
            @unlink($tmp);
            throw new RuntimeException('The Excel file could not be finished.');
        }
        if (!@rename($tmp, $target)) {
            @unlink($tmp);
            throw new RuntimeException('The Excel file could not be moved into storage/backups.');
        }
    }

    // ------------------------------------------------------------ helpers

    /** @param array<string, mixed> $state */
    private static function wantsSql(array $state): bool { return $state['format'] !== 'xlsx'; }
    /** @param array<string, mixed> $state */
    private static function wantsXlsx(array $state): bool { return $state['format'] !== 'sql'; }

    /** Text for XML: characters XML cannot hold are dropped, bad UTF-8 mended. */
    private static function xml(string $s): string
    {
        if (!mb_check_encoding($s, 'UTF-8')) {
            $s = mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
        }
        $s = (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $s);
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    public static function colName(int $col): string
    {
        $name = '';
        while ($col > 0) {
            $m = ($col - 1) % 26;
            $name = chr(65 + $m) . $name;
            $col = intdiv($col - 1, 26);
        }
        return $name;
    }

    /**
     * A sheet name Excel takes: no []:*?/\, at most 31 characters, not used yet.
     *
     * @param array<int, array{name: string}> $taken
     */
    private static function sheetName(string $name, array $taken): string
    {
        $name = trim((string) preg_replace('/[\[\]:*?\/\\\\]/', '_', $name), "' ");
        $name = mb_substr($name !== '' ? $name : 'Sheet', 0, 31);
        $used = array_map('mb_strtolower', array_column($taken, 'name'));
        $used[] = 'summary';
        $try = $name;
        for ($i = 2; in_array(mb_strtolower($try), $used, true); $i++) {
            $try = mb_substr($name, 0, 31 - strlen((string) $i) - 1) . '~' . $i;
        }
        return $try;
    }

    private static function validId(string $id): bool
    {
        return preg_match('/^[a-f0-9]{16}$/', $id) === 1;
    }

    private static function jobPath(string $id, string $file): string
    {
        return self::jobsDir() . '/' . $id . '/' . $file;
    }

    private static function append(string $id, string $file, string $text): void
    {
        if ($text === '') {
            return;
        }
        if (@file_put_contents(self::jobPath($id, $file), $text, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException('The backup could not write to storage/backups — is the disk full, or the folder not writable?');
        }
    }

    /** @return array<string, mixed>|null */
    private static function load(string $id): ?array
    {
        if (!self::validId($id)) {
            return null;
        }
        $raw = @file_get_contents(self::jobPath($id, 'state.json'));
        $state = $raw !== false ? json_decode($raw, true) : null;
        return is_array($state) ? $state : null;
    }

    /** @param array<string, mixed> $state */
    private static function save(array $state): void
    {
        if (@file_put_contents(self::jobPath($state['id'], 'state.json'), json_encode($state), LOCK_EX) === false) {
            throw new RuntimeException('The backup could not save its progress in storage/backups/.jobs.');
        }
    }

    /** Jobs left behind (a closed tab mid-backup) are removed after 6 hours. */
    private static function cleanStaleJobs(): void
    {
        foreach (glob(self::jobsDir() . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (self::validId(basename($dir)) && (time() - (int) @filemtime($dir . '/state.json')) > 6 * 3600) {
                self::removeDir($dir);
            }
        }
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    }
}
