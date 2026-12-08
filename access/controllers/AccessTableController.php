<?php

declare(strict_types=1);

require_once __DIR__ . '/../models/AccessGuard.php';
require_once __DIR__ . '/../models/AccessCsrf.php';
require_once __DIR__ . '/../models/TableRegistry.php';
require_once __DIR__ . '/../models/ActivityLog.php';
require_once __DIR__ . '/../models/AccessUser.php';
require_once __DIR__ . '/../models/Permission.php';
require_once __DIR__ . '/../../core/EventBroadcaster.php';
require_once __DIR__ . '/../models/SecurityAlert.php';

/**
 * Table monitor JSON API. Preview/browse is available to any role granted
 * the table's tab (read-only, per the original monitoring-surface design).
 * Row edit/add/delete are a later addition and are deliberately narrower:
 * gated to developer and admin outright, not just the tab permission, since
 * editing live data is a materially different capability than viewing it —
 * customer and any other role never gets these regardless of tab grants.
 */
final class AccessTableController
{
    /** Roles allowed to add/edit/delete table rows, beyond the tab permission itself. */
    private const ROW_EDIT_ROLES = ['developer', 'admin'];

    /**
     * Viewable and exportable, never writable from here — by any role,
     * developer included.
     *
     * The activity log is the audit trail: an insider who can delete rows
     * from it can erase what they did, and one who can add rows can forge
     * what someone else did. It is also where AccountSecurity reads "must
     * change password" and "sessions revoked" from, so a writable log would
     * let an admin cancel a forced password change by deleting one row.
     * system_events is the live feed's backing store and is no one's to edit.
     */
    private const READ_ONLY_TABLES = ['5_priv_admin_activity_log', '5_priv_system_events'];

    /**
     * Who may do what. Permissions & Roles changes these through its own
     * actions, which refuse self-escalation; an admin writing them as plain
     * rows here could grant their own account every tab an admin above them
     * had taken away. Only a developer, who no such rule restricts, may edit
     * them in the grid.
     */
    private const ACCESS_CONTROL_TABLES = ['5_priv_admin_permissions', '5_priv_admin_user_permissions', '5_priv_roles'];

    public function rows(): void
    {
        $input = $this->readInput();
        $table = trim((string) ($input['table'] ?? $_GET['table'] ?? ''));

        if ($table === '') {
            $this->json(['success' => false, 'message' => 'A table name is required.'], 400);
        }

        $user = AccessGuard::requireTab('db_table:' . $table);

        $page = max(1, (int) ($input['page'] ?? $_GET['page'] ?? 1));
        $pageSize = max(1, (int) ($input['pageSize'] ?? $_GET['pageSize'] ?? 25));
        $search = trim((string) ($input['search'] ?? $_GET['search'] ?? ''));

        $result = TableRegistry::previewRows($table, $page, $pageSize, $search);

        if (!$result['ok']) {
            // Dropped/renamed since the tab list was rendered — a real 200
            // with an explicit "no longer available" state, never an error.
            $this->json([
                'success'   => true,
                'available' => false,
                'message'   => "Table \"{$table}\" is no longer available.",
                'columns'   => [],
                'rows'      => [],
                'total'     => 0,
            ]);
        }

        $canEditRole = in_array((string) ($user['role'] ?? ''), self::ROW_EDIT_ROLES, true)
            && !self::isReadOnly($table)
            && !self::isAccessControlFor($table, (string) ($user['role'] ?? ''));
        $pk = $canEditRole ? TableRegistry::primaryKeyColumns($table) : [];

        $this->json([
            'success'   => true,
            'available' => true,
            'columns'   => $result['columns'],
            'rows'      => $result['rows'],
            'total'     => $result['total'],
            'page'      => $result['page'],
            'pageSize'  => $result['pageSize'],
            // Edit/delete icons only ever render client-side when both of
            // these say so — canEdit gates the capability, pk says how to
            // address a row. Any role outside ROW_EDIT_ROLES gets
            // canEdit:false and an empty pk regardless of what it asks for.
            'canEdit'   => $canEditRole && $pk !== [],
            'pk'        => $pk,
            // Numbered by MySQL itself: Add Row shows no field for these.
            'auto'      => $canEditRole ? TableRegistry::autoIncrementColumns($table) : [],
            // created_at and the like: filled with the current date and time.
            'stamped'   => $canEditRole ? array_keys(TableRegistry::stampedColumns($table)) : [],
            // ...and of those, what Edit row stamps again (the transaction date, personnel).
            'stampedOnEdit' => $canEditRole ? array_keys(array_filter(TableRegistry::stampedColumns($table), static fn($c) => $c['edit'])) : [],
            // The users table also carries reset-password and block/unblock
            // icons. Those go through the Permissions endpoints, so they are
            // offered only to someone that tab would let through.
            'canManageUsers' => strtolower($table) === '5_priv_users'
                && Permission::can((string) ($user['role'] ?? ''), 'permissions', isset($user['id']) ? (int) $user['id'] : null),
        ]);
    }

