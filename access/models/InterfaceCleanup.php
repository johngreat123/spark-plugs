<?php

declare(strict_types=1);

require_once __DIR__ . '/InterfaceRegistry.php';
require_once __DIR__ . '/InterfaceBackup.php';
require_once __DIR__ . '/InterfaceCrypt.php';
require_once __DIR__ . '/ActivityLog.php';

/**
 * The Interface Manager's cleanups (2026-12-09).
 *
 * A request: the tables, files and folders the admin ticked, of one or more
 * interfaces. Submitting it deletes nothing (user, 2026-12-09: "when checked
 * and submitted it will be pending until I click on Process"):
 *   pending     waits for Process (the admin gives the backup password then);
 *   scheduled   runs by itself at run_at (and again every day / week / month /
 *               quarter / year when it repeats); its backup password was given
 *               when it was scheduled and is kept encrypted until then;
 *   processing  running now; done, failed or cancelled after.
 *
 * Processing, in order, each step only when the one before succeeded:
 *   1. an encrypted backup of everything ticked (InterfaceBackup::create(),
 *      which reopens and checks it);
 *   2. the tables are set aside, all in one RENAME TABLE (all or none), as
 *      zz_iface_<run>_<n>; the files and folders are moved to
 *      storage/iface_trash/<run>/. Anything that fails puts back what was
 *      moved, and nothing is deleted;
 *   3. after the grace period (IFACE_GRACE_DAYS in core/.env, 7 days) they
 *      are deleted for good (purge). Until then Undo puts them back.
 * MySQL cannot roll back a DROP TABLE; a rename can be undone, which is why
 * deletion is in two steps.
 *
 * What may be deleted is InterfaceRegistry::tableLock() / pathLock(): checked
 * when the request is made and again when it runs.
 */
final class InterfaceCleanup
{
    public const T_REQUESTS = '5_priv_iface_requests';
    public const T_RUNS = '5_priv_iface_runs';

    /** key => [label, DateTime modifier] */
    public const REPEATS = [
        'once' => ['Once, at the date and time chosen', ''],
        'daily' => ['Daily', '+1 day'],
        'weekly' => ['Weekly', '+1 week'],
        'monthly' => ['Monthly', '+1 month'],
        'quarterly' => ['Quarterly', '+3 months'],
        'yearly' => ['Yearly', '+1 year'],
    ];

