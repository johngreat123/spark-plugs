<?php

declare(strict_types=1);

require_once __DIR__ . '/../models/AccessGuard.php';
require_once __DIR__ . '/../models/AccessCsrf.php';
require_once __DIR__ . '/../models/BackupService.php';
require_once __DIR__ . '/../models/BackupJob.php';
require_once __DIR__ . '/../models/BackupSchedule.php';
require_once __DIR__ . '/../models/InterfaceBackup.php';
require_once __DIR__ . '/../models/ActivityLog.php';
require_once __DIR__ . '/../../core/EventBroadcaster.php';
require_once __DIR__ . '/../models/SecurityAlert.php';

/**
 * The admin console's Backup tab: run a database backup (at once, or in
 * steps that can be cancelled), list, download and delete the backups kept,
 * and set the automatic schedules. Open only to roles allowed the `backup` tab; every change needs
 * the console's CSRF token, is written to the Activity Log and announced on
 * the event stream.
 */
final class AccessBackupController
{
    public function run(): void
    {
        $current = AccessGuard::requireTab('backup');
        $input = $this->readInput();

        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }

        $problem = InterfaceBackup::passwordProblem((string) ($input['password'] ?? ''), (string) ($input['password_confirm'] ?? ''));
        if ($problem !== null) {
            $this->json(['success' => false, 'message' => $problem], 422);
        }
        $result = BackupService::run((string) $input['password']);

        if (!$result['ok']) {
            $this->json(['success' => false, 'message' => $result['message']], 500);
        }

        ActivityLog::record('backup_run', null, null, [
            'file' => $result['file'], 'method' => $result['method'],
        ]);

        EventBroadcaster::publish(
            'admin_backup_complete',
            'Backup Completed',
            "{$current['username']} ran a database backup ({$result['method']}): {$result['file']}",
            ['action' => 'backup_run', 'file' => $result['file'], 'method' => $result['method']]
        );