    /**
     * Streams every row of a table as CSV — the same column set and order
     * TableRegistry::columnsOf() gives the preview grid (transaction-date
     * column last, see its own doc-comment), just unpaginated and ignoring
     * whatever search the grid currently has active, so the export always
     * matches "the whole table" regardless of what's on screen.
     *
     * Gated the same as viewing the tab (requireTab), not the stricter
     * ROW_EDIT_ROLES check above — exporting is a read, not a write, so any
     * role granted this table's tab can pull a CSV of it.
     */
    public function exportCsv(): void
    {
        $table = trim((string) ($_GET['table'] ?? ''));
        if ($table === '') {
            $this->json(['success' => false, 'message' => 'A table name is required.'], 400);
        }

        $current = AccessGuard::requireTab('db_table:' . $table);

        if (!TableRegistry::isValidTable($table)) {
            $this->json(['success' => false, 'message' => 'Table not found.'], 404);
        }

        $columns = TableRegistry::columnsOf($table);

        // A full-table CSV export is exactly the kind of action a malicious
        // or careless insider can do quietly with valid credentials — walking
        // out with everything in one request rather than the row-at-a-time
        // edits every other action here already logs and broadcasts. Logged
        // and pushed to the live admin_activity feed the same way those are,
        // before the download starts (not after — nothing here would still
        // be running to log it once the streamed response ends).
        ActivityLog::record('table_export', $table, null, ['username' => $current['username']]);
        SecurityAlert::raise(
            'Bulk Export',
            "{$current['username']} exported the full \"{$table}\" table to CSV.",
            ['action' => 'table_export', 'table' => $table, 'user_id' => $current['id'] ?? null]
        );

        // application/octet-stream rather than text/csv, like
        // AccessBackupController::download(): together with the attachment
        // header it makes the browser save the file (as <table>_<time>.csv)
        // instead of rendering it inline.
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $table . '_' . date('Ymd_His') . '.csv"');
        header('X-Content-Type-Options: nosniff');

        $out = fopen('php://output', 'w');
        fputcsv($out, $columns);

        TableRegistry::streamAllRows($table, $columns, static function (array $row) use ($out, $columns): void {
            $line = [];
            foreach ($columns as $col) {
                $line[] = $row[$col] ?? '';
            }
            fputcsv($out, $line);
        });

