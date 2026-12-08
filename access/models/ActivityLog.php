<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Database.php';

use Medoo\Medoo;

/**
 * Static audit-trail writer, mirroring EventBroadcaster's calling
 * convention: one line per call site, session/IP read internally so
 * callers stay terse. A logging failure must never fail the action it is
 * attached to, so every write is swallowed the same way
 * EventBroadcaster::publish() swallows its own failures.
 *
 * Backed by `5_priv_admin_activity_log` (renamed from
 * `priv_admin_activity_log`). Leading-digit-named, so Medoo's own query
 * builder can't address it (it errors with "Incorrect table name"); every
 * query here goes through raw PDO instead.
 */
final class ActivityLog
{
    private static function pdo(): PDO
    {
        return Database::connection()->pdo;
    }

    /**
     * @param array<string, mixed> $details
     */
    public static function record(
        string $action,
        ?string $table = null,
        ?string $recordId = null,
        array $details = []
    ): void {
        try {
            $user = $_SESSION['user'] ?? null;

            $stmt = self::pdo()->prepare(
                'INSERT INTO `5_priv_admin_activity_log`
                    (`user_id`, `username`, `role`, `action`, `table_name`, `record_id`, `details`, `ip_address`)
                 VALUES (:user_id, :username, :role, :action, :table_name, :record_id, :details, :ip_address)'
            );
            $stmt->execute([
                'user_id'    => $user['id'] ?? null,
                'username'   => $user['username'] ?? null,
                'role'       => $user['role'] ?? null,
                'action'     => $action,
                'table_name' => $table,
                'record_id'  => $recordId,
                'details'    => $details !== [] ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
                'ip_address' => self::clientIp(),
            ]);
        } catch (\Throwable $e) {
            error_log('ActivityLog::record failed: ' . $e->getMessage());
        }
    }

    /**
     * The WHERE of the Activity Log's filters: the user, the action, a search
     * in username / table / details, and a date range (Y-m-d, both ends
     * included). A date that is not Y-m-d is ignored.
     *
     * @return array{0: string, 1: array<string, string|int>}
     */
    private static function filterSql(?string $action, ?string $search, ?int $userId, ?string $from, ?string $to, ?string $vin = null, ?string $username = null, array $vfams = []): array
    {
        $conditions = [];
        $params = [];
        // Separate VIN and user boxes (Your Activity History, 2026-11-30).
        // A VIN also finds the trim rows of its VFAMs: trim entries name the
        // family ("vfam":"MAT61403"), not always the VIN.
        if ($vin !== null && $vin !== '') {
            $or = ['`details` LIKE :vin1', '`record_id` LIKE :vin2'];
            $params['vin1'] = '%' . $vin . '%';
            $params['vin2'] = '%' . $vin . '%';
            foreach (array_values(array_slice($vfams, 0, 10)) as $i => $vf) {
                $or[] = "(`table_name` = 'vehicleprices' AND `details` LIKE :vf{$i})";
                $params['vf' . $i] = '%"vfam":"' . $vf . '"%';
            }
            $conditions[] = '(' . implode(' OR ', $or) . ')';
        }
        if ($username !== null && $username !== '') {
            // "=name" is one exact user (the print check picks one); anything
            // else matches part of a name.
            if (strncmp($username, '=', 1) === 0) {
                $conditions[] = '`username` = :uname';
                $params['uname'] = substr($username, 1);
            } else {
                $conditions[] = '`username` LIKE :uname';
                $params['uname'] = '%' . $username . '%';
            }
        }
        if ($userId !== null) {
            $conditions[] = '`user_id` = :user_id';
            $params['user_id'] = $userId;
        }
        if ($action !== null && $action !== '') {
            $conditions[] = '`action` = :action';
            $params['action'] = $action;
        }
        if ($search !== null && $search !== '') {
            $conditions[] = '(`username` LIKE :search1 OR `table_name` LIKE :search2 OR `details` LIKE :search3 OR `action` LIKE :search4 OR `record_id` LIKE :search5)';
            $like = '%' . $search . '%';
            foreach (['search1', 'search2', 'search3', 'search4', 'search5'] as $k) {
                $params[$k] = $like;
            }
        }
        $isDate = static fn(?string $d): bool => $d !== null && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
        if ($isDate($from)) {
            $conditions[] = '`created_at` >= :from';
            $params['from'] = $from . ' 00:00:00';
        }
        if ($isDate($to)) {
            $conditions[] = '`created_at` < DATE_ADD(:to, INTERVAL 1 DAY)';
            $params['to'] = $to;
        }
        return [$conditions !== [] ? ('WHERE ' . implode(' AND ', $conditions)) : '', $params];
    }