    public static function ensure(): void
    {
        InterfaceRegistry::ensure();
        InterfaceBackup::ensure();
        $pdo = InterfaceRegistry::pdo();
        $pdo->exec('CREATE TABLE IF NOT EXISTS `' . self::T_REQUESTS . '` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `status` VARCHAR(20) NOT NULL DEFAULT \'pending\',
            `interfaces` VARCHAR(255) NOT NULL DEFAULT \'\',
            `summary` VARCHAR(255) NOT NULL DEFAULT \'\',
            `items_enc` MEDIUMTEXT NOT NULL,
            `run_at` DATETIME NULL,
            `repeat_key` VARCHAR(20) NULL,
            `pass_enc` TEXT NULL,
            `requested_by` VARCHAR(100) NOT NULL DEFAULT \'\',
            `requested_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `processed_by` VARCHAR(100) NULL,
            `processed_at` DATETIME NULL,
            `message` TEXT NULL,
            KEY `idx_status` (`status`, `run_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $pdo->exec('CREATE TABLE IF NOT EXISTS `' . self::T_RUNS . '` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `kind` VARCHAR(16) NOT NULL DEFAULT \'cleanup\',
            `request_id` INT UNSIGNED NULL,
            `backup_id` INT UNSIGNED NULL,
            `status` VARCHAR(20) NOT NULL DEFAULT \'running\',
            `interfaces` VARCHAR(255) NOT NULL DEFAULT \'\',
            `summary` VARCHAR(255) NOT NULL DEFAULT \'\',
            `moved_enc` MEDIUMTEXT NULL,
            `purge_after` DATETIME NULL,
            `by_user` VARCHAR(100) NOT NULL DEFAULT \'\',
            `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `finished_at` DATETIME NULL,
            `message` TEXT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    private static function pdo(): PDO
    {
        return InterfaceRegistry::pdo();
    }

    public static function graceDays(): int
    {
        return max(0, min(365, (int) Env::get('IFACE_GRACE_DAYS', '7')));
    }

    // -------------------------------------------------------------- requests

    /**
     * Checks what was ticked against the interfaces' mappings and the locks.
     *
     * @param list<int> $interfaceIds
     * @param array{tables?: list<string>, files?: list<string>, folders?: list<string>} $picked
     * @return array{error: string|null, items: array{tables: list<string>, files: list<string>, folders: list<string>}, interfaces: list<array{id: int, name: string}>}
     */
    public static function checkPicked(array $interfaceIds, array $picked): array
    {
        $none = ['tables' => [], 'files' => [], 'folders' => []];
        $ifaces = [];
        $mapped = ['tables' => [], 'files' => [], 'folders' => []];
        foreach (array_unique(array_map('intval', $interfaceIds)) as $id) {
            $i = InterfaceRegistry::find($id);
            if ($i === null) {
                return ['error' => 'One of the interfaces chosen no longer exists.', 'items' => $none, 'interfaces' => []];
            }
            $ifaces[] = ['id' => $i['id'], 'name' => $i['name']];
            foreach (['tables', 'files', 'folders'] as $k) {
                foreach ($i[$k] as $t) {
                    $mapped[$k][strtolower($t)] = $t;
                }
            }
        }
        if ($ifaces === []) {
            return ['error' => 'Choose at least one interface.', 'items' => $none, 'interfaces' => []];
        }
        $items = $none;
        foreach (['tables', 'files', 'folders'] as $k) {
            foreach (array_unique(array_map('strval', $picked[$k] ?? [])) as $t) {
                $key = strtolower(trim($t));
                if ($key === '') {
                    continue;
                }
                if (!isset($mapped[$k][$key])) {
                    return ['error' => "\"{$t}\" is not mapped to the interfaces chosen.", 'items' => $none, 'interfaces' => []];
                }
                $lock = $k === 'tables' ? InterfaceRegistry::tableLock($key) : InterfaceRegistry::pathLock($mapped[$k][$key]);
                if ($lock !== null) {
                    return ['error' => "\"{$mapped[$k][$key]}\" cannot be deleted. {$lock}", 'items' => $none, 'interfaces' => []];
                }
                $items[$k][] = $mapped[$k][$key];
            }
        }
        if ($items['tables'] === [] && $items['files'] === [] && $items['folders'] === []) {
            return ['error' => 'Tick at least one table, file or folder to delete.', 'items' => $none, 'interfaces' => []];
        }
        return ['error' => null, 'items' => $items, 'interfaces' => $ifaces];
    }

    /**
     * Saves a request: pending (no schedule), or scheduled. A scheduled one
     * needs the backup password now; a pending one gets it at Process.
     *
     * @param array{tables: list<string>, files: list<string>, folders: list<string>} $items
     * @param list<array{id: int, name: string}> $interfaces
     * @return array{error: string|null, id?: int, status?: string}
     */
    public static function submit(array $items, array $interfaces, string $user, string $repeat = '', string $runAt = '', string $password = '', string $confirm = ''): array
    {
        self::ensure();
        $status = 'pending';
        $when = null;
        $passEnc = null;
        if ($repeat !== '') {
            if (!isset(self::REPEATS[$repeat])) {
                return ['error' => 'Choose how often it runs.'];
            }
            $ts = strtotime($runAt);
            if ($ts === false) {
                return ['error' => 'Choose the date and time it runs.'];
            }
            if ($ts <= time() + 60) {
                return ['error' => 'Choose a date and time at least a minute from now.'];
            }
            $problem = InterfaceBackup::passwordProblem($password, $confirm);
            if ($problem !== null) {
                return ['error' => $problem];
            }
            if (!InterfaceCrypt::ready()) {
                return ['error' => 'A scheduled cleanup keeps its backup password encrypted: set APP_ENC_KEY (or IFACE_ENC_KEY) in core/.env first.'];
            }
            $status = 'scheduled';
            $when = date('Y-m-d H:i:s', $ts);
            $passEnc = InterfaceCrypt::encrypt($password);
        }
        $pdo = self::pdo();
        $pdo->prepare('INSERT INTO `' . self::T_REQUESTS . '` (`status`, `interfaces`, `summary`, `items_enc`, `run_at`, `repeat_key`, `pass_enc`, `requested_by`)
            VALUES (:s, :i, :m, :e, :r, :k, :p, :u)')->execute([
            's' => $status, 'i' => mb_substr(implode(', ', array_column($interfaces, 'name')), 0, 255),
            'm' => self::summary($items), 'e' => InterfaceCrypt::encryptJson(['items' => $items, 'interfaces' => $interfaces]),
            'r' => $when, 'k' => $repeat !== '' ? $repeat : null, 'p' => $passEnc, 'u' => $user,
        ]);
        return ['error' => null, 'id' => (int) $pdo->lastInsertId(), 'status' => $status];
    }

    /** @param array{tables: list<string>, files: list<string>, folders: list<string>} $items */
    public static function summary(array $items): string
    {
        $parts = [];
        foreach (['tables' => 'table', 'files' => 'file', 'folders' => 'folder'] as $k => $word) {
            $n = count($items[$k] ?? []);
            if ($n > 0) {
                $parts[] = $n . ' ' . $word . ($n === 1 ? '' : 's');
            }
        }
        return implode(', ', $parts);
    }

    /** @return list<array<string, mixed>> requests, newest first, with what each holds */
    public static function requests(): array
    {
        self::ensure();
        $rows = self::pdo()->query('SELECT * FROM `' . self::T_REQUESTS . '` ORDER BY FIELD(`status`, \'processing\', \'pending\', \'scheduled\') DESC, `id` DESC LIMIT 200')->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) {
            $data = InterfaceCrypt::decryptJson($r['items_enc']);
            $out[] = [
                'id' => (int) $r['id'], 'status' => (string) $r['status'], 'interfaces' => (string) $r['interfaces'],
                'summary' => (string) $r['summary'], 'items' => $data['items'] ?? ['tables' => [], 'files' => [], 'folders' => []],
                'run_at' => $r['run_at'], 'repeat' => $r['repeat_key'], 'repeat_label' => self::REPEATS[(string) $r['repeat_key']][0] ?? '',
                'requested_by' => (string) $r['requested_by'], 'requested_at' => (string) $r['requested_at'],
                'processed_by' => $r['processed_by'], 'processed_at' => $r['processed_at'], 'message' => $r['message'],
            ];
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    private static function request(int $id): ?array
    {
        $stmt = self::pdo()->prepare('SELECT * FROM `' . self::T_REQUESTS . '` WHERE `id` = :i');
        $stmt->execute(['i' => $id]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /**
     * What processing request $id would remove now: each item that still
     * exists, with a table's rows.
     *
     * @return array{error: string|null, tables?: list<array{name: string, rows: int}>, files?: list<string>, folders?: list<string>, missing?: list<string>}
     */
    public static function preview(int $id): array
    {
        self::ensure();
        $r = self::request($id);
        if ($r === null) {
            return ['error' => 'That request no longer exists.'];
        }
        $data = InterfaceCrypt::decryptJson($r['items_enc']);
        $items = $data['items'] ?? [];
        $out = ['error' => null, 'tables' => [], 'files' => [], 'folders' => [], 'missing' => []];
        foreach ($items['tables'] ?? [] as $t) {
            $real = InterfaceRegistry::realName((string) $t);
            if ($real === null) {
                $out['missing'][] = 'table ' . $t;
                continue;
            }
            $rows = (int) self::pdo()->query('SELECT COUNT(*) FROM `' . str_replace('`', '``', $real) . '`')->fetchColumn();
            $out['tables'][] = ['name' => strtolower($real), 'rows' => $rows];
        }
        $root = InterfaceRegistry::root();
        foreach (['files' => 'is_file', 'folders' => 'is_dir'] as $k => $test) {
            foreach ($items[$k] ?? [] as $p) {
                if ($test($root . '/' . $p)) {
                    $out[$k][] = (string) $p;
                } else {
                    $out['missing'][] = rtrim($k, 's') . ' ' . $p;
                }
            }
        }
        return $out;
    }

    /** Cancels a pending or scheduled request (its stored password is wiped). */
    public static function cancel(int $id, string $user): ?string
    {
        self::ensure();
        $stmt = self::pdo()->prepare('UPDATE `' . self::T_REQUESTS . "` SET `status` = 'cancelled', `pass_enc` = NULL,
            `processed_by` = :u, `processed_at` = NOW(), `message` = 'Cancelled.' WHERE `id` = :i AND `status` IN ('pending', 'scheduled')");
        $stmt->execute(['u' => $user, 'i' => $id]);
        return $stmt->rowCount() === 1 ? null : 'Only a pending or scheduled request can be cancelled.';
    }

    // ------------------------------------------------------------ processing

    /**
     * Runs request $id: backup, then set aside. $password: the backup
     * password (Process), or null to use the one kept for a schedule.
     *
     * @return array{ok: bool, message: string, run_id?: int, backup?: string}
     */
    public static function process(int $id, ?string $password, string $user): array
    {
        self::ensure();
        $r = self::request($id);
        if ($r === null) {
            return ['ok' => false, 'message' => 'That request no longer exists.'];
        }
        if ($password === null) {
            $password = InterfaceCrypt::decrypt($r['pass_enc'] ?? null);
            if ($password === null) {
                return self::fail($id, null, 'The backup password kept for this schedule cannot be read (has the key in core/.env changed?). Nothing was deleted.', $r);
            }
        }
        $problem = InterfaceBackup::passwordProblem($password);
        if ($problem !== null) {
            return ['ok' => false, 'message' => $problem];
        }
        // One run at a time per request.
        $claim = self::pdo()->prepare('UPDATE `' . self::T_REQUESTS . "` SET `status` = 'processing', `processed_by` = :u, `processed_at` = NOW()
            WHERE `id` = :i AND `status` IN ('pending', 'scheduled', 'failed')");
        $claim->execute(['u' => $user, 'i' => $id]);
        if ($claim->rowCount() !== 1) {
            return ['ok' => false, 'message' => 'This request is not waiting to be processed (it is ' . $r['status'] . ').'];
        }
        $data = InterfaceCrypt::decryptJson($r['items_enc']);
        $items = $data['items'] ?? [];
        $ifaces = $data['interfaces'] ?? [];
        $names = array_column($ifaces, 'name');

        // Checked again: the locks are the code's, not what was saved.
        $now = ['tables' => [], 'files' => [], 'folders' => []];
        foreach ($items['tables'] ?? [] as $t) {
            if (InterfaceRegistry::tableLock((string) $t) !== null) {
                return self::fail($id, null, "\"{$t}\" may not be deleted. Nothing was deleted.", $r);
            }
            $real = InterfaceRegistry::realName((string) $t);
            if ($real !== null) {
                $now['tables'][] = $real;
            }
        }
        $root = InterfaceRegistry::root();
        foreach (['files' => 'is_file', 'folders' => 'is_dir'] as $k => $test) {
            foreach ($items[$k] ?? [] as $p) {
                $rel = InterfaceRegistry::relPath((string) $p);
                if ($rel === null || InterfaceRegistry::pathLock($rel) !== null) {
                    return self::fail($id, null, "\"{$p}\" may not be deleted. Nothing was deleted.", $r);
                }
                if ($test($root . '/' . $rel)) {
                    $now[$k][] = $rel;
                }
            }
        }
        if ($now['tables'] === [] && $now['files'] === [] && $now['folders'] === []) {
            self::finishRequest($id, $r, 'Nothing to delete: everything ticked is already gone.');
            return ['ok' => true, 'message' => 'Nothing to delete: everything ticked is already gone.'];
        }

        // 1. The backup. Nothing is deleted unless it is made and checked.
        $dir = '';
        foreach ($ifaces as $i) {
            $found = InterfaceRegistry::find((int) $i['id']);
            if ($found !== null && $found['backup_dir'] !== '') {
                $dir = $found['backup_dir'];
                break;
            }
        }
        $backup = InterfaceBackup::create($now, $password, $names, $user, $dir, $id);
        if (!$backup['ok']) {
            return self::fail($id, null, 'The backup failed, so nothing was deleted: ' . $backup['error'], $r);
        }
        ActivityLog::record('iface_backup_created', null, (string) $backup['id'], [
            'interfaces' => $names, 'file' => $backup['file'], 'status' => 'success', 'request' => $id,
        ]);
        foreach ($ifaces as $i) {
            InterfaceRegistry::touch((int) $i['id'], 'last_backup_at');
        }

        // 2. Set aside: tables in one RENAME, then files and folders.
        $pdo = self::pdo();
        $pdo->prepare('INSERT INTO `' . self::T_RUNS . '` (`kind`, `request_id`, `backup_id`, `status`, `interfaces`, `summary`, `by_user`)
            VALUES (\'cleanup\', :r, :b, \'running\', :i, :s, :u)')->execute([
            'r' => $id, 'b' => $backup['id'], 'i' => mb_substr(implode(', ', $names), 0, 255), 's' => self::summary($now), 'u' => $user,
        ]);
        $runId = (int) $pdo->lastInsertId();
        $moved = self::setAside($runId, $now);
        if ($moved['error'] !== null) {
            $pdo->prepare('UPDATE `' . self::T_RUNS . "` SET `status` = 'failed', `finished_at` = NOW(), `message` = :m WHERE `id` = :i")
                ->execute(['m' => $moved['error'], 'i' => $runId]);
            return self::fail($id, $runId, $moved['error'] . ' Everything was put back; the backup ' . $backup['file'] . ' is kept.', $r);
        }
        $purge = date('Y-m-d H:i:s', time() + self::graceDays() * 86400);
        $pdo->prepare('UPDATE `' . self::T_RUNS . "` SET `status` = 'done', `finished_at` = NOW(), `purge_after` = :p, `moved_enc` = :e WHERE `id` = :i")
            ->execute(['p' => $purge, 'e' => InterfaceCrypt::encryptJson($moved['moved']), 'i' => $runId]);
        foreach ($ifaces as $i) {
            InterfaceRegistry::touch((int) $i['id'], 'last_cleanup_at');
        }
        $msg = 'Deleted ' . self::summary($now) . ' after backing them up to ' . $backup['file']
            . '. They can be put back with Undo until ' . substr($purge, 0, 16) . '.';
        self::finishRequest($id, $r, $msg);
        ActivityLog::record('iface_cleanup_executed', null, (string) $runId, ['interfaces' => $names, 'request' => $id, 'backup' => $backup['file'], 'status' => 'success']);
        foreach (['tables' => 'iface_tables_deleted', 'files' => 'iface_files_deleted', 'folders' => 'iface_folders_deleted'] as $k => $action) {
            if ($now[$k] !== []) {
                ActivityLog::record($action, null, (string) $runId, ['interfaces' => $names, $k => $now[$k], 'status' => 'success']);
            }
        }
        return ['ok' => true, 'message' => $msg, 'run_id' => $runId, 'backup' => $backup['file']];
    }

    /** A request that repeats is scheduled again; any other is done and its password wiped. */
    private static function finishRequest(int $id, array $r, string $message): void
    {
        $repeat = (string) ($r['repeat_key'] ?? '');
        $mod = self::REPEATS[$repeat][1] ?? '';
        if ($mod !== '' && $r['run_at'] !== null) {
            $next = new DateTime((string) $r['run_at']);
            do {
                $next->modify($mod);
            } while ($next->getTimestamp() <= time());
            self::pdo()->prepare('UPDATE `' . self::T_REQUESTS . "` SET `status` = 'scheduled', `run_at` = :n, `message` = :m WHERE `id` = :i")
                ->execute(['n' => $next->format('Y-m-d H:i:s'), 'm' => $message, 'i' => $id]);
            return;
        }
        self::pdo()->prepare('UPDATE `' . self::T_REQUESTS . "` SET `status` = 'done', `pass_enc` = NULL, `message` = :m WHERE `id` = :i")
            ->execute(['m' => $message, 'i' => $id]);
    }

    /** @return array{ok: false, message: string} */
    private static function fail(int $id, ?int $runId, string $message, array $r): array
    {
        // A schedule tries again at its next time; a pending request can be processed again.
        $back = $r['status'] === 'scheduled' ? 'scheduled' : 'failed';
        if ($back === 'scheduled') {
            self::finishRequest($id, $r, $message);
            if (($r['repeat_key'] ?? '') === 'once') {
                self::pdo()->prepare('UPDATE `' . self::T_REQUESTS . "` SET `status` = 'failed', `message` = :m WHERE `id` = :i")->execute(['m' => $message, 'i' => $id]);
            }
        } else {
            self::pdo()->prepare('UPDATE `' . self::T_REQUESTS . '` SET `status` = :s, `message` = :m WHERE `id` = :i')
                ->execute(['s' => $back, 'm' => $message, 'i' => $id]);
        }
        ActivityLog::record('iface_failed', null, (string) ($runId ?? $id), ['interfaces' => $r['interfaces'], 'request' => $id, 'status' => 'failure', 'error' => $message]);
        return ['ok' => false, 'message' => $message];
    }

    /**
     * Moves $now aside: the tables in one RENAME TABLE, then each file and
     * folder into storage/iface_trash/<run>/. On any failure what was moved
     * is put back.
     *
     * @return array{error: string|null, moved: array{tables: list<array{0: string, 1: string}>, paths: list<array{0: string, 1: string}>}}
     */
    private static function setAside(int $runId, array $now): array
    {
        $pdo = self::pdo();
        $moved = ['tables' => [], 'paths' => []];
        if ($now['tables'] !== []) {
            $pairs = [];
            foreach (array_values($now['tables']) as $n => $t) {
                $trash = InterfaceRegistry::TRASH_PREFIX . $runId . '_' . $n;
                $pairs[] = '`' . str_replace('`', '``', $t) . '` TO `' . $trash . '`';
                $moved['tables'][] = [$t, $trash];
            }
            try {
                $pdo->exec('RENAME TABLE ' . implode(', ', $pairs));
                if ($pdo instanceof TablePdo) {
                    $pdo->forgetTables();
                }
            } catch (\Throwable $e) {
                error_log('InterfaceCleanup::setAside - ' . $e->getMessage());
                return ['error' => 'The tables could not be set aside (' . $e->getMessage() . '). None were changed.', 'moved' => ['tables' => [], 'paths' => []]];
            }
        }
        $root = InterfaceRegistry::root();
        $trashDir = self::trashDir() . '/' . $runId;
        if (($now['files'] !== [] || $now['folders'] !== []) && !is_dir($trashDir) && !@mkdir($trashDir, 0775, true)) {
            self::putBack($moved);
            return ['error' => 'The trash folder could not be made.', 'moved' => ['tables' => [], 'paths' => []]];
        }
        $n = 0;
        foreach (array_merge($now['folders'], $now['files']) as $rel) {
            $from = $root . '/' . $rel;
            if (!file_exists($from)) {
                continue;   // inside a folder already moved
            }
            $to = $trashDir . '/' . ($n++);
            if (!@rename($from, $to)) {
                self::putBack($moved);
                return ['error' => "\"{$rel}\" could not be moved (in use, or no permission).", 'moved' => ['tables' => [], 'paths' => []]];
            }
            $moved['paths'][] = [$rel, str_replace('\\', '/', $to)];
        }
        return ['error' => null, 'moved' => $moved];
    }

    public static function trashDir(): string
    {
        $dir = InterfaceRegistry::root() . '/storage/iface_trash';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }

    /**
     * Puts back what setAside() moved: the paths (newest first), then the
     * tables in one RENAME.
     *
     * @return string|null an error, or null when all is back
     */
    private static function putBack(array $moved): ?string
    {
        $errors = [];
        $root = InterfaceRegistry::root();
        foreach (array_reverse($moved['paths'] ?? []) as [$rel, $trash]) {
            $to = $root . '/' . $rel;
            if (file_exists($to)) {
                $errors[] = "\"{$rel}\" exists again, so it was not put back";
                continue;
            }
            if (!is_dir(dirname($to))) {
                @mkdir(dirname($to), 0775, true);
            }
            if (!@rename($trash, $to)) {
                $errors[] = "\"{$rel}\" could not be put back";
            }
        }
        if (($moved['tables'] ?? []) !== []) {
            $pairs = [];
            foreach ($moved['tables'] as [$orig, $trash]) {
                if (InterfaceRegistry::realName($orig) !== null) {
                    $errors[] = "table {$orig} exists again, so it was not put back";
                    continue;
                }
                $pairs[] = '`' . $trash . '` TO `' . str_replace('`', '``', $orig) . '`';
            }
            if ($pairs !== []) {
                try {
                    self::pdo()->exec('RENAME TABLE ' . implode(', ', $pairs));
                    $pdo = self::pdo();
                    if ($pdo instanceof TablePdo) {
                        $pdo->forgetTables();
                    }
                } catch (\Throwable $e) {
                    $errors[] = 'the tables could not be put back (' . $e->getMessage() . ')';
                }
            }
        }
        return $errors === [] ? null : ucfirst(implode('; ', $errors)) . '.';
    }

    // ------------------------------------------------------- runs: undo, purge

    /** @return list<array<string, mixed>> */
    public static function runs(): array
    {
        self::ensure();
        $rows = self::pdo()->query('SELECT * FROM `' . self::T_RUNS . '` ORDER BY `id` DESC LIMIT 200')->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) {
            $m = InterfaceCrypt::decryptJson($r['moved_enc'] ?? null);
            $out[] = [
                'id' => (int) $r['id'], 'kind' => (string) $r['kind'], 'request_id' => $r['request_id'] === null ? null : (int) $r['request_id'],
                'backup_id' => $r['backup_id'] === null ? null : (int) $r['backup_id'], 'status' => (string) $r['status'],
                'interfaces' => (string) $r['interfaces'], 'summary' => (string) $r['summary'], 'by_user' => (string) $r['by_user'],
                'started_at' => (string) $r['started_at'], 'finished_at' => $r['finished_at'], 'purge_after' => $r['purge_after'],
                'message' => $r['message'],
                'tables' => array_column($m['tables'] ?? [], 0), 'paths' => array_column($m['paths'] ?? [], 0),
            ];
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    private static function run(int $id): ?array
    {
        $stmt = self::pdo()->prepare('SELECT * FROM `' . self::T_RUNS . '` WHERE `id` = :i');
        $stmt->execute(['i' => $id]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /** Puts back what cleanup run $id set aside (before it is purged). */
    public static function undo(int $id, string $user): array
    {
        self::ensure();
        $r = self::run($id);
        if ($r === null || $r['kind'] !== 'cleanup' || $r['status'] !== 'done') {
            return ['ok' => false, 'message' => 'Only a cleanup that has not been purged can be undone.'];
        }
        $moved = InterfaceCrypt::decryptJson($r['moved_enc'] ?? null);
        $error = self::putBack($moved);
        $status = $error === null ? 'undone' : 'done';
        self::pdo()->prepare('UPDATE `' . self::T_RUNS . '` SET `status` = :s, `message` = :m WHERE `id` = :i')
            ->execute(['s' => $status, 'm' => $error ?? ('Put back by ' . $user . '.'), 'i' => $id]);
        ActivityLog::record($error === null ? 'iface_restore' : 'iface_failed', null, (string) $id, [
            'interfaces' => $r['interfaces'], 'how' => 'undo', 'status' => $error === null ? 'success' : 'failure', 'error' => $error,
        ]);
        return $error === null
            ? ['ok' => true, 'message' => 'Everything this cleanup deleted is back: ' . $r['summary'] . '.']
            : ['ok' => false, 'message' => $error];
    }

    /** Deletes for good what run $id set aside (a cleanup's, or the tables a restore replaced). */
    public static function purge(int $id, string $by): array
    {
        self::ensure();
        $r = self::run($id);
        if ($r === null || $r['status'] !== 'done') {
            return ['ok' => false, 'message' => 'Only a finished cleanup or restore that has not been purged or undone can be purged.'];
        }
        $moved = InterfaceCrypt::decryptJson($r['moved_enc'] ?? null);
        $errors = [];
        foreach ($moved['tables'] ?? [] as [$orig, $trash]) {
            if (!str_starts_with((string) $trash, InterfaceRegistry::TRASH_PREFIX)) {
                continue;   // never anything but a table set aside here
            }
            try {
                self::pdo()->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', (string) $trash) . '`');
            } catch (\Throwable $e) {
                $errors[] = "{$orig}: " . $e->getMessage();
            }
        }
        $trashRoot = str_replace('\\', '/', (string) realpath(self::trashDir()));
        foreach ($moved['paths'] ?? [] as [$rel, $trash]) {
            $real = str_replace('\\', '/', (string) realpath((string) $trash));
            if ($real === '' || $trashRoot === '' || !str_starts_with($real, $trashRoot . '/')) {
                continue;   // never anything outside the trash folder
            }
            InterfaceBackup::removeDir($real);
        }
        @rmdir(self::trashDir() . '/' . $id);
        $ok = $errors === [];
        self::pdo()->prepare('UPDATE `' . self::T_RUNS . '` SET `status` = :s, `message` = :m WHERE `id` = :i')
            ->execute(['s' => $ok ? 'purged' : 'done', 'm' => $ok ? 'Deleted for good by ' . $by . '.' : implode('; ', $errors), 'i' => $id]);
        ActivityLog::record($ok ? 'iface_purged' : 'iface_failed', null, (string) $id, [
            'interfaces' => $r['interfaces'], 'tables' => array_column($moved['tables'] ?? [], 0),
            'paths' => array_column($moved['paths'] ?? [], 0), 'status' => $ok ? 'success' : 'failure', 'by' => $by,
        ]);
        return $ok ? ['ok' => true, 'message' => 'Deleted for good: ' . $r['summary'] . '.'] : ['ok' => false, 'message' => implode('; ', $errors)];
    }

    /** Records a restore's replaced tables and files as a run, so they are purged like a cleanup's. */
    public static function recordRestore(string $interfaces, string $summary, array $moved, string $user): int
    {
        self::ensure();
        $purge = date('Y-m-d H:i:s', time() + self::graceDays() * 86400);
        self::pdo()->prepare('INSERT INTO `' . self::T_RUNS . '` (`kind`, `status`, `interfaces`, `summary`, `moved_enc`, `purge_after`, `by_user`, `finished_at`, `message`)
            VALUES (\'restore\', \'done\', :i, :s, :e, :p, :u, NOW(), :m)')->execute([
            'i' => mb_substr($interfaces, 0, 255), 's' => $summary, 'e' => InterfaceCrypt::encryptJson($moved), 'p' => $purge, 'u' => $user,
            'm' => 'What the restore replaced is kept until ' . substr($purge, 0, 16) . '.',
        ]);
        return (int) self::pdo()->lastInsertId();
    }

    // ----------------------------------------------------------------- cron

    /**
     * The cron's part (access/cron/backup-runner.php, every 5 minutes):
     * scheduled requests whose time has come, then runs past their grace.
     *
     * @return int how many were run or purged
     */
    public static function runDue(callable $log): int
    {
        self::ensure();
        $n = 0;
        $due = self::pdo()->query('SELECT `id` FROM `' . self::T_REQUESTS . "` WHERE `status` = 'scheduled' AND `run_at` <= NOW() ORDER BY `run_at`")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($due as $id) {
            $res = self::process((int) $id, null, 'scheduler');
            $log('Interface cleanup #' . $id . ': ' . $res['message']);
            $n++;
        }
        $old = self::pdo()->query('SELECT `id` FROM `' . self::T_RUNS . "` WHERE `status` = 'done' AND `purge_after` IS NOT NULL AND `purge_after` <= NOW()")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($old as $id) {
            $res = self::purge((int) $id, 'scheduler');
            $log('Interface run #' . $id . ' purged: ' . $res['message']);
            $n++;
        }
        return $n;
    }
}