        fclose($out);
        exit;
    }

    public function updateRow(): void
    {
        $current = AccessGuard::requireApiAuth();
        if (!in_array((string) ($current['role'] ?? ''), self::ROW_EDIT_ROLES, true)) {
            $this->json(['success' => false, 'message' => 'Only a developer or admin account can edit table data.'], 403);
        }

        $input = $this->readInput();
        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }

        $table = trim((string) ($input['table'] ?? ''));
        $pk = is_array($input['pk'] ?? null) ? $input['pk'] : [];
        $values = is_array($input['values'] ?? null) ? $input['values'] : [];

        if ($table === '' || $pk === [] || $values === []) {
            $this->json(['success' => false, 'message' => 'Table, primary key, and values are required.'], 400);
        }

        AccessGuard::requireTab('db_table:' . $table);
        $this->refuseIfReadOnly($table, __FUNCTION__);
        $this->refuseIfAccessControl($table, $current, __FUNCTION__);

        // The 5_priv_users table has its own dedicated, safer paths for the
        // two columns that matter most — Permissions & Roles' role-change
        // (which blocks self-escalation) and password reset (which hashes
        // properly). The generic row editor never touches either, so it
        // can't be used to bypass those guards.
        if (strtolower($table) === '5_priv_users') {
            unset($values['password']);
            if (array_key_exists('role', $values) && isset($pk['id']) && (int) $pk['id'] === (int) $current['id']) {
                SecurityAlert::denied('change their own role to "' . (string) $values['role'] . '" through the table editor', (int) $pk['id']);
                $this->json(['success' => false, 'message' => 'You cannot change your own role here. Use Permissions & Roles.'], 403);
            }

            // Same two guards AccessPermissionController::setRole() enforces
            // for the dedicated role-change action — without them, this
            // generic editor was a second, unguarded door onto the exact
            // thing that action exists to protect: an ordinary admin could
            // grant `developer` to any account by editing this one column.
            $target = isset($pk['id']) ? AccessUser::find((int) $pk['id']) : null;
            if ($target !== null && (string) $target['role'] === 'developer' && (string) $current['role'] !== 'developer') {
                SecurityAlert::denied('edit a developer account through the table editor', (int) $target['id']);
                $this->json(['success' => false, 'message' => 'That user no longer exists.'], 404);
            }
            if (
                array_key_exists('role', $values)
                && (string) $values['role'] === 'developer'
                && (string) $current['role'] !== 'developer'
            ) {
                SecurityAlert::denied('grant developer access through the table editor', isset($pk['id']) ? (int) $pk['id'] : null);
                $this->json(['success' => false, 'message' => 'Only a developer account can grant developer access.'], 403);
            }
        }

        $result = TableRegistry::updateRow($table, $pk, $values, (string) ($current['username'] ?? ''));
        if (!$result['ok']) {
            $this->json(['success' => false, 'message' => $result['message']], 400);
        }

        ActivityLog::record('db_row_update', $table, json_encode($pk), ['fields' => array_keys($values)]);
        EventBroadcaster::publish(
            'admin_activity',
            'Row Updated',
            "{$current['username']} updated a row in {$table}.",
            ['action' => 'db_row_update', 'table' => $table]
        );

        $this->json(['success' => true, 'message' => $result['message']]);
    }

    public function addRow(): void
    {
        $current = AccessGuard::requireApiAuth();
        if (!in_array((string) ($current['role'] ?? ''), self::ROW_EDIT_ROLES, true)) {
            $this->json(['success' => false, 'message' => 'Only a developer or admin account can add table data.'], 403);
        }

        $input = $this->readInput();
        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }

        $table = trim((string) ($input['table'] ?? ''));
        $values = is_array($input['values'] ?? null) ? $input['values'] : [];

        if ($table === '' || $values === []) {
            $this->json(['success' => false, 'message' => 'Table and values are required.'], 400);
        }

        AccessGuard::requireTab('db_table:' . $table);
        $this->refuseIfReadOnly($table, __FUNCTION__);
        $this->refuseIfAccessControl($table, $current, __FUNCTION__);

        // Row creation is off the table for 5_priv_users — AccessUser::create()
        // is the only safe path (it hashes the password); the generic row
        // adder never touches this table.
        if (strtolower($table) === '5_priv_users') {
            $this->json(['success' => false, 'message' => 'Use Permissions & Roles to add a user.'], 403);
        }

        $result = TableRegistry::insertRow($table, $values, (string) ($current['username'] ?? ''));
        if (!$result['ok']) {
            $this->json(['success' => false, 'message' => $result['message']], 400);
        }

        ActivityLog::record('db_row_add', $table, $result['id'] !== null ? (string) $result['id'] : null, ['fields' => array_keys($values)]);
        EventBroadcaster::publish(
            'admin_activity',
            'Row Added',
            "{$current['username']} added a row to {$table}.",
            ['action' => 'db_row_add', 'table' => $table]
        );

        $this->json(['success' => true, 'message' => $result['message'], 'id' => $result['id']]);
    }

    public function deleteRow(): void
    {
        $current = AccessGuard::requireApiAuth();
        if (!in_array((string) ($current['role'] ?? ''), self::ROW_EDIT_ROLES, true)) {
            $this->json(['success' => false, 'message' => 'Only a developer or admin account can delete table data.'], 403);
        }

        $input = $this->readInput();
        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }

        $table = trim((string) ($input['table'] ?? ''));
        $pk = is_array($input['pk'] ?? null) ? $input['pk'] : [];

        if ($table === '' || $pk === []) {
            $this->json(['success' => false, 'message' => 'Table and primary key are required.'], 400);
        }

        AccessGuard::requireTab('db_table:' . $table);
        $this->refuseIfReadOnly($table, __FUNCTION__);
        $this->refuseIfAccessControl($table, $current, __FUNCTION__);

        if (strtolower($table) === '5_priv_users') {
            if (isset($pk['id']) && (int) $pk['id'] === (int) $current['id']) {
                $this->json(['success' => false, 'message' => 'You cannot delete your own account.'], 403);
            }
            // Same guard as updateRow() and every Permissions & Roles action:
            // a developer account is hidden from, and untouchable by, anyone
            // who is not a developer. Answered as "no longer exists" so the
            // account is not confirmed to be there.
            $target = isset($pk['id']) ? AccessUser::find((int) $pk['id']) : null;
            if ($target !== null && (string) $target['role'] === 'developer' && (string) $current['role'] !== 'developer') {
                SecurityAlert::denied('delete a developer account through the table editor', (int) $target['id']);
                $this->json(['success' => false, 'message' => 'That user no longer exists.'], 404);
            }
        }

        $result = TableRegistry::deleteRow($table, $pk);
        if (!$result['ok']) {
            $this->json(['success' => false, 'message' => $result['message']], 400);
        }

        ActivityLog::record('db_row_delete', $table, json_encode($pk));
        EventBroadcaster::publish(
            'admin_activity',
            'Row Deleted',
            "{$current['username']} deleted a row from {$table}.",
            ['action' => 'db_row_delete', 'table' => $table]
        );

        $this->json(['success' => true, 'message' => $result['message']]);
    }

    private static function isAccessControlFor(string $table, string $role): bool
    {
        return $role !== 'developer' && in_array(strtolower($table), self::ACCESS_CONTROL_TABLES, true);
    }

    /** @param array<string, mixed> $current */
    private function refuseIfAccessControl(string $table, array $current, string $operation): void
    {
        if (!self::isAccessControlFor($table, (string) ($current['role'] ?? ''))) {
            return;
        }

        SecurityAlert::denied("modify the access-control table \"{$table}\" through the table editor ({$operation})");
        $this->json(['success' => false, 'message' => 'Permissions and roles are changed in Permissions & Roles, not here.'], 403);
    }

    private static function isReadOnly(string $table): bool
    {
        return in_array(strtolower($table), self::READ_ONLY_TABLES, true);
    }

    /**
     * The screen never offers a write on these tables (rows() reports
     * canEdit:false), so a request that gets here was sent by hand — an
     * attempt on the audit trail, and alerted as one.
     */
    private function refuseIfReadOnly(string $table, string $operation): void
    {
        if (!self::isReadOnly($table)) {
            return;
        }

        SecurityAlert::denied("modify the audit table \"{$table}\" ({$operation})");
        $this->json(['success' => false, 'message' => 'This table is read-only. Audit records cannot be added, changed or deleted.'], 403);
    }

    /** @return array<string, mixed> */
    private function readInput(): array
    {
        $raw = file_get_contents('php://input');
        if (!empty($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return $_POST;
    }

    private function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data);
        exit;
    }
}