        $this->json([
            'success' => true,
            'message' => $result['message'],
            'file'    => $result['file'],
            'method'  => $result['method'],
        ]);
    }

    /** A backup with a progress bar: starts the job (format sql | xlsx | both). */
    public function start(): void
    {
        $current = AccessGuard::requireTab('backup');
        $input = $this->readInput();
        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }
        $format = (string) ($input['format'] ?? 'sql');
        if (!in_array($format, BackupJob::FORMATS, true)) {
            $this->json(['success' => false, 'message' => 'Choose SQL, Excel or both.'], 400);
        }
        // Every backup is a ZIP locked with this password (2026-12-09).
        $problem = InterfaceBackup::passwordProblem((string) ($input['password'] ?? ''), (string) ($input['password_confirm'] ?? ''));
        if ($problem !== null) {
            $this->json(['success' => false, 'message' => $problem], 422);
        }
        try {
            $state = BackupJob::start($format, (string) $current['username'], '', (string) $input['password']);
        } catch (Throwable $e) {
            $this->json(['success' => false, 'message' => 'The backup could not start: ' . $e->getMessage()], 500);
        }
        $this->json(['success' => true, 'progress' => BackupJob::progress($state)]);
    }

    /** One step of a backup (about a second and a half); the last one writes the files. */
    public function step(): void
    {
        $current = AccessGuard::requireTab('backup');
        $input = $this->readInput();
        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }
        $id = (string) ($input['job'] ?? '');
        try {
            $state = BackupJob::step($id, 1.2);
        } catch (Throwable $e) {
            BackupJob::cancel($id);
            $this->json(['success' => false, 'message' => 'The backup stopped: ' . $e->getMessage()], 500);
        }
        $progress = BackupJob::progress($state);
        if ($progress['done']) {
            ActivityLog::record('backup_run', null, null, [
                'file' => $state['files'][0] ?? null, 'files' => $state['files'], 'method' => 'php-steps', 'format' => $state['format'],
                'rows' => $progress['rowsTotal'],
            ]);
            EventBroadcaster::publish(
                'admin_backup_complete',
                'Backup Completed',
                "{$current['username']} backed up the database: " . implode(', ', $state['files']),
                ['action' => 'backup_run', 'files' => $state['files']]
            );
        }
        $this->json(['success' => true, 'progress' => $progress]);
    }

    public function cancel(): void
    {
        AccessGuard::requireTab('backup');
        $input = $this->readInput();
        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }
        BackupJob::cancel((string) ($input['job'] ?? ''));
        $this->json(['success' => true]);
    }

    /** The schedules, the intervals to choose from, and whether the cron is running. */
    public function schedules(): void
    {
        AccessGuard::requireTab('backup');
        $intervals = [];
        foreach (BackupSchedule::INTERVALS as $k => $v) {
            $intervals[] = ['key' => $k, 'label' => $v[0]];
        }
        $this->json([
            'success'   => true,
            'schedules' => BackupSchedule::all(),
            'intervals' => $intervals,
            'heartbeat' => BackupSchedule::lastHeartbeat(),
            'cron'      => BackupSchedule::cronLine(),
            'now'       => date('Y-m-d H:i:s'),
            'timezone'  => date_default_timezone_get(),
            'zip_aes'   => BackupJob::zipSupported(),
        ]);
    }

    public function scheduleSave(): void
    {
        $current = AccessGuard::requireTab('backup');
        $input = $this->readInput();
        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }
        if (isset($input['toggle'])) {
            $ok = BackupSchedule::setEnabled((int) ($input['id'] ?? 0), !empty($input['toggle']));
            $this->json($ok ? ['success' => true] : ['success' => false, 'message' => 'That schedule no longer exists.'], $ok ? 200 : 404);
        }
        $res = BackupSchedule::save($input, (string) $current['username']);
        if (!$res['ok']) {
            $this->json(['success' => false, 'message' => $res['error']], 422);
        }
        ActivityLog::record('backup_schedule_save', BackupSchedule::TABLE, (string) $res['id'], [
            'interval' => $input['interval_key'] ?? '', 'format' => $input['format'] ?? '', 'keep_last' => $input['keep_last'] ?? '',
        ]);
        $this->json(['success' => true, 'id' => $res['id']]);
    }

    public function scheduleDelete(): void
    {
        AccessGuard::requireTab('backup');
        $input = $this->readInput();
        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }
        $id = (int) ($input['id'] ?? 0);
        if (!BackupSchedule::delete($id)) {
            $this->json(['success' => false, 'message' => 'That schedule no longer exists.'], 404);
        }
        ActivityLog::record('backup_schedule_delete', BackupSchedule::TABLE, (string) $id, []);
        $this->json(['success' => true]);
    }

    public function list(): void
    {
        AccessGuard::requireTab('backup');
        $this->json(['success' => true, 'backups' => BackupService::list()]);
    }

    public function delete(): void
    {
        $current = AccessGuard::requireTab('backup');
        $input = $this->readInput();

        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }

        $file = trim((string) ($input['file'] ?? ''));
        if ($file === '') {
            $this->json(['success' => false, 'message' => 'A backup file name is required.'], 400);
        }

        $ok = BackupService::delete($file);
        if (!$ok) {
            $this->json(['success' => false, 'message' => 'Backup file not found or could not be deleted.'], 404);
        }

        ActivityLog::record('backup_delete', null, null, ['file' => $file]);
        EventBroadcaster::publish(
            'admin_activity',
            'Backup Deleted',
            "{$current['username']} deleted backup file {$file}.",
            ['action' => 'backup_delete', 'file' => $file]
        );

        $this->json(['success' => true, 'message' => 'Backup file deleted.']);
    }

    public function download(): void
    {
        $current = AccessGuard::requireTab('backup');

        $file = trim((string) ($_GET['file'] ?? ''));
        $path = BackupService::resolveDownloadPath($file);

        if ($path === null || !is_file($path)) {
            $this->json(['success' => false, 'message' => 'Backup file not found.'], 404);
        }

        // A backup is the entire database — every record, every password
        // hash — in one file that leaves the server. It used to go without a
        // trace; it is now logged and alerted like a bulk table export, and
        // before the download starts, since nothing runs after readfile().
        ActivityLog::record('backup_download', null, null, ['file' => basename($path)]);
        SecurityAlert::raise(
            'Database Backup Downloaded',
            "{$current['username']} downloaded the full database backup " . basename($path) . '.',
            ['action' => 'backup_download', 'file' => basename($path)]
        );

        // Saved under the backup's own name, e.g. atl_db_20260925_101500.sql —
        // without it the browser named the file after the URL and dropped
        // the .sql extension. A sealed backup (.enc, BackupCrypt) is
        // decrypted as it is sent, so the file saved is the plain .sql/.xlsx.
        $sealed = str_ends_with($path, '.enc');
        header('Content-Type: ' . (str_contains(basename($path), '.zip') ? 'application/zip' : 'application/octet-stream'));
        header('Content-Disposition: attachment; filename="' . ($sealed ? substr(basename($path), 0, -4) : basename($path)) . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        if (!$sealed) {
            header('Content-Length: ' . filesize($path));
            readfile($path);
            exit;
        }
        require_once __DIR__ . '/../models/BackupCrypt.php';
        try {
            $out = fopen('php://output', 'wb');
            BackupCrypt::open($path, $out);
        } catch (\Throwable $e) {
            error_log('Backup download - ' . $e->getMessage());
        }
        exit;
    }

    // ------------------------------------------------------------ Monitoring (2026-12-09)

    /** Last backup, next due, the queue, storage, failures, restores. */
    public function monitor(): void
    {
        AccessGuard::requireTab('backup');
        require_once __DIR__ . '/../models/BackupTrigger.php';
        require_once __DIR__ . '/../models/DbRestore.php';
        $files = BackupService::list();
        $used = array_sum(array_column($files, 'size'));
        $dir = BackupJob::backupDir();
        $next = null;
        foreach (BackupSchedule::all() as $s) {
            if ($s['enabled'] && ($next === null || strcmp((string) $s['next_run_at'], (string) $next['at']) < 0)) {
                $next = ['at' => $s['next_run_at'], 'name' => $s['name'], 'has_password' => $s['has_password']];
            }
        }
        $failures = [];
        try {
            $stmt = Database::connection()->pdo->prepare(
                "SELECT `created_at`, `details` FROM `5_priv_admin_activity_log` WHERE `action` = 'backup_failed' ORDER BY `id` DESC LIMIT 20"
            );
            $stmt->execute();
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $d = json_decode((string) $r['details'], true);
                $failures[] = ['at' => $r['created_at'], 'schedule' => $d['schedule'] ?? '', 'message' => $d['message'] ?? ''];
            }
        } catch (Throwable $e) {
            // the list below still shows
        }
        $free = @disk_free_space($dir);
        $this->json([
            'success'   => true,
            'last'      => $files[0] ?? null,
            'next'      => $next,
            'queue'     => BackupSchedule::queueStatus(),
            'trigger'   => BackupTrigger::status(),
            'heartbeat' => BackupSchedule::lastHeartbeat(),
            'storage'   => ['used' => $used, 'count' => count($files), 'free' => $free === false ? null : (int) $free],
            'failures'  => $failures,
            'restores'  => DbRestore::all(),
            'grace_days' => DbRestore::graceDays(),
            'zip_aes'   => BackupJob::zipSupported(),
            'now'       => date('Y-m-d H:i:s'),
        ]);
    }

    /** restore-inspect | restore | restore-undo | restore-purge | restore-upload */
    public function restoreAction(string $action): void
    {
        $current = AccessGuard::requireTab('backup');
        require_once __DIR__ . '/../models/DbRestore.php';
        $input = $this->readInput();
        if (!AccessCsrf::verifyInput($input)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }
        $file = basename(trim((string) ($input['file'] ?? '')));
        $password = (string) ($input['password'] ?? '');
        try {
            switch ($action) {
                case 'restore-upload':
                    $res = DbRestore::upload($_FILES['backup'] ?? [], $password);
                    ActivityLog::record('backup_upload', null, null, ['file' => $res['file']]);
                    $this->json(['success' => true, 'file' => $res['file'], 'tables' => $res['tables']]);
                    // no break: json() ends the request
                case 'restore-inspect':
                    $this->json(['success' => true, 'file' => $file, 'tables' => DbRestore::inspect($file, $password)]);
                    // no break
                case 'restore':
                    if (strtoupper(trim((string) ($input['confirm_text'] ?? ''))) !== 'RESTORE') {
                        $this->json(['success' => false, 'message' => 'Type RESTORE to confirm.'], 422);
                    }
                    $tables = array_values(array_filter(array_map('strval', (array) ($input['tables'] ?? []))));
                    $rec = DbRestore::restore($file, $password, $tables, (string) $current['username']);
                    ActivityLog::record('backup_restore', null, null, ['file' => $file, 'tables' => array_column($rec['pairs'], 'table'), 'stamp' => $rec['stamp']]);
                    SecurityAlert::raise('Database Restored From Backup',
                        "{$current['username']} restored " . count($rec['pairs']) . " table(s) from {$file}.",
                        ['action' => 'backup_restore', 'file' => $file]);
                    $this->json(['success' => true, 'restore' => $rec]);
                    // no break
                case 'restore-undo':
                    if (strtoupper(trim((string) ($input['confirm_text'] ?? ''))) !== 'RESTORE') {
                        $this->json(['success' => false, 'message' => 'Type RESTORE to confirm.'], 422);
                    }
                    $rec = DbRestore::undo((string) ($input['stamp'] ?? ''));
                    ActivityLog::record('backup_restore_undo', null, null, ['stamp' => $rec['stamp']]);
                    $this->json(['success' => true, 'restore' => $rec]);
                    // no break
                case 'restore-purge':
                    if (strtoupper(trim((string) ($input['confirm_text'] ?? ''))) !== 'DELETE') {
                        $this->json(['success' => false, 'message' => 'Type DELETE to confirm.'], 422);
                    }
                    $rec = DbRestore::purge((string) ($input['stamp'] ?? ''));
                    ActivityLog::record('backup_restore_purge', null, null, ['stamp' => $rec['stamp']]);
                    $this->json(['success' => true, 'restore' => $rec]);
                    // no break
                default:
                    $this->json(['success' => false, 'message' => 'Unknown action.'], 404);
            }
        } catch (Throwable $e) {
            ActivityLog::record('backup_failed', null, null, ['how' => $action, 'message' => mb_substr($e->getMessage(), 0, 250)]);
            $this->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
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
