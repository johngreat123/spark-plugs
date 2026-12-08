<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Debug.php';
require_once __DIR__ . '/../core/AppState.php';
require_once __DIR__ . '/VinDetail.php';

/**
 * Incomplete VINs (user, 2026-11-18; MAYT, "ticked = not done", Edit / Delete
 * and Remarks 2026-11-19): the Plug, Duty and MAYT processes of each VIN, in
 * `5_vin_process_tracking` (named `tbl_5_vin_process_tracking` until
 * 2026-11-19, user):
 *
 *   id, vin, period, process_type, duty, plug, mayt, staff, plug_date,
 *   duty_date, mayt_date, complain, remarks, created_at, updated_at,
 *   deleted_at, deleted_by, deleted_key
 *
 *  - `period`: model years (2003-2007), entered from 2026-11-20 to 2026-11-25
 *    and not any more (user: "in the Input do not add the From and To"). The
 *    column and what it holds are kept; nothing writes it. The Report's period
 *    is when a VIN was saved (created_at).
 *  - Every VIN needs three processes: Plug, Duty and MAYT. A ticked process
 *    is one NOT done (user, 2026-11-19: "the one checked is the one not
 *    done"), and so are the columns: `plug` / `duty` / `mayt` are 1 while that
 *    process is not done (ticked) and 0 once it is done (unticked) - user,
 *    2026-11-19: "not done thats checked 1 but unchecked is 0". Its `_date` is
 *    when it was completed on the console (empty for one already done when
 *    the VIN was entered). `process_type` lists the processes not done - the
 *    ones at 1 - e.g. 'Plug,MAYT'; empty once all three are done.
 *  - Input: a VIN (or several), the processes not done ticked, and up to three
 *    comments (user, 2026-11-20) - kept in `complain`, one a line, numbered
 *    "1. ...", "2. ...", "3. ..." (the console writes and reads them; the
 *    server keeps the text as given). A new VIN needs at least one ticked - it is on the list
 *    because something is not done; the ones not ticked are done. A VIN
 *    already on the list is changed in place, never added twice.
 *  - Nothing is listed until a VIN is entered or a search made (user,
 *    2026-11-25): Input shows the record of the VIN typed, to change; Report
 *    the VINs searched, or saved in a period. The Remarks are entered on
 *    Report by whoever follows up a process not done (user, 2026-11-19).
 *  - Delete hides a record, it is never erased (user, 2026-11-25): its
 *    `deleted_key` becomes its id (0 on the list), with `deleted_at` and
 *    `deleted_by`. Hidden, it is in no search, list or save; its VIN entered
 *    on Input or Report offers Restore, which brings it back as it was. A VIN is on the list
 *    once (unique with deleted_key), so a hidden one can be entered afresh -
 *    its hidden record stays, and cannot be restored over the new one.
 *  - `staff` is the signed-in user who last entered or changed the VIN.
 *
 * A VIN is stored in capitals without the marks around it (bareVin()) and is
 * compared as every other VIN search compares one (VinDetail::codeMatch()). It
 * does not have to be in 3V_supplementary; when it is, the lists show its
 * VFAM, Refs, Make and Model. The table is made, and brought up to date, on
 * first use (ensureTable()), so the live server needs no SQL.
 */
final class IncompleteVin
{
    public const TABLE = '5_vin_process_tracking';

    /** Its name until 2026-11-19 (user): renamed to TABLE where found (ensureTable()). */
    public const FORMER_TABLE = 'tbl_5_vin_process_tracking';

    /** The processes every VIN needs, as the console names them => their column (and `<column>_date`). */
    public const PROCESSES = ['Plug' => 'plug', 'Duty' => 'duty', 'MAYT' => 'mayt'];

    /** Most VINs one Input save or one search takes. */
    public const MAX_VINS = 200;

    /** Most rows a period sends at once (Report). */
    public const MAX_LIST = 2000;

    /** Longest comments (all of them), and longest remarks, kept. */
    public const MAX_TEXT = 1000;

    private \PDO $pdo;
    private static bool $tableEnsured = false;

    public function __construct()
    {
        $this->pdo = Database::connection()->pdo;
        $this->ensureTable();
    }

