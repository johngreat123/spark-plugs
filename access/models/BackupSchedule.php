<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Database.php';
require_once __DIR__ . '/BackupJob.php';
require_once __DIR__ . '/InterfaceCrypt.php';
require_once __DIR__ . '/InterfaceBackup.php';
require_once __DIR__ . '/ActivityLog.php';
require_once __DIR__ . '/../../core/EventBroadcaster.php';

/**
 * Backup schedules: "every <interval>, back up as <format>, keep the last N".
 *
 * Storage — `5_priv_backup_schedules` (made here on first use):
 *   interval_key  one of INTERVALS: 30min, 1day, 1week, 1month, 3months, 6months.
 *                 A fixed list, not cron syntax: "every 3 months from 15 Jan"
 *                 has no cron form, and a list cannot hold a typo.
 *   anchor_at     when the first backup runs; every run after it is
 *                 anchor + k × interval, so the times never drift (a run that
 *                 took 10 minutes does not push the next one 10 minutes on).
 *   next_run_at   the next of those times, worked out when the schedule is
 *                 saved and again as each run starts (nextAfter()).
 *   keep_last     how many of this schedule's backups to keep (0: all).
 *   pass_enc      the password of its ZIPs (2026-12-09), encrypted with
 *                 InterfaceCrypt; never sent back to the browser.
 *
 * Runner — access/cron/backup-runner.php, which the server's cron starts
 * every 5 minutes. It takes a database lock (two runners never overlap),
 * runs each schedule whose next_run_at has come, moves next_run_at on first
 * (a run that fails or dies is not repeated every 5 minutes), and removes
 * the oldest files past keep_last. A server that was off for a while runs a
 * missed schedule once, then carries on from the next time due.
 *
 * Times are the PHP server's local time, worked out and compared here only
 * (never against the database's NOW()), so the two clocks cannot disagree.
 */
final class BackupSchedule
{
    public const TABLE = '5_priv_backup_schedules';

    /** key => [label, unit, how many] */
    public const INTERVALS = [
        '5min'    => ['Every 5 minutes', 'minute', 5],
        '30min'   => ['Every 30 minutes', 'minute', 30],
        '1day'    => ['Every day', 'day', 1],
        '1week'   => ['Every week', 'day', 7],
        '1month'  => ['Every month', 'month', 1],
        '3months' => ['Every 3 months', 'month', 3],
        '6months' => ['Every 6 months', 'month', 6],
    ];

    private static bool $ready = false;

    private static function pdo(): PDO
    {
        return Database::connection()->pdo;
    }

