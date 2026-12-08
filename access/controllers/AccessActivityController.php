<?php

declare(strict_types=1);

require_once __DIR__ . '/../models/AccessGuard.php';
require_once __DIR__ . '/../models/ActivityLog.php';
require_once __DIR__ . '/../models/SecurityAlert.php';

/**
 * The admin console's Activity Log tab (/api/access/activity...): the log of
 * who did what, paged and filtered by action, text and date range, and its
 * export. Open only
 * to roles allowed the `activity_log` tab (AccessGuard::requireTab()).
 */
final class AccessActivityController
{
    public function list(): void
    {
        AccessGuard::requireTab('activity_log');

        $page = max(1, (int) ($_GET['page'] ?? 1));
        $pageSize = max(1, (int) ($_GET['pageSize'] ?? 50));
        [$action, $search, $from, $to] = $this->filters();

        $result = ActivityLog::query($page, $pageSize, $action, $search, null, $from, $to);

        $this->json([
            'success'  => true,
            'rows'     => $result['rows'],
            'total'    => $result['total'],
            'page'     => $page,
            'pageSize' => $pageSize,
            'actions'  => ActivityLog::actions(),
        ]);
    }

    /**
     * Export CSV: every entry the filters on screen find, newest first, as
     * activity_log_<time>.csv. Logged and raised like a table export: a
     * whole audit trail leaving in one request is worth a line of its own.
     */
    public function export(): void
    {
        $current = AccessGuard::requireTab('activity_log');
        [$action, $search, $from, $to] = $this->filters();

        ActivityLog::record('activity_log_export', '5_priv_admin_activity_log', null, array_filter([
            'action_filter' => $action, 'search' => $search, 'from' => $from, 'to' => $to,
        ], static fn($v): bool => $v !== null));
        SecurityAlert::raise(
            'Bulk Export',
            "{$current['username']} exported the activity log to CSV.",
            ['action' => 'activity_log_export', 'user_id' => $current['id'] ?? null]
        );

        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="activity_log_' . date('Ymd_His') . '.csv"');
        header('X-Content-Type-Options: nosniff');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");   // so Excel reads it as UTF-8
        fputcsv($out, ['Time', 'User', 'Role', 'Action', 'Table', 'Record', 'IP', 'Details', 'Id']);
        ActivityLog::each($action, $search, $from, $to, static function (array $r) use ($out): void {
            fputcsv($out, [
                $r['created_at'], $r['username'], $r['role'], $r['action'], $r['table_name'],
                $r['record_id'], $r['ip_address'], $r['details'], $r['id'],
            ]);
        });
        fclose($out);
        exit;
    }

    /** @return array{0: ?string, 1: ?string, 2: ?string, 3: ?string} action, search, from, to */
    private function filters(): array
    {
        $get = static function (string $k): ?string {
            $v = trim((string) ($_GET[$k] ?? ''));
            return $v === '' ? null : $v;
        };
        return [$get('action'), $get('search'), $get('from'), $get('to')];
    }

    private function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data);
        exit;
    }
}