    /** Makes the table when it is missing and brings an older one up to date. Checked once an hour. */
    private function ensureTable(): void
    {
        if (self::$tableEnsured) {
            return;
        }
        self::$tableEnsured = true;
        $signature = md5(self::TABLE . '|v5-soft-delete');
        if (AppState::fresh('table_check:vin-process-table', $signature, 3600)) {
            return;
        }
        try {
            // Renamed (user, 2026-11-19): a server holding the table under its
            // former name, and not yet under the new one, has it renamed - its
            // rows, ids and indexes kept. Until then TablePdo reads it under the
            // former name (FORMER_NAMES). The names go unquoted: TablePdo would
            // turn a quoted new name back into the former one.
            $have = $this->pdo->prepare(
                'SELECT LOWER(TABLE_NAME) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) IN (?, ?)'
            );
            $have->execute([strtolower(self::TABLE), self::FORMER_TABLE]);
            $found = $have->fetchAll(\PDO::FETCH_COLUMN);
            if (!in_array(strtolower(self::TABLE), $found, true) && in_array(self::FORMER_TABLE, $found, true)) {
                $this->pdo->exec('RENAME TABLE ' . self::FORMER_TABLE . ' TO ' . self::TABLE);
                if (method_exists($this->pdo, 'forgetTables')) {
                    $this->pdo->forgetTables();
                }
            }
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS `' . self::TABLE . "` (
                `id` INT(11) NOT NULL AUTO_INCREMENT,
                `vin` VARCHAR(32) NOT NULL,
                `period` VARCHAR(16) NOT NULL DEFAULT '',
                `process_type` SET('Plug','Duty','MAYT') NOT NULL DEFAULT '',
                `duty` TINYINT(1) NOT NULL DEFAULT 0,
                `plug` TINYINT(1) NOT NULL DEFAULT 0,
                `mayt` TINYINT(1) NOT NULL DEFAULT 0,
                `staff` VARCHAR(100) DEFAULT NULL,
                `plug_date` DATETIME DEFAULT NULL,
                `duty_date` DATETIME DEFAULT NULL,
                `mayt_date` DATETIME DEFAULT NULL,
                `complain` TEXT DEFAULT NULL,
                `remarks` TEXT DEFAULT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME DEFAULT NULL,
                `deleted_at` DATETIME DEFAULT NULL,
                `deleted_by` VARCHAR(100) DEFAULT NULL,
                `deleted_key` INT(11) NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_vin_process_vin_active` (`vin`, `deleted_key`),
                KEY `idx_vin_process_open` (`process_type`, `plug`, `duty`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $this->upgradeColumns();
            if (method_exists($this->pdo, 'forgetTables')) {
                $this->pdo->forgetTables();
            }
            AppState::put('table_check:vin-process-table', $signature);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
        }
    }

    /**
     * The 2026-11-19 columns on a table made before them (user: MAYT, Remarks,
     * and 1 = not done): `mayt` after `plug`, `mayt_date` after `duty_date`,
     * `remarks` after `complain`; `process_type` from ENUM('Plug','Duty','Both')
     * to the list of the processes NOT done. And `period` after `vin`
     * (2026-11-20), empty on the rows already there.
     *
     * Before then `plug` / `duty` were 1 when DONE. Each older row is turned
     * round once - plug = 1 - plug, duty = 1 - duty - so it still says what
     * it said, and its process_type is worked out from it; MAYT starts as done
     * (0) on it, as it was entered before MAYT was asked about. The turn is
     * made exactly once per row: `mayt` is first added empty (NULL), and the
     * one UPDATE that turns a row round also gives it its MAYT, so a row
     * whose MAYT is set is never turned again - not after a failure halfway,
     * not by a second request upgrading at the same moment (which also waits
     * on a lock). Each step only when it is still needed: safe to run again.
     */
    private function upgradeColumns(): void
    {
        $lock = 'atl_vin_process_upgrade';
        $this->pdo->query("SELECT GET_LOCK('{$lock}', 20)")->fetchColumn();
        try {
            $cols = $this->pdo->prepare(
                'SELECT LOWER(COLUMN_NAME), CONCAT(LOWER(COLUMN_TYPE), \'|\', IS_NULLABLE) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = ?'
            );
            $cols->execute([strtolower(self::TABLE)]);
            $have = $cols->fetchAll(\PDO::FETCH_KEY_PAIR);
            $t = '`' . self::TABLE . '`';
            if (!isset($have['mayt'])) {
                $this->pdo->exec("ALTER TABLE {$t} ADD COLUMN `mayt` TINYINT(1) NULL DEFAULT NULL AFTER `plug`");
                $have['mayt'] = 'tinyint(1)|YES';
            }
            $oldType = isset($have['process_type']) && !str_starts_with((string) $have['process_type'], 'set(');
            if ($oldType) {
                // Through text: the new values ('Plug,MAYT') are not the enum's.
                $this->pdo->exec("ALTER TABLE {$t} MODIFY `process_type` VARCHAR(32) NOT NULL DEFAULT ''");
            }
            if (str_ends_with((string) $have['mayt'], '|YES')) {
                // One statement per row: process_type from the old ticks (0 = not
                // done then) first, then the ticks turned round, then MAYT done.
                $this->pdo->exec("UPDATE {$t} SET
                    `process_type` = CONCAT_WS(',', IF(`plug` = 0, 'Plug', NULL), IF(`duty` = 0, 'Duty', NULL)),
                    `plug` = 1 - `plug`, `duty` = 1 - `duty`, `mayt` = 0
                    WHERE `mayt` IS NULL");
                $this->pdo->exec("ALTER TABLE {$t} MODIFY `mayt` TINYINT(1) NOT NULL DEFAULT 0");
            }
            if ($oldType) {
                $this->pdo->exec("ALTER TABLE {$t} MODIFY `process_type` SET('Plug','Duty','MAYT') NOT NULL DEFAULT ''");
            }
            if (!isset($have['mayt_date'])) {
                $this->pdo->exec("ALTER TABLE {$t} ADD COLUMN `mayt_date` DATETIME DEFAULT NULL AFTER `duty_date`");
            }
            if (!isset($have['remarks'])) {
                $this->pdo->exec("ALTER TABLE {$t} ADD COLUMN `remarks` TEXT DEFAULT NULL AFTER `complain`");
            }
            // The period (user, 2026-11-20): empty on the rows saved before it.
            if (!isset($have['period'])) {
                $this->pdo->exec("ALTER TABLE {$t} ADD COLUMN `period` VARCHAR(16) NOT NULL DEFAULT '' AFTER `vin`");
            }
            // Delete hides (user, 2026-11-25). The new key is made before the old one goes.
            foreach (['deleted_at' => 'DATETIME DEFAULT NULL', 'deleted_by' => 'VARCHAR(100) DEFAULT NULL', 'deleted_key' => 'INT(11) NOT NULL DEFAULT 0'] as $col => $type) {
                if (!isset($have[$col])) {
                    $this->pdo->exec("ALTER TABLE {$t} ADD COLUMN `{$col}` {$type}");
                }
            }
            $keys = $this->pdo->prepare('SELECT DISTINCT LOWER(INDEX_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND LOWER(TABLE_NAME) = ?');
            $keys->execute([strtolower(self::TABLE)]);
            $keys = $keys->fetchAll(\PDO::FETCH_COLUMN);
            if (!in_array('uq_vin_process_vin_active', $keys, true)) {
                $this->pdo->exec("ALTER TABLE {$t} ADD UNIQUE KEY `uq_vin_process_vin_active` (`vin`, `deleted_key`)");
            }
            if (in_array('uq_vin_process_vin', $keys, true)) {
                $this->pdo->exec("ALTER TABLE {$t} DROP INDEX `uq_vin_process_vin`");
            }
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('{$lock}')")->fetchColumn();
        }
    }

    /**
     * What a VIN box holds, as VinDetail::vinInput() splits it (commas,
     * semicolons, spaces): the whole VINs / chassis numbers, each once — keyed
     * by how they compare, valued as they are stored — and the rest.
     *
     * @return array{vins: array<string, string>, invalid: list<string>}
     */
    public static function parse(string $value): array
    {
        $vins = [];
        $invalid = [];
        foreach (preg_split('/[\s,;]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $t) {
            $bare = VinDetail::bareVin($t);
            if ($bare !== '' && VinDetail::isVehicleId($bare)) {
                $vin = strtoupper($bare);
                $vins[VinDetail::searchCode($vin)] ??= $vin;
            } elseif (!in_array($t, $invalid, true)) {
                $invalid[] = $t;
            }
        }
        return ['vins' => $vins, 'invalid' => $invalid];
    }

    /**
     * The processes named in $names (any case), in the console's order: Plug,
     * Duty, MAYT. Anything else is left out.
     *
     * @param mixed $names
     * @return list<string>
     */
    public static function processList(mixed $names): array
    {
        $want = [];
        foreach (is_array($names) ? $names : [] as $n) {
            $want[strtolower(trim((string) $n))] = true;
        }
        return array_values(array_filter(array_keys(self::PROCESSES), static fn (string $p): bool => isset($want[strtolower($p)])));
    }

    /**
     * The comments in a stored value, in order, their numbers taken off (as
     * the console reads them, incComments()): a line starting with the next
     * number ("2. ") starts the next comment unless it is indented; any other
     * line goes on with the comment before.
     *
     * @return list<string>
     */
    public static function commentsOf(string $text): array
    {
        $out = [];
        foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $m = null;
            $starts = !preg_match('/^\s/', $line) && preg_match('/^' . (count($out) + 1) . '[.)]\s+/', $line, $m);
            if ($starts || $out === []) {
                $out[] = trim($starts ? substr($line, strlen($m[0])) : $line);
            } else {
                $out[count($out) - 1] .= "\n" . trim($line);
            }
        }
        return array_values(array_filter($out, static fn (string $c): bool => $c !== ''));
    }

    /** A word's letters as the checks read them: lower case, an accented letter as a vowel. */
    private static function plain(string $w): string
    {
        return (string) preg_replace('/[^\x00-\x7F]/u', 'e', mb_strtolower($w));
    }

    /** Does one word look like a word? (As the console's incWordOk().) */
    private static function wordOk(string $w): bool
    {
        if (preg_match('/\d/', $w)) {
            return true;                 // a code: a VIN, a part number, a date
        }
        $n = mb_strlen($w);
        if ($n <= 3 || ($n <= 5 && $w === mb_strtoupper($w))) {
            return true;                 // a short word, or capitals: VIN, MAYT, TPMS
        }
        $low = self::plain($w);
        if (!preg_match('/[aeiouy]/', $low) || preg_match('/[^aeiouy]{6,}/', $low) || preg_match('/(.)\1\1/', $low)) {
            return false;
        }
        foreach (['qwertyuiop', 'asdfghjkl', 'zxcvbnm'] as $row) {
            if (str_contains($row, $low) || str_contains(strrev($row), $low)) {
                return false;
            }
        }
        return !($n >= 6 && count(array_unique(str_split($low))) <= 2);
    }

    /**
     * A comment must read as words (user, 2026-11-20: "kjjh",
     * "kwhwkkhjkhdkjhdsk" or "1245782035" are not correct - do not save; "I
     * added something to number 2" is fine). Null when it does; else the first
     * word that does not, or '#' when it has no word at all (numbers or marks
     * only). The rules are the console's (incWordsProblem()).
     */
    public static function wordsProblem(string $text): ?string
    {
        preg_match_all('/[\p{L}\p{N}]+/u', $text, $m);
        $hasWord = false;
        foreach ($m[0] as $w) {
            if (!self::wordOk($w)) {
                return $w;
            }
            if (!preg_match('/\d/', $w) && mb_strlen($w) >= 2 && preg_match('/[aeiouy]/', self::plain($w))) {
                $hasWord = true;
            }
        }
        return $hasWord ? null : '#';
    }

    /**
     * What is said when one of the comments in $text does not read as words,
     * or null. A comment kept exactly as one in $before (saved before this
     * check) is let be.
     *
     * @param list<string> $before
     */
    private static function commentsProblem(string $text, array $before = []): ?string
    {
        foreach (self::commentsOf($text) as $i => $c) {
            if (in_array($c, $before, true)) {
                continue;
            }
            $word = self::wordsProblem($c);
            if ($word !== null) {
                return 'Comment ' . ($i + 1) . ($word === '#'
                    ? ' has no words. Write it in words; numbers are fine with them, e.g. “Duty paper 1245782035 not received”.'
                    : ' does not read as words: “' . $word . '”. Write it in words; letters and numbers together are fine, e.g. “Waiting for the duty paper”.');
            }
        }
        return null;
    }

    /** A complaint or remarks as kept: trimmed, null when empty; false when too long. */
    private static function textOf(?string $raw): string|null|false
    {
        $c = trim((string) $raw);
        if ($c === '') {
            return null;
        }
        return mb_strlen($c) > self::MAX_TEXT ? false : $c;
    }

    /**
     * How one row's processes move from $row to $open (the processes not done
     * after the change): the SET clause for the ones that change - one
     * completed now goes to 0 (done) and is dated now; one no longer done
     * goes back to 1 (not done) and its date is cleared - and their names.
     *
     * @param array<string, mixed> $row a shape()d row
     * @param list<string> $open
     * @return array{sql: list<string>, done_now: list<string>, reopened: list<string>}
     */
    private static function moves(array $row, array $open): array
    {
        $out = ['sql' => [], 'done_now' => [], 'reopened' => []];
        foreach (self::PROCESSES as $name => $col) {
            $wasDone = !in_array($name, $row['open'], true);
            $isDone = !in_array($name, $open, true);
            if ($wasDone === $isDone) {
                continue;
            }
            // $col comes from PROCESSES, never from the request. 1 = not done, 0 = done.
            $out['sql'][] = $isDone ? "`{$col}` = 0, `{$col}_date` = NOW()" : "`{$col}` = 1, `{$col}_date` = NULL";
            $out[$isDone ? 'done_now' : 'reopened'][] = $name;
        }
        return $out;
    }

    /**
     * Input (user, 2026-11-19): each VIN once; a ticked process is one NOT done.
     *  - A VIN not on the list is added: the ticked processes not done (at
     *    least one), the others done (with no date - done before it was
     *    entered).
     *  - A VIN on the list is changed in place, never added again. With
     *    $exact - its record was on screen, its ticks shown as they stood -
     *    the ticks are its processes not done from now: one unticked is done
     *    now (dated now), one ticked that was done is not done any more (its
     *    date cleared), and the complaint is exactly the one given (empty
     *    clears it). Otherwise (several VINs at once) a ticked process becomes
     *    not done and nothing else changes; the complaint only when one is
     *    given. A VIN nothing changes on is not written (`unchanged`).
     *  - Staff becomes the user on every write.
     * Each row returned says what this save did: `done_now` and `reopened`.
     *
     * @param list<string> $notDone
     * @return array{error: ?string, added: list<array<string, mixed>>, updated: list<array<string, mixed>>,
     *               unchanged: list<array<string, mixed>>, invalid: list<string>}
     */
    public function add(string $value, array $notDone, ?string $complain, string $staff, bool $exact = false): array
    {
        $out = ['error' => null, 'added' => [], 'updated' => [], 'unchanged' => [], 'invalid' => []];
        $in = self::parse($value);
        $out['invalid'] = $in['invalid'];
        $ticked = self::processList($notDone);
        $complaint = self::textOf($complain);
        if ($in['vins'] === []) {
            $out['error'] = $in['invalid'] === []
                ? 'Enter a VIN.'
                : 'Not a whole VIN: ' . implode(', ', $in['invalid']) . ' — enter the full 17-character VIN (or a chassis number such as GE6-1024563).';
            return $out;
        }
        if ($complaint === false) {
            $out['error'] = 'The comments are longer than ' . self::MAX_TEXT . ' characters.';
            return $out;
        }
        if (count($in['vins']) > self::MAX_VINS) {
            $out['error'] = 'At most ' . self::MAX_VINS . ' VINs at a time.';
            return $out;
        }
        // The whole state of one record only: several VINs never undo anything.
        $exact = $exact && count($in['vins']) === 1;

        try {
            $this->pdo->beginTransaction();
            $onFile = $this->rowsByCodes(array_keys($in['vins']), true);
            $new = array_values(array_diff_key($in['vins'], $onFile));
            if ($new !== [] && $ticked === []) {
                $this->pdo->rollBack();
                $out['error'] = implode(', ', $new) . (count($new) === 1 ? ' is' : ' are')
                    . ' not on the list yet: tick what is not done — Plug, Duty or MAYT.';
                return $out;
            }
            // The comments read as words - those of the record saved whole kept as they were let be.
            if (is_string($complaint)) {
                $before = $exact && $onFile !== [] ? self::commentsOf((string) reset($onFile)['complain']) : [];
                $bad = self::commentsProblem($complaint, $before);
                if ($bad !== null) {
                    $this->pdo->rollBack();
                    $out['error'] = $bad;
                    return $out;
                }
            }
            $ins = $this->pdo->prepare(
                'INSERT INTO `' . self::TABLE . '` (`vin`, `process_type`, `duty`, `plug`, `mayt`, `staff`, `complain`, `created_at`)
                 VALUES (:vin, :type, :duty, :plug, :mayt, :staff, :complain, NOW())'
            );
            $did = [];   // id => [done_now, reopened]
            $addedIds = [];
            $updatedIds = [];
            $unchanged = [];
            foreach ($in['vins'] as $code => $vin) {
                $row = $onFile[$code] ?? null;
                if ($row === null) {
                    // Ticked = not done = 1; not ticked = done = 0.
                    $ins->execute([
                        'vin' => $vin, 'type' => implode(',', $ticked),
                        'plug' => in_array('Plug', $ticked, true) ? 1 : 0,
                        'duty' => in_array('Duty', $ticked, true) ? 1 : 0,
                        'mayt' => in_array('MAYT', $ticked, true) ? 1 : 0,
                        'staff' => $staff, 'complain' => $complaint,
                    ]);
                    $id = (int) $this->pdo->lastInsertId();
                    $addedIds[] = $id;
                    $did[$id] = [[], []];
                    continue;
                }
                $open = $exact ? $ticked : self::processList(array_merge($row['open'], $ticked));
                $m = self::moves($row, $open);
                $keep = $row['complain'] === '' ? null : $row['complain'];
                $newComplaint = $exact ? $complaint : ($complaint ?? $keep);
                $id = (int) $row['id'];
                $did[$id] = [$m['done_now'], $m['reopened']];
                if ($m['sql'] === [] && $newComplaint === $keep) {
                    $unchanged[] = $row;
                    continue;
                }
                $this->writeRow($id, $m['sql'], $open, ['complain' => $newComplaint, 'staff' => $staff]);
                $updatedIds[] = $id;
            }
            $this->pdo->commit();
            // With the vehicle each VIN is in Supplementary, as the lists show it.
            $all = $this->withVehicles(array_merge($this->rowsByIds($addedIds), $this->rowsByIds($updatedIds), $unchanged));
            foreach ($all as &$r) {
                [$r['done_now'], $r['reopened']] = $did[$r['id']] ?? [[], []];
            }
            unset($r);
            $n = count($addedIds);
            $k = count($updatedIds);
            $out['added'] = array_slice($all, 0, $n);
            $out['updated'] = array_slice($all, $n, $k);
            $out['unchanged'] = array_slice($all, $n + $k);
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            Debug::record(__METHOD__, $e);
            // Another session added the same VIN a moment ago (the unique key).
            $out['error'] = ($e instanceof \PDOException && (string) $e->getCode() === '23000')
                ? 'One of these VINs was just added by someone else — save again.'
                : 'The VINs could not be saved.';
        }
        return $out;
    }

    /**
     * One row written: the process moves, process_type from $open, the other
     * columns given (whitelisted names), staff, updated_at now.
     *
     * @param list<string> $moveSql from moves()
     * @param list<string> $open
     * @param array<string, ?string> $set column => value; only vin, complain, remarks, staff
     */
    private function writeRow(int $id, array $moveSql, array $open, array $set): void
    {
        $parts = $moveSql;
        $params = ['id' => $id, 'type' => implode(',', self::processList($open))];
        $parts[] = '`process_type` = :type';
        foreach (['vin', 'complain', 'remarks', 'staff'] as $col) {
            if (array_key_exists($col, $set)) {
                $parts[] = "`{$col}` = :{$col}";
                $params[$col] = $set[$col];
            }
        }
        $parts[] = '`updated_at` = NOW()';
        $this->pdo->prepare('UPDATE `' . self::TABLE . '` SET ' . implode(', ', $parts) . ' WHERE `id` = :id')->execute($params);
    }

    /**
     * Report's Edit (user, 2026-11-19): one row by id - its VIN, the processes
     * not done (the whole list: one left out is done now, one added is not
     * done any more), the complaint and the remarks, each exactly as given
     * (empty clears). $stamp is the row's updated_at (or created_at) as the
     * screen last saw it: when someone has changed the row since, nothing is
     * written and the row as it is now comes back (`conflict`). A VIN changed
     * to one already on the list is refused.
     *
     * @param list<string> $notDone
     * @return array{error: ?string, row: ?array<string, mixed>, before: ?array<string, mixed>, changed: bool,
     *               conflict: bool, gone: bool, done_now: list<string>, reopened: list<string>}
     */
    public function update(int $id, string $vin, array $notDone, ?string $complain, ?string $remarks, string $staff, ?string $stamp): array
    {
        $out = ['error' => null, 'row' => null, 'before' => null, 'changed' => false, 'conflict' => false, 'gone' => false, 'done_now' => [], 'reopened' => []];
        $in = self::parse($vin);
        $complaint = self::textOf($complain);
        $remark = self::textOf($remarks);
        if (count($in['vins']) !== 1 || $in['invalid'] !== []) {
            $out['error'] = 'Enter one whole VIN (the full 17 characters, or a chassis number such as GE6-1024563).';
            return $out;
        }
        if ($complaint === false || $remark === false) {
            $out['error'] = ($complaint === false ? 'The comments are' : 'The remarks are') . ' longer than ' . self::MAX_TEXT . ' characters.';
            return $out;
        }
        $code = (string) array_key_first($in['vins']);
        $newVin = $in['vins'][$code];
        $open = self::processList($notDone);

        try {
            $this->pdo->beginTransaction();
            $row = $this->rowById($id, true);
            if ($row === null) {
                $this->pdo->rollBack();
                $out['gone'] = true;
                $out['error'] = 'This VIN is no longer on the list — someone has deleted it.';
                return $out;
            }
            if ($stamp !== null && $stamp !== ($row['updated_at'] !== '' ? $row['updated_at'] : $row['created_at'])) {
                $this->pdo->rollBack();
                $out['conflict'] = true;
                $out['row'] = $this->withVehicles([$row])[0];
                $out['error'] = $row['vin'] . ' was changed by ' . ($row['staff'] !== '' ? $row['staff'] : 'someone else')
                    . ' a moment ago. Its row now shows that change — make yours again.';
                return $out;
            }
            $vinChanged = VinDetail::searchCode(VinDetail::bareVin($row['vin'])) !== $code;
            if ($vinChanged) {
                $other = $this->rowsByCodes([$code], true)[$code] ?? null;
                if ($other !== null && $other['id'] !== $id) {
                    $this->pdo->rollBack();
                    $out['error'] = $other['vin'] . ' is already on the list (its own row). Edit that row instead.';
                    return $out;
                }
            }
            $out['before'] = $row;
            $m = self::moves($row, $open);
            $set = [];
            if ($vinChanged || $newVin !== $row['vin']) {
                $set['vin'] = $newVin;
            }
            if ($complaint !== ($row['complain'] === '' ? null : $row['complain'])) {
                $bad = $complaint === null ? null : self::commentsProblem($complaint, self::commentsOf($row['complain']));
                if ($bad !== null) {
                    $this->pdo->rollBack();
                    $out['error'] = $bad;
                    return $out;
                }
                $set['complain'] = $complaint;
            }
            if ($remark !== ($row['remarks'] === '' ? null : $row['remarks'])) {
                $set['remarks'] = $remark;
            }
            if ($m['sql'] === [] && $set === []) {
                $this->pdo->rollBack();
                $out['row'] = $this->withVehicles([$row])[0];
                return $out;
            }
            $set['staff'] = $staff;
            $this->writeRow($id, $m['sql'], $open, $set);
            $this->pdo->commit();
            $out['changed'] = true;
            $out['done_now'] = $m['done_now'];
            $out['reopened'] = $m['reopened'];
            $out['row'] = $this->withVehicles($this->rowsByIds([$id]))[0] ?? null;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            Debug::record(__METHOD__, $e);
            $out['error'] = ($e instanceof \PDOException && (string) $e->getCode() === '23000')
                ? $newVin . ' is already on the list (its own row). Edit that row instead.'
                : 'The change could not be saved.';
        }
        return $out;
    }

    /**
     * Delete (user, 2026-11-25: "it should not be permanently removed ...
     * marked as hidden"): one row by id, hidden from every search and list.
     * The row as it was comes back (for the activity log). `gone`: it is
     * hidden already.
     *
     * @return array{error: ?string, row: ?array<string, mixed>, gone: bool}
     */
    public function delete(int $id, string $by): array
    {
        $out = ['error' => null, 'row' => null, 'gone' => false];
        try {
            $this->pdo->beginTransaction();
            $row = $this->rowById($id, true);
            if ($row === null) {
                $this->pdo->rollBack();
                $out['gone'] = true;
                return $out;
            }
            $this->pdo->prepare('UPDATE `' . self::TABLE . '` SET `deleted_key` = `id`, `deleted_at` = NOW(), `deleted_by` = ? WHERE `id` = ?')
                ->execute([mb_substr($by, 0, 100), $id]);
            $this->pdo->commit();
            $out['row'] = $row;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            Debug::record(__METHOD__, $e);
            $out['error'] = 'The VIN could not be deleted.';
        }
        return $out;
    }

    /**
     * Restore: a hidden row back on the list, as it was. Refused when its VIN
     * has been entered afresh since. `gone`: it is not hidden any more.
     *
     * @return array{error: ?string, row: ?array<string, mixed>, was: ?array<string, mixed>, gone: bool}
     */
    public function restore(int $id): array
    {
        $out = ['error' => null, 'row' => null, 'was' => null, 'gone' => false];
        try {
            $this->pdo->beginTransaction();
            $stmt = $this->pdo->prepare('SELECT * FROM `' . self::TABLE . '` WHERE `id` = ? AND `deleted_key` <> 0 FOR UPDATE');
            $stmt->execute([$id]);
            $r = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!$r) {
                $this->pdo->rollBack();
                $out['gone'] = true;
                return $out;
            }
            $code = VinDetail::searchCode(VinDetail::bareVin((string) $r['vin']));
            if ($this->rowsByCodes([$code], true) !== []) {
                $this->pdo->rollBack();
                $out['error'] = $r['vin'] . ' is on the list again already (its own record): delete that one first, then restore this one.';
                return $out;
            }
            $this->pdo->prepare('UPDATE `' . self::TABLE . '` SET `deleted_key` = 0, `deleted_at` = NULL, `deleted_by` = NULL WHERE `id` = ?')->execute([$id]);
            $this->pdo->commit();
            $out['was'] = ['deleted_at' => (string) $r['deleted_at'], 'deleted_by' => (string) $r['deleted_by']];
            $out['row'] = $this->withVehicles($this->rowsByIds([$id]))[0] ?? null;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            Debug::record(__METHOD__, $e);
            $out['error'] = 'The VIN could not be restored.';
        }
        return $out;
    }

    /**
     * The last hidden record of each of these VINs (compare codes), for Restore.
     *
     * @param list<string> $codes
     * @return list<array{id: int, vin: string, deleted_at: string, deleted_by: string}>
     */
    private function hidden(array $codes): array
    {
        if ($codes === []) {
            return [];
        }
        [$sql, $params] = VinDetail::exactVinsSql('vin', array_map('strval', $codes));
        $stmt = $this->pdo->prepare('SELECT `id`, `vin`, `deleted_at`, `deleted_by` FROM `' . self::TABLE . '` WHERE `deleted_key` <> 0 AND ' . $sql . ' ORDER BY `deleted_at` DESC, `id` DESC');
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[VinDetail::searchCode(VinDetail::bareVin((string) $r['vin']))] ??= [
                'id' => (int) $r['id'], 'vin' => (string) $r['vin'], 'deleted_at' => (string) $r['deleted_at'], 'deleted_by' => (string) $r['deleted_by'],
            ];
        }
        return array_values($out);
    }

    /**
     * @return array{0: list<string>, 1: list<string>} the conditions for a date column between two days, and their parameters
     */
    private static function daysSql(string $col, string $from, string $to): array
    {
        $where = [];
        $params = [];
        if ($from !== '') {
            $where[] = "`{$col}` >= ?";
            $params[] = $from . ' 00:00:00';
        }
        if ($to !== '') {
            $where[] = "`{$col}` <= ?";
            $params[] = $to . ' 23:59:59';
        }
        return [$where, $params];
    }

    /**
     * Search: the list's rows for these VINs (exact, as every VIN search), each
     * with its 3V_supplementary vehicle, plus the VINs not on the list and the
     * values that are not a VIN. $from / $to (YYYY-MM-DD, either may be empty):
     * only the ones saved in those days; `outside` is the others of them.
     * `deleted`: of the ones not on the list, the last hidden record of each.
     *
     * @return array{error: ?string, rows: list<array<string, mixed>>, notFound: list<string>, invalid: list<string>, outside: list<array{vin: string, saved: string}>, deleted: list<array<string, mixed>>, more: bool}
     */
    public function search(string $value, string $from = '', string $to = ''): array
    {
        $in = self::parse($value);
        $out = ['error' => self::daysProblem($from, $to), 'rows' => [], 'notFound' => [], 'invalid' => $in['invalid'], 'outside' => [], 'deleted' => [], 'more' => false];
        if ($out['error'] !== null) {
            return $out;
        }
        if ($in['vins'] === []) {
            $out['error'] = $in['invalid'] === [] ? 'Enter a VIN.' : 'Not a whole VIN: ' . implode(', ', $in['invalid']) . '.';
            return $out;
        }
        if (count($in['vins']) > self::MAX_VINS) {
            $out['error'] = 'At most ' . self::MAX_VINS . ' VINs at a time.';
            return $out;
        }
        try {
            $byCode = $this->rowsByCodes(array_keys($in['vins']), false);
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            $out['error'] = 'The VINs could not be read.';
            return $out;
        }
        foreach ($in['vins'] as $code => $vin) {
            if (isset($byCode[$code])) {
                $day = substr((string) $byCode[$code]['created_at'], 0, 10);
                if (($from !== '' && $day < $from) || ($to !== '' && $day > $to)) {
                    $out['outside'][] = ['vin' => $byCode[$code]['vin'], 'saved' => $day];
                } else {
                    $out['rows'][] = $byCode[$code];
                }
            } else {
                $out['notFound'][] = $vin;
            }
        }
        try {
            $out['deleted'] = $this->hidden(array_keys(array_intersect($in['vins'], $out['notFound'])));
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
        }
        $out['rows'] = $this->withVehicles($out['rows']);
        return $out;
    }

    /** What is wrong with a From / To in days (either may be empty), or null. */
    private static function daysProblem(string $from, string $to): ?string
    {
        foreach (['From' => $from, 'To' => $to] as $name => $day) {
            if ($day !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1]))) {
                return "The period's {$name} is not a date.";
            }
        }
        return $from !== '' && $to !== '' && $from > $to ? "The period's From is after its To." : null;
    }

    /**
     * Report by period (user, 2026-11-25): every VIN saved from $from to $to
     * (YYYY-MM-DD, both days counted; either may be empty, both: all time), the
     * last saved first - MAX_LIST at most, with how many there are in all.
     *
     * @return array{error: ?string, rows: list<array<string, mixed>>, total: int, more: bool}
     */
    public function saved(string $from, string $to): array
    {
        $out = ['error' => self::daysProblem($from, $to), 'rows' => [], 'total' => 0, 'more' => false];
        if ($out['error'] !== null) {
            return $out;
        }
        try {
            [$where, $params] = self::daysSql('created_at', $from, $to);
            $where[] = '`deleted_key` = 0';
            $sql = ' FROM `' . self::TABLE . '` WHERE ' . implode(' AND ', $where);
            $stmt = $this->pdo->prepare('SELECT COUNT(*)' . $sql);
            $stmt->execute($params);
            $out['total'] = (int) $stmt->fetchColumn();
            $stmt = $this->pdo->prepare('SELECT *' . $sql . ' ORDER BY `created_at` DESC, `id` DESC LIMIT ' . self::MAX_LIST);
            $stmt->execute($params);
            $rows = array_map([self::class, 'shape'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            $out['error'] = 'The list could not be read.';
            return $out;
        }
        $out['more'] = $out['total'] > count($rows);
        $out['rows'] = $this->withVehicles($rows);
        return $out;
    }

    /**
     * The list's rows for these compare codes, keyed by code.
     *
     * @param list<string> $codes
     * @return array<string, array<string, mixed>>
     */
    private function rowsByCodes(array $codes, bool $lock): array
    {
        if ($codes === []) {
            return [];
        }
        [$sql, $params] = VinDetail::exactVinsSql('vin', $codes);
        $stmt = $this->pdo->prepare(
            'SELECT * FROM `' . self::TABLE . '` WHERE `deleted_key` = 0 AND ' . $sql . ' ORDER BY `id`' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $out[VinDetail::searchCode(VinDetail::bareVin((string) $r['vin']))] ??= self::shape($r);
        }
        return $out;
    }

    /** A row on the list; a hidden one is not. @return array<string, mixed>|null */
    private function rowById(int $id, bool $lock): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM `' . self::TABLE . '` WHERE `id` = ? AND `deleted_key` = 0' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$id]);
        $r = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $r ? self::shape($r) : null;
    }

    /**
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    private function rowsByIds(array $ids): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0));
        if ($ids === []) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT * FROM `' . self::TABLE . '` WHERE `id` IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY `id`'
        );
        $stmt->execute($ids);
        return array_map([self::class, 'shape'], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * A row as the console reads it: its columns - `plug` / `duty` / `mayt` as
     * stored, 1 not done, 0 done - `open`, the processes not done in order, and
     * `complete`.
     *
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private static function shape(array $r): array
    {
        $out = [
            'id' => (int) $r['id'],
            'vin' => (string) $r['vin'],
            'period' => (string) ($r['period'] ?? ''),
            'process_type' => (string) ($r['process_type'] ?? ''),
        ];
        $open = [];
        foreach (self::PROCESSES as $name => $col) {
            $notDone = (int) ($r[$col] ?? 0) === 1;
            $out[$col] = $notDone ? 1 : 0;
            $out[$col . '_date'] = (string) ($r[$col . '_date'] ?? '');
            if ($notDone) {
                $open[] = $name;
            }
        }
        return $out + [
            'staff' => (string) ($r['staff'] ?? ''),
            'complain' => (string) ($r['complain'] ?? ''),
            'remarks' => (string) ($r['remarks'] ?? ''),
            'created_at' => (string) ($r['created_at'] ?? ''),
            'updated_at' => (string) ($r['updated_at'] ?? ''),
            'deleted_at' => (string) ($r['deleted_at'] ?? ''),
            'deleted_by' => (string) ($r['deleted_by'] ?? ''),
            'open' => $open,
            'complete' => $open === [],
        ];
    }

    /**
     * Each row with what 3V_supplementary holds for its VIN: `vehicle` is
     * null when it holds nothing, else its VFAMs, Refs, Makes and Models, each
     * once. One query per 30 VINs.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function withVehicles(array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }
        $codes = array_values(array_unique(array_map(
            static fn (array $r): string => VinDetail::searchCode(VinDetail::bareVin((string) $r['vin'])), $rows
        )));
        $byCode = [];
        try {
            // Every record of up to 200 VINs at once (supplementaryByVins() caps its answer).
            $finder = new VinDetail();
            foreach (array_chunk($codes, 30) as $chunk) {
                foreach ($finder->supplementaryByVins($chunk) as $s) {
                    $code = VinDetail::searchCode(VinDetail::bareVin((string) ($s['vin'] ?? '')));
                    foreach (['vfam' => 'vfams', 'vfamref' => 'refs', 'make' => 'makes', 'model' => 'models'] as $col => $key) {
                        $v = trim((string) ($s[$col] ?? ''));
                        if ($v !== '' && !in_array($v, $byCode[$code][$key] ?? [], true)) {
                            $byCode[$code][$key][] = $v;
                        }
                    }
                    $byCode[$code]['records'] = ($byCode[$code]['records'] ?? 0) + 1;
                }
            }
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
        }
        foreach ($rows as &$r) {
            $v = $byCode[VinDetail::searchCode(VinDetail::bareVin((string) $r['vin']))] ?? null;
            if ($v !== null) {
                $v += ['vfams' => [], 'refs' => [], 'makes' => [], 'models' => []];
                sort($v['refs']);
            }
            $r['vehicle'] = $v;
        }
        unset($r);
        return $rows;
    }
}