    /**
     * Paginated / filtered read for the Activity Log tab, newest first.
     *
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public static function query(
        int $page = 1,
        int $pageSize = 50,
        ?string $action = null,
        ?string $search = null,
        ?int $userId = null,
        ?string $from = null,
        ?string $to = null,
        ?string $vin = null,
        ?string $username = null,
        array $vfams = []
    ): array {
        $page = max(1, $page);
        $pageSize = max(1, min(200, $pageSize));
        [$where, $params] = self::filterSql($action, $search, $userId, $from, $to, $vin, $username, $vfams);

        $pdo = self::pdo();

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM `5_priv_admin_activity_log` {$where}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $offset = ($page - 1) * $pageSize;
        $stmt = $pdo->prepare(
            "SELECT `id`, `user_id`, `username`, `role`, `action`, `table_name`, `record_id`, `details`, `ip_address`, `created_at`
             FROM `5_priv_admin_activity_log` {$where}
             ORDER BY `created_at` DESC, `id` DESC LIMIT :lim OFFSET :off"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue(':' . $k, $v, PDO::PARAM_STR);
        }
        $stmt->bindValue(':lim', $pageSize, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            if (!empty($row['details'])) {
                $decoded = json_decode((string) $row['details'], true);
                $row['details'] = is_array($decoded) ? $decoded : null;
            }
        }
        unset($row);

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * Every entry the same filters find, newest first, one at a time to
     * $each (the Activity Log's Export CSV). Details stay as stored (JSON).
     *
     * @param callable(array<string, mixed>): void $each
     */
    public static function each(?string $action, ?string $search, ?string $from, ?string $to, callable $each): void
    {
        [$where, $params] = self::filterSql($action, $search, null, $from, $to);
        $stmt = self::pdo()->prepare(
            "SELECT `created_at`, `username`, `role`, `action`, `table_name`, `record_id`, `ip_address`, `details`, `id`
             FROM `5_priv_admin_activity_log` {$where} ORDER BY `created_at` DESC, `id` DESC"
        );
        $stmt->execute($params);
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $each($row);
        }
    }

    /**
     * The actions on record, for the Activity Log's action filter.
     *
     * @return array<int, string>
     */
    public static function actions(): array
    {
        $stmt = self::pdo()->query('SELECT DISTINCT `action` FROM `5_priv_admin_activity_log` ORDER BY `action` ASC');
        return $stmt !== false ? array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)) : [];
    }

    /**
     * How many entries the same filters find in each table, most first:
     * the history's "where this VIN was worked on" summary.
     *
     * @return array<int, array{table: string, count: int}>
     */
    public static function countByTable(?int $userId, ?string $from, ?string $to, ?string $vin, ?string $username, array $vfams = []): array
    {
        [$where, $params] = self::filterSql(null, null, $userId, $from, $to, $vin, $username, $vfams);
        $stmt = self::pdo()->prepare(
            "SELECT COALESCE(`table_name`, '') AS t, COUNT(*) AS c FROM `5_priv_admin_activity_log` {$where} GROUP BY t ORDER BY c DESC LIMIT 20"
        );
        $stmt->execute($params);
        return array_map(static fn (array $r): array => ['table' => (string) $r['t'], 'count' => (int) $r['c']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * What an update changed, field by field, for a log entry's details:
     * ['model' => ['from' => 'A', 'to' => 'B'], ...]. Only fields present in
     * $after whose value moved; bookkeeping columns are left out, values are
     * cut at 120 characters and at most 40 fields are kept, so one entry
     * stays small.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array<string, array{from: string, to: string}>
     */
    public static function changes(array $before, array $after): array
    {
        static $skip = ['id' => 1, 'created_at' => 1, 'updated_at' => 1, 'created_by' => 1, 'updated_by' => 1,
            'personnel' => 1, 'user' => 1, 'username' => 1, 'last_modified' => 1, 'modified_at' => 1, 'modified_by' => 1];
        $cut = static function ($v): string {
            $s = is_scalar($v) || $v === null ? trim((string) $v) : json_encode($v);
            return mb_strlen((string) $s) > 120 ? mb_substr((string) $s, 0, 117) . '...' : (string) $s;
        };
        $out = [];
        foreach ($after as $k => $v) {
            if (!is_string($k) || isset($skip[strtolower($k)]) || $k === '' || $k[0] === '_') {
                continue;
            }
            $old = $cut($before[$k] ?? '');
            $new = $cut($v);
            if ($old !== $new) {
                $out[$k] = ['from' => $old, 'to' => $new];
                if (count($out) >= 40) {
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * Every username on record, A-Z, for the history's "Search user" list.
     *
     * @return array<int, string>
     */
    public static function usernames(): array
    {
        $stmt = self::pdo()->query("SELECT DISTINCT `username` FROM `5_priv_admin_activity_log` WHERE `username` IS NOT NULL AND `username` <> '' ORDER BY `username` ASC");
        return $stmt !== false ? array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)) : [];
    }

    private static function clientIp(): ?string
    {
        return $_SERVER['REMOTE_ADDR'] ?? null;
    }
}