    public static function ensureTable(): void
    {
        if (self::$ready) {
            return;
        }
        self::pdo()->exec('CREATE TABLE IF NOT EXISTS `' . self::TABLE . "` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(80) NOT NULL DEFAULT '',
            `interval_key` VARCHAR(16) NOT NULL,
            `format` VARCHAR(8) NOT NULL DEFAULT 'sql',
            `anchor_at` DATETIME NOT NULL,
            `next_run_at` DATETIME NOT NULL,
            `keep_last` INT NOT NULL DEFAULT 10,
            `enabled` TINYINT(1) NOT NULL DEFAULT 1,
            `running_since` DATETIME NULL,
            `last_run_at` DATETIME NULL,
            `last_status` VARCHAR(16) NULL,
            `last_message` VARCHAR(255) NULL,
            `last_files` VARCHAR(255) NULL,
            `pass_enc` TEXT NULL,
            `created_by` VARCHAR(64) NOT NULL DEFAULT '',
            `created_at` DATETIME NULL,
            `updated_at` DATETIME NULL,
            PRIMARY KEY (`id`),
            KEY `idx_backup_due` (`enabled`, `next_run_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // Tables made before the ZIP password: the column added once.
        $has = self::pdo()->query("SHOW COLUMNS FROM `" . self::TABLE . "` LIKE 'pass_enc'")->fetch();
        if ($has === false) {
            self::pdo()->exec('ALTER TABLE `' . self::TABLE . '` ADD COLUMN `pass_enc` TEXT NULL');
        }
        self::$ready = true;
    }

    // ------------------------------------------------------------ times

    /**
     * The first run time after $now: $anchor itself while it is still
     * ahead, else anchor + k × interval for the smallest k past $now.
     * Months are calendar months, the day kept where the month has it and
     * else its last day (anchor 31 Jan: 28/29 Feb, 31 Mar, 30 Apr, ...).
     */
    public static function nextAfter(DateTimeImmutable $anchor, string $key, DateTimeImmutable $now): DateTimeImmutable
    {
        if (!isset(self::INTERVALS[$key])) {
            throw new InvalidArgumentException('Unknown interval.');
        }
        if ($anchor > $now) {
            return $anchor;
        }
        [, $unit, $n] = self::INTERVALS[$key];

        if ($unit === 'minute') {
            $step = $n * 60;
            $k = intdiv($now->getTimestamp() - $anchor->getTimestamp(), $step) + 1;
            return $anchor->setTimestamp($anchor->getTimestamp() + $k * $step);
        }
        if ($unit === 'day') {
            // Calendar days, so a daily 02:00 stays 02:00 across a clock change.
            $k = intdiv((int) $anchor->diff($now)->days, $n) * $n;
            $next = $anchor->modify('+' . $k . ' days');
            while ($next <= $now) {
                $k += $n;
                $next = $anchor->modify('+' . $k . ' days');
            }
            return $next;
        }
        $months = ((int) $now->format('Y') - (int) $anchor->format('Y')) * 12 + (int) $now->format('n') - (int) $anchor->format('n');
        $k = max(0, intdiv($months, $n) * $n);
        $next = self::addMonths($anchor, $k);
        while ($next <= $now) {
            $k += $n;
            $next = self::addMonths($anchor, $k);
        }
        return $next;
    }

    /** $d plus $months calendar months, the day cut to the month's last when it has fewer. */
    public static function addMonths(DateTimeImmutable $d, int $months): DateTimeImmutable
    {
        $total = (int) $d->format('Y') * 12 + (int) $d->format('n') - 1 + $months;
        $y = intdiv($total, 12);
        $m = $total % 12 + 1;
        $day = min((int) $d->format('j'), (int) (new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m)))->format('t'));
        return $d->setDate($y, $m, $day);
    }

    // ------------------------------------------------------------ records

    /** @return array<int, array<string, mixed>> */
    public static function all(): array
    {
        self::ensureTable();
        $rows = self::pdo()->query('SELECT * FROM `' . self::TABLE . '` ORDER BY `id`')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['interval_label'] = self::INTERVALS[$r['interval_key']][0] ?? $r['interval_key'];
            $r['enabled'] = (bool) (int) $r['enabled'];
            $r['keep_last'] = (int) $r['keep_last'];
            $r['has_password'] = !empty($r['pass_enc']);
            unset($r['pass_enc']);
        }
        unset($r);
        return $rows;
    }

    /** @return array<string, mixed>|null */
    public static function find(int $id): ?array
    {
        self::ensureTable();
        $stmt = self::pdo()->prepare('SELECT * FROM `' . self::TABLE . '` WHERE `id` = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * A schedule made or changed. start_at: when its first backup runs
     * ("2026-11-08T02:00" or "2026-11-08 02:00"); a time already past is the
     * pattern's start, and the next run is the first time due after now.
     *
     * @param array<string, mixed> $in
     * @return array{ok: bool, error?: string, id?: int}
     */
    public static function save(array $in, string $by): array
    {
        self::ensureTable();
        $id = (int) ($in['id'] ?? 0);
        $key = (string) ($in['interval_key'] ?? '');
        $format = (string) ($in['format'] ?? 'sql');
        $keep = (int) ($in['keep_last'] ?? 10);
        $name = trim((string) ($in['name'] ?? ''));
        $enabled = !empty($in['enabled']);
        if (!isset(self::INTERVALS[$key])) {
            return ['ok' => false, 'error' => 'Choose how often the backup runs.'];
        }
        if (!in_array($format, BackupJob::FORMATS, true)) {
            return ['ok' => false, 'error' => 'Choose what to back up: SQL, Excel or both.'];
        }
        if ($keep < 0 || $keep > 1000) {
            return ['ok' => false, 'error' => 'Keep the last 0 to 1000 backups (0 keeps all).'];
        }
        $start = str_replace('T', ' ', trim((string) ($in['start_at'] ?? '')));
        $anchor = DateTimeImmutable::createFromFormat('!Y-m-d H:i', substr($start, 0, 16));
        if ($anchor === false) {
            return ['ok' => false, 'error' => 'Give the date and time of the first backup.'];
        }
        // The ZIP password: needed for a new schedule (and one that has none);
        // left blank when editing, the one kept stays.
        $password = (string) ($in['password'] ?? '');
        $old = $id > 0 ? self::find($id) : null;
        $passEnc = null;
        if ($password !== '' || $old === null || empty($old['pass_enc'])) {
            $problem = InterfaceBackup::passwordProblem($password, (string) ($in['password_confirm'] ?? ''));
            if ($problem !== null) {
                return ['ok' => false, 'error' => $problem];
            }
            if (!InterfaceCrypt::ready()) {
                return ['ok' => false, 'error' => 'Set APP_ENC_KEY (or IFACE_ENC_KEY) in core/.env so the password can be kept encrypted.'];
            }
            $passEnc = InterfaceCrypt::encrypt($password);
        }
        if ($name === '') {
            $name = self::INTERVALS[$key][0] . ' — ' . strtoupper($format === 'both' ? 'SQL + Excel' : ($format === 'xlsx' ? 'Excel' : 'SQL'));
        }
        $next = self::nextAfter($anchor, $key, new DateTimeImmutable());
        $f = 'Y-m-d H:i:s';
        $pdo = self::pdo();
        if ($id > 0) {
            if ($old === null) {
                return ['ok' => false, 'error' => 'That schedule no longer exists.'];
            }
            $pdo->prepare('UPDATE `' . self::TABLE . '` SET `name` = ?, `interval_key` = ?, `format` = ?, `anchor_at` = ?, `next_run_at` = ?,
                `keep_last` = ?, `enabled` = ?, `updated_at` = ?, `pass_enc` = COALESCE(?, `pass_enc`) WHERE `id` = ?')
                ->execute([mb_substr($name, 0, 80), $key, $format, $anchor->format($f), $next->format($f), $keep, $enabled ? 1 : 0, date($f), $passEnc, $id]);
            self::writeNextDue();
            return ['ok' => true, 'id' => $id];
        }
        $pdo->prepare('INSERT INTO `' . self::TABLE . '` (`name`, `interval_key`, `format`, `anchor_at`, `next_run_at`, `keep_last`, `enabled`, `created_by`, `created_at`, `updated_at`, `pass_enc`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([mb_substr($name, 0, 80), $key, $format, $anchor->format($f), $next->format($f), $keep, $enabled ? 1 : 0, $by, date($f), date($f), $passEnc]);
        $newId = (int) $pdo->lastInsertId();
        self::writeNextDue();
        return ['ok' => true, 'id' => $newId];
    }

    public static function setEnabled(int $id, bool $on): bool
    {
        $row = self::find($id);
        if ($row === null) {
            return false;
        }
        // Switched back on: the next run is the next time due from now, not
        // every run missed while it was off.
        $next = self::nextAfter(new DateTimeImmutable((string) $row['anchor_at']), (string) $row['interval_key'], new DateTimeImmutable());
        self::pdo()->prepare('UPDATE `' . self::TABLE . '` SET `enabled` = ?, `next_run_at` = ?, `updated_at` = ? WHERE `id` = ?')
            ->execute([$on ? 1 : 0, $next->format('Y-m-d H:i:s'), date('Y-m-d H:i:s'), $id]);
        self::writeNextDue();
        return true;
    }

    public static function delete(int $id): bool
    {
        self::ensureTable();
        $stmt = self::pdo()->prepare('DELETE FROM `' . self::TABLE . '` WHERE `id` = ?');
        $stmt->execute([$id]);
        $gone = $stmt->rowCount() > 0;
        self::writeNextDue();
        return $gone;
    }

    // ------------------------------------------------------------ the runner

    /**
     * The queue (2026-12-09): one backup at a time, worked in slices.
     *
     * A due schedule's backup is started (BackupJob::start) and recorded in
     * storage/backups/.queue.json; every slice carries it on for a few
     * seconds (BackupJob::step) until its ZIP is written. Slices come from
     * two places, both behind the same database lock:
     *   - the cron (runDue), every 5 minutes, which works to the end;
     *   - BackupTrigger, after a user's save has been answered, a few
     *     seconds at a time, so the user never waits for it.
     * Files only: no table of its own.
     */
    private static function queueFile(): string
    {
        return BackupJob::backupDir() . '/.queue.json';
    }

    /** @return array<string, mixed>|null the job in hand */
    public static function queued(): ?array
    {
        $raw = @file_get_contents(self::queueFile());
        $q = $raw !== false ? json_decode($raw, true) : null;
        return is_array($q) && isset($q['schedule'], $q['job']) ? $q : null;
    }

    private static function clearQueue(): void
    {
        @unlink(self::queueFile());
    }

    /**
     * storage/backups/.next-due: when anything is next due (a Unix time), so
     * the check after each save is one small file read, not a query. 0 when
     * a backup is in the queue; no file means "work it out".
     */
    public static function nextDueFile(): string
    {
        return BackupJob::backupDir() . '/.next-due';
    }

    public static function writeNextDue(): void
    {
        try {
            $due = PHP_INT_MAX;
            if (self::queued() !== null) {
                $due = 0;
            } else {
                foreach (self::all() as $s) {
                    if ($s['enabled']) {
                        $due = min($due, (int) strtotime((string) $s['next_run_at']));
                    }
                }
            }
            @file_put_contents(self::nextDueFile(), (string) $due, LOCK_EX);
        } catch (Throwable $e) {
            @unlink(self::nextDueFile());
        }
    }

    /** True when a backup may be due (cheap: one small file). */
    public static function maybeDue(): bool
    {
        $raw = @file_get_contents(self::nextDueFile());
        if ($raw === false || !ctype_digit(trim($raw))) {
            return true;
        }
        return (int) trim($raw) <= time();
    }

    public static function lock(): bool
    {
        return (int) self::pdo()->query("SELECT GET_LOCK('atl_backup_scheduler', 0)")->fetchColumn() === 1;
    }

    public static function unlock(): void
    {
        self::pdo()->query("SELECT RELEASE_LOCK('atl_backup_scheduler')");
    }

    /**
     * Runs every schedule that is due, each to the end (the cron). Returns
     * how many ran. $log is called with each line as it happens.
     *
     * @param callable(string): void $log
     */
    public static function runDue(callable $log): int
    {
        self::ensureTable();
        // One runner at a time, on any number of servers sharing the database.
        if (!self::lock()) {
            $log('Another backup runner is working; this one stops.');
            return 0;
        }
        self::heartbeat('checking');
        $ran = 0;
        $until = time() + 50 * 60;
        try {
            while (time() < $until) {
                $r = self::pumpOnce(30.0, $log);
                if ($r === 'idle') {
                    break;
                }
                if ($r === 'done') {
                    $ran++;
                }
            }
        } finally {
            self::writeNextDue();
            self::heartbeat('idle');
            self::unlock();
        }
        return $ran;
    }

    /**
     * One slice: carries the queued backup on for about $budget seconds, or
     * starts the next due one. The caller holds the lock.
     * Returns idle (nothing to do), working (more to come) or done (a run ended).
     *
     * @param callable(string): void|null $log
     */
    public static function pumpOnce(float $budget, ?callable $log = null): string
    {
        $log = $log ?? static function (string $l): void {};
        self::ensureTable();
        $q = self::queued();
        if ($q === null) {
            $s = self::firstDue();
            if ($s === null) {
                return 'idle';
            }
            $q = self::begin($s, $log);
            if ($q === null) {
                return 'done';
            }
        }
        $s = self::find((int) $q['schedule']);
        if ($s === null) {
            BackupJob::cancel((string) $q['job']);
            self::clearQueue();
            return 'done';
        }
        try {
            $state = BackupJob::step((string) $q['job'], $budget);
        } catch (Throwable $e) {
            BackupJob::cancel((string) $q['job']);
            self::clearQueue();
            self::endRun($s, 'failed', mb_substr($e->getMessage(), 0, 250), [], $log);
            return 'done';
        }
        if ($state['phase'] !== 'done') {
            return 'working';
        }
        self::clearQueue();
        $removed = self::prune((int) $s['id'], (int) $s['keep_last']);
        $message = sprintf('%d tables, %d rows in %.0fs.', count($state['tables']), array_sum(array_column($state['tables'], 'done')), microtime(true) - (float) $state['started_ts'])
            . ($removed ? " {$removed} old file" . ($removed === 1 ? '' : 's') . ' removed.' : '');
        self::endRun($s, 'ok', $message, $state['files'], $log);
        return 'done';
    }

    /** The enabled schedule due longest ago, or null. @return array<string, mixed>|null */
    private static function firstDue(): ?array
    {
        $best = null;
        $now = time();
        foreach (self::all() as $s) {
            $at = (int) strtotime((string) $s['next_run_at']);
            if ($s['enabled'] && $at <= $now && ($best === null || $at < (int) strtotime((string) $best['next_run_at']))) {
                $best = $s;
            }
        }
        return $best;
    }

    /**
     * Starts a due schedule's backup and puts it in the queue. Its next time
     * is moved on first, so a run that fails is not tried again at once.
     *
     * @param array<string, mixed> $s
     * @param callable(string): void $log
     * @return array<string, mixed>|null the queue entry, or null if it could not start
     */
    private static function begin(array $s, callable $log): ?array
    {
        $id = (int) $s['id'];
        $next = self::nextAfter(new DateTimeImmutable((string) $s['anchor_at']), (string) $s['interval_key'], new DateTimeImmutable());
        self::pdo()->prepare('UPDATE `' . self::TABLE . '` SET `next_run_at` = ?, `running_since` = ? WHERE `id` = ?')
            ->execute([$next->format('Y-m-d H:i:s'), date('Y-m-d H:i:s'), $id]);
        $log("Schedule #{$id} ({$s['name']}): backing up as {$s['format']}...");
        try {
            $password = InterfaceCrypt::decrypt((string) (self::find($id)['pass_enc'] ?? ''));
            if ($password === null || $password === '') {
                throw new RuntimeException('This schedule has no backup password: edit it and set one.');
            }
            $state = BackupJob::start((string) $s['format'], 'schedule "' . $s['name'] . '"', 'auto' . $id, $password);
        } catch (Throwable $e) {
            self::endRun($s, 'failed', mb_substr($e->getMessage(), 0, 250), [], $log);
            return null;
        }
        $q = ['schedule' => $id, 'job' => $state['id'], 'started_at' => date('Y-m-d H:i:s')];
        @file_put_contents(self::queueFile(), json_encode($q), LOCK_EX);
        return $q;
    }

    /**
     * @param array<string, mixed> $s
     * @param array<int, string> $files
     * @param callable(string): void $log
     */
    private static function endRun(array $s, string $status, string $message, array $files, callable $log): void
    {
        self::pdo()->prepare('UPDATE `' . self::TABLE . '` SET `running_since` = NULL, `last_run_at` = ?, `last_status` = ?, `last_message` = ?, `last_files` = ? WHERE `id` = ?')
            ->execute([date('Y-m-d H:i:s'), $status, $message, mb_substr(implode(', ', $files), 0, 255), (int) $s['id']]);
        $log("  {$status}: {$message} " . implode(', ', $files));
        self::announce($s, $status, $message, $files);
    }

    /** The backup in the queue and how far it is, for Monitoring. @return array<string, mixed>|null */
    public static function queueStatus(): ?array
    {
        $q = self::queued();
        if ($q === null) {
            return null;
        }
        $s = self::find((int) $q['schedule']);
        $p = BackupJob::peek((string) $q['job']);
        return [
            'schedule'   => $s['name'] ?? ('#' . $q['schedule']),
            'started_at' => $q['started_at'] ?? null,
            'percent'    => $p['percent'] ?? null,
            'table'      => $p['table'] ?? null,
        ];
    }

    /**
     * Removes this schedule's oldest files past $keep (per file type), named
     * <database>_<date>_<time>_auto<id>.sql.zip / .xlsx.zip / .sql-xlsx.zip
     * (or the older plain .sql / .xlsx). Backups run by hand are
     * never touched.
     */
    public static function prune(int $id, int $keep): int
    {
        if ($keep <= 0) {
            return 0;
        }
        $removed = 0;
        // Per kind of backup: sql, xlsx, sql-xlsx; the password ZIPs
        // (2026-12-09) and the older plain files counted together, newest first.
        $groups = [];
        foreach (glob(BackupJob::backupDir() . '/*_auto' . $id . '.*') ?: [] as $f) {
            if (preg_match('/_\d{8}_\d{6}_auto' . $id . '\.(sql|xlsx|sql-xlsx)(\.zip)?(\.enc)?$/', $f, $m) === 1) {
                $groups[$m[1]][] = $f;
            }
        }
        foreach ($groups as $files) {
            rsort($files, SORT_STRING);   // the date and time in the name sort newest first
            foreach (array_slice($files, $keep) as $old) {
                if (@unlink($old)) {
                    $removed++;
                }
            }
        }
        return $removed;
    }

    /** @param array<string, mixed> $s @param array<int, string> $files */
    private static function announce(array $s, string $status, string $message, array $files): void
    {
        // Recorded as the scheduler's work, also when it runs after a user's save.
        $who = $_SESSION['user'] ?? null;
        $_SESSION['user'] = ['id' => null, 'username' => 'scheduler', 'role' => 'system'];
        ActivityLog::record($status === 'ok' ? 'backup_run' : 'backup_failed', null, (string) $s['id'], [
            'file' => $files[0] ?? null, 'files' => $files, 'method' => 'scheduled', 'schedule' => $s['name'], 'message' => $message,
        ]);
        EventBroadcaster::publish(
            $status === 'ok' ? 'admin_backup_complete' : 'admin_activity',
            $status === 'ok' ? 'Scheduled Backup Completed' : 'Scheduled Backup Failed',
            'Schedule "' . $s['name'] . '": ' . ($status === 'ok' ? implode(', ', $files) : $message),
            ['action' => $status === 'ok' ? 'backup_run' : 'backup_failed', 'files' => $files]
        );
        if ($who === null) {
            unset($_SESSION['user']);
        } else {
            $_SESSION['user'] = $who;
        }
    }

    // ------------------------------------------------------------ is the cron running?

    private static function heartbeatFile(): string
    {
        return BackupJob::backupDir() . '/.scheduler-heartbeat';
    }

    private static function heartbeat(string $state): void
    {
        @file_put_contents(self::heartbeatFile(), json_encode(['at' => date('Y-m-d H:i:s'), 'ts' => time(), 'state' => $state]));
    }

    /** When the runner last checked, or null if it never has. @return array<string, mixed>|null */
    public static function lastHeartbeat(): ?array
    {
        $raw = @file_get_contents(self::heartbeatFile());
        $hb = $raw !== false ? json_decode($raw, true) : null;
        return is_array($hb) ? $hb : null;
    }

    /** The line for the server's cron (cPanel → Cron Jobs), every 5 minutes. */
    public static function cronLine(): string
    {
        $script = realpath(__DIR__ . '/../cron/backup-runner.php') ?: (__DIR__ . '/../cron/backup-runner.php');
        $php = PHP_BINDIR !== '' ? PHP_BINDIR . '/php' : 'php';
        return '*/5 * * * * ' . $php . ' ' . $script . ' >/dev/null 2>&1';
    }
}
