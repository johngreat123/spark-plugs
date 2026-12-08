<?php

declare(strict_types=1);

require_once __DIR__ . '/../models/AppGuard.php';
require_once __DIR__ . '/../access/models/ActivityLog.php';

/**
 * The main workflow console's own activity feed — "what have I done" for the
 * signed-in user, not the admin console's site-wide Activity Log tab.
 * Backed by the same `5_priv_admin_activity_log` table (every VIN/Trim
 * controller action and both login doors already write to it via
 * ActivityLog::record()); this just reads it back filtered to the caller's
 * own user_id, so no new permission is needed to see your own history.
 */
final class ActivityController
{
    public function mine(): void
    {
        $user = AppGuard::requireAuth();

        $page = max(1, (int) ($_GET['page'] ?? 1));
        $pageSize = max(1, (int) ($_GET['pageSize'] ?? 30));

        // Two search boxes: a VIN (in the row's details / record id) and a
        // username.
        $vin = substr(trim((string) ($_GET['vin'] ?? '')), 0, 40);
        $username = substr(trim((string) ($_GET['user'] ?? '')), 0, 100);
        // user_exact=1: that one user, not every name containing it.
        if ($username !== '' && !empty($_GET['user_exact'])) {
            $username = '=' . $username;
        }

        // Period lookup (2026-11-30): the history opens on today only, not
        // everything ever. "Today" etc. come from MySQL's own date, because
        // the rows' created_at is in the database's timezone (see dbTime()).
        [$from, $to, $period] = self::periodRange(
            (string) ($_GET['period'] ?? 'today'),
            (string) ($_GET['from'] ?? ''),
            (string) ($_GET['to'] ?? '')
        );

        // Who did what, for everyone (2026-11-30): someone allowed the admin
        // console's Activity Log sees every user's rows here and can look a
        // user up; anyone else still sees only their own.
        $seeAll = Permission::can((string) ($user['role'] ?? ''), 'activity_log', (int) $user['id']);

        $vfams = $vin !== '' ? self::vfamsOf($vin) : [];
        $result = ActivityLog::query(
            $page, $pageSize, null, null, $seeAll ? null : (int) $user['id'], $from, $to,
            $vin !== '' ? $vin : null,
            $username !== '' ? $username : null,
            $vfams
        );
        // A VIN searched: which tables it was worked on in, with counts.
        $tables = ($vin !== '' && $page === 1)
            ? ActivityLog::countByTable($seeAll ? null : (int) $user['id'], $from, $to, $vin, $username !== '' ? $username : null, $vfams)
            : [];

        $this->json([
            'success'  => true,
            'rows'     => $result['rows'],
            'total'    => $result['total'],
            'page'     => $page,
            'pageSize' => $pageSize,
            'all_users' => $seeAll,
            'tables'   => $tables,
            'vfams'    => $vfams,
            'users'    => ($seeAll && $page === 1) ? ActivityLog::usernames() : [],
            'period'   => $period,
            'from'     => $from,
            'to'       => $to,
            // "You are signed in here since X, from Y" — the session this
            // history is being read from, as opposed to the sign-in rows
            // below, which include every other device too.
            'session'  => [
                'signed_in_at' => self::dbTime(isset($_SESSION['auth_at']) ? (int) $_SESSION['auth_at'] : null),
                'ip'           => $_SESSION['auth_ip'] ?? ($_SERVER['REMOTE_ADDR'] ?? null),
            ],
        ]);
    }

    /**
     * The VFAMs a full VIN has in Supplementary, so its trim rows (logged
     * by family) are found by a VIN search too. Only for a whole VIN (17
     * characters): a few typed letters would pull in unrelated families.
     *
     * @return list<string>
     */
    private static function vfamsOf(string $vin): array
    {
        if (strlen($vin) !== 17) {
            return [];
        }
        try {
            $stmt = Database::connection()->pdo->prepare(
                "SELECT DISTINCT TRIM(`vfam`) FROM `3v_supplementary` WHERE `vin` = ? AND TRIM(COALESCE(`vfam`, '')) <> '' LIMIT 10"
            );
            $stmt->execute([$vin]);
            return array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * [from, to, period] as Y-m-d dates for ActivityLog::query(). Unknown
     * periods fall back to today; "custom" needs valid dates, and swaps
     * them if given back to front. "all" means no date limit.
     *
     * @return array{0: ?string, 1: ?string, 2: string}
     */
    private static function periodRange(string $period, string $from, string $to): array
    {
        $isDate = static fn(string $d): bool => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) === 1
            && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);

        if ($period === 'all') {
            return [null, null, 'all'];
        }
        if ($period === 'custom') {
            $f = $isDate($from) ? $from : null;
            $t = $isDate($to) ? $to : null;
            if ($f !== null && $t !== null && $f > $t) {
                [$f, $t] = [$t, $f];
            }
            if ($f !== null || $t !== null) {
                return [$f, $t, 'custom'];
            }
            $period = 'today';
        }

        $sql = [
            'today'     => 'SELECT CURDATE(), CURDATE()',
            'yesterday' => 'SELECT CURDATE() - INTERVAL 1 DAY, CURDATE() - INTERVAL 1 DAY',
            'week'      => 'SELECT CURDATE() - INTERVAL 6 DAY, CURDATE()',
            'month'     => "SELECT DATE_FORMAT(CURDATE(), '%Y-%m-01'), CURDATE()",
        ];
        if (!isset($sql[$period])) {
            $period = 'today';
        }
        try {
            $row = Database::connection()->pdo->query($sql[$period])->fetch(\PDO::FETCH_NUM);
            return [(string) $row[0], (string) $row[1], $period];
        } catch (\Throwable $e) {
            $today = date('Y-m-d');
            return [$today, $today, 'today'];
        }
    }

    /**
     * Formatted by MySQL, not PHP's date(): the history rows' created_at is
     * in the database's timezone, and this server's PHP and MySQL disagree
     * about which one that is, so date() put "this session" hours away from
     * its own sign-in row.
     */
    private static function dbTime(?int $epoch): ?string
    {
        if ($epoch === null) {
            return null;
        }
        try {
            $stmt = Database::connection()->pdo->prepare('SELECT FROM_UNIXTIME(?)');
            $stmt->execute([$epoch]);
            return (string) $stmt->fetchColumn();
        } catch (\Throwable $e) {
            return date('Y-m-d H:i:s', $epoch);
        }
    }

    private function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data);
        exit;
    }
}
