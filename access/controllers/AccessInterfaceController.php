<?php

declare(strict_types=1);

require_once __DIR__ . '/../models/AccessGuard.php';
require_once __DIR__ . '/../models/AccessCsrf.php';
require_once __DIR__ . '/../models/Permission.php';
require_once __DIR__ . '/../models/ActivityLog.php';
require_once __DIR__ . '/../models/InterfaceRegistry.php';
require_once __DIR__ . '/../models/InterfaceBackup.php';
require_once __DIR__ . '/../models/InterfaceCleanup.php';
require_once __DIR__ . '/../models/InterfaceRestore.php';
require_once __DIR__ . '/../../core/EventBroadcaster.php';

/**
 * The admin console's Interface Manager (2026-12-09): the interfaces, what
 * each maps (tables, files, folders, backup folder), encrypted backups,
 * cleanups that wait for Process (or run on a schedule), Undo, purge,
 * restore from a backup, and their audit log.
 *
 * Routes, /api/access/interfaces/<action>:
 *   list (GET)            everything the page shows
 *   audit (GET)           the Interface Manager's entries in the activity log
 *   save-mapping          an interface's tables, files, folders, backup folder
 *   backup                an encrypted backup of interfaces (all they map)
 *   download (GET)        a backup's ZIP (still encrypted)
 *   submit                tick tables / files / folders to delete: a pending
 *                         request (or a scheduled one) - nothing is deleted yet
 *   preview (GET)         what Process would remove now
 *   process               backup, then delete (set aside), for a request
 *   cancel                a pending or scheduled request
 *   undo / purge          a cleanup run: put back, or delete for good
 *   restore-upload        upload a backup ZIP and check it with its password
 *   restore               restore the uploaded backup
 *
 * Open to accounts with "Interface Manager" (app_feature:interface_manager,
 * admins by default). Every change needs the console's CSRF token, and the
 * password confirmed in the last minutes (StepUp::ROUTES); the destructive
 * ones also need the word typed (DELETE / RESTORE).
 */
final class AccessInterfaceController
{
    public const TAB = 'interfaces';
    public const PERMISSION = 'app_feature:interface_manager';

    public static function allowed(array $user): bool
    {
        return Permission::can((string) ($user['role'] ?? ''), self::PERMISSION, isset($user['id']) ? (int) $user['id'] : null);
    }

    public function handle(string $action): void
    {
        $user = AccessGuard::requireApiAuth();
        if (!self::allowed($user)) {
            $this->json(['success' => false, 'message' => 'The Interface Manager is not allowed for your account.'], 403);
        }
        $name = (string) ($user['username'] ?? '');
        try {
            switch ($action) {
                case 'list':
                    $this->list();
                    return;
                case 'audit':
                    $this->audit();
                    return;
                case 'preview':
                    $p = InterfaceCleanup::preview((int) ($_GET['id'] ?? 0));
                    $p['error'] === null ? $this->json(['success' => true] + $p) : $this->json(['success' => false, 'message' => $p['error']], 404);
                    return;
                case 'download':
                    $this->download((int) ($_GET['id'] ?? 0));
                    return;
            }
            $in = $this->post();
            switch ($action) {
                case 'save-mapping':
                    $this->saveMapping($in);
                    return;
                case 'backup':
                    $this->backup($in, $name);
                    return;
                case 'submit':
                    $this->submit($in, $name);
                    return;
                case 'process':
                    $this->process($in, $name);
                    return;
                case 'cancel':
                    $err = InterfaceCleanup::cancel((int) ($in['id'] ?? 0), $name);
                    if ($err === null) {
                        ActivityLog::record('iface_cleanup_cancelled', null, (string) (int) ($in['id'] ?? 0), ['status' => 'success']);
                        $this->changed('Cleanup request cancelled', "{$name} cancelled cleanup request #" . (int) $in['id'] . '.');
                    }
                    $this->json($err === null ? ['success' => true] : ['success' => false, 'message' => $err], $err === null ? 200 : 409);
                    return;
                case 'undo':
                    $this->needWord($in, 'RESTORE');
                    $res = InterfaceCleanup::undo((int) ($in['id'] ?? 0), $name);
                    $this->finish($res, 'Cleanup undone');
                    return;
                case 'purge':
                    $this->needWord($in, 'DELETE');
                    $res = InterfaceCleanup::purge((int) ($in['id'] ?? 0), $name);
                    $this->finish($res, 'Deleted for good');
                    return;
                case 'restore-upload':
                    $res = InterfaceRestore::upload($_FILES['backup'] ?? [], (string) ($in['password'] ?? ''));
                    if ($res['error'] !== null) {
                        ActivityLog::record('iface_failed', null, null, ['how' => 'restore check', 'status' => 'failure', 'error' => $res['error']]);
                        $this->json(['success' => false, 'message' => $res['error']], 422);
                    }
                    $this->json(['success' => true, 'token' => $res['token'], 'manifest' => $res['manifest']]);
                    return;
                case 'restore':
                    $this->needWord($in, 'RESTORE');
                    $res = InterfaceRestore::restore((string) ($in['token'] ?? ''), (string) ($in['password'] ?? ''), $name);
                    $this->finish($res, 'Backup restored');
                    return;
            }
        } catch (\Throwable $e) {
            error_log('AccessInterfaceController ' . $action . ' - ' . $e->getMessage());
            ActivityLog::record('iface_failed', null, null, ['action' => $action, 'status' => 'failure', 'error' => $e->getMessage()]);
            $this->json(['success' => false, 'message' => 'Something went wrong: ' . $e->getMessage()], 500);
        }
        $this->json(['success' => false, 'message' => 'Unknown action.'], 404);
    }

    private function list(): void
    {
        $interfaces = InterfaceRegistry::all();
        $requests = InterfaceCleanup::requests();
        $runs = InterfaceCleanup::runs();
        $backups = InterfaceBackup::all();
        // Each interface: its schedule (the next scheduled request naming it).
        foreach ($interfaces as &$i) {
            $i['schedule'] = null;
            $i['pending'] = 0;
            foreach ($requests as $r) {
                if (!in_array($i['name'], array_map('trim', explode(',', $r['interfaces'])), true)) {
                    continue;
                }
                if ($r['status'] === 'pending') {
                    $i['pending']++;
                }
                if ($r['status'] === 'scheduled' && ($i['schedule'] === null || $r['run_at'] < $i['schedule']['run_at'])) {
                    $i['schedule'] = ['run_at' => $r['run_at'], 'repeat' => $r['repeat_label']];
                }
            }
        }
        unset($i);
        $this->json([
            'success' => true,
            'interfaces' => $interfaces,
            'tables' => InterfaceRegistry::tableList(),
            'requests' => $requests,
            'runs' => $runs,
            'backups' => $backups,
            'repeats' => array_map(static fn (array $r): string => $r[0], InterfaceCleanup::REPEATS),
            'settings' => [
                'encryption' => InterfaceCrypt::ready(),
                'zip_aes' => InterfaceBackup::supported(),
                'grace_days' => InterfaceCleanup::graceDays(),
                'upload_max' => (string) ini_get('upload_max_filesize'),
                'root' => basename(InterfaceRegistry::root()),
            ],
        ]);
    }

    private function audit(): void
    {
        $stmt = InterfaceRegistry::pdo()->query("SELECT `id`, `user_id`, `username`, `action`, `record_id`, `details`, `ip_address`, `created_at`
            FROM `5_priv_admin_activity_log` WHERE `action` LIKE 'iface\\_%' ORDER BY `id` DESC LIMIT 300");
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = json_decode((string) ($r['details'] ?? ''), true);
            $d = is_array($d) ? $d : [];
            $ifaces = $d['interfaces'] ?? '';
            $rows[] = [
                'id' => (int) $r['id'], 'user_id' => $r['user_id'] === null ? null : (int) $r['user_id'],
                'username' => (string) ($r['username'] ?? ''), 'action' => (string) $r['action'],
                'interfaces' => is_array($ifaces) ? implode(', ', $ifaces) : (string) $ifaces,
                'status' => (string) ($d['status'] ?? 'success'), 'ip' => (string) ($r['ip_address'] ?? ''),
                'at' => (string) $r['created_at'], 'error' => (string) ($d['error'] ?? ''), 'record' => (string) ($r['record_id'] ?? ''),
            ];
        }
        $this->json(['success' => true, 'entries' => $rows]);
    }

    private function saveMapping(array $in): void
    {
        $id = (int) ($in['id'] ?? 0);
        $list = static fn ($v): array => array_values(array_filter(array_map('strval', is_array($v) ? $v : []), static fn (string $s): bool => strlen($s) <= 255));
        $err = InterfaceRegistry::saveMappings($id, $list($in['tables'] ?? []), $list($in['files'] ?? []), $list($in['folders'] ?? []), (string) ($in['backup_dir'] ?? ''));
        if ($err !== null) {
            $this->json(['success' => false, 'message' => $err], 422);
        }
        $i = InterfaceRegistry::find($id);
        ActivityLog::record('iface_mapping_saved', null, (string) $id, [
            'interfaces' => [$i['name'] ?? ''], 'tables' => count($i['tables'] ?? []), 'files' => count($i['files'] ?? []),
            'folders' => count($i['folders'] ?? []), 'status' => 'success',
        ]);
        $this->changed('Interface mapping saved', ($_SESSION['user']['username'] ?? '') . ' changed the mapping of ' . ($i['name'] ?? '') . '.');
        $this->json(['success' => true]);
    }

    /** A backup of everything the interfaces chosen map. */
    private function backup(array $in, string $user): void
    {
        $problem = InterfaceBackup::passwordProblem((string) ($in['password'] ?? ''), (string) ($in['password_confirm'] ?? ''));
        if ($problem !== null) {
            $this->json(['success' => false, 'message' => $problem], 422);
        }
        $items = ['tables' => [], 'files' => [], 'folders' => []];
        $names = [];
        $dir = '';
        $ids = array_unique(array_map('intval', (array) ($in['interface_ids'] ?? [])));
        foreach ($ids as $id) {
            $i = InterfaceRegistry::find($id);
            if ($i === null) {
                $this->json(['success' => false, 'message' => 'One of the interfaces chosen no longer exists.'], 404);
            }
            $names[] = $i['name'];
            $dir = $dir !== '' ? $dir : $i['backup_dir'];
            foreach (['tables', 'files', 'folders'] as $k) {
                $items[$k] = array_values(array_unique(array_merge($items[$k], $i[$k])));
            }
        }
        if ($names === []) {
            $this->json(['success' => false, 'message' => 'Choose at least one interface.'], 422);
        }
        $res = InterfaceBackup::create($items, (string) $in['password'], $names, $user, $dir);
        if (!$res['ok']) {
            ActivityLog::record('iface_failed', null, null, ['interfaces' => $names, 'how' => 'backup', 'status' => 'failure', 'error' => $res['error']]);
            $this->json(['success' => false, 'message' => 'The backup was not made: ' . $res['error']], 500);
        }
        foreach ($ids as $id) {
            InterfaceRegistry::touch($id, 'last_backup_at');
        }
        ActivityLog::record('iface_backup_created', null, (string) $res['id'], ['interfaces' => $names, 'file' => $res['file'], 'status' => 'success']);
        $this->changed('Interface backup created', "{$user} backed up " . implode(', ', $names) . '.');
        $this->json(['success' => true, 'id' => $res['id'], 'file' => $res['file'], 'size' => $res['size'], 'sha256' => $res['sha256']]);
    }

    private function download(int $id): void
    {
        $b = InterfaceBackup::pathOf($id);
        if ($b === null) {
            ActivityLog::record('iface_failed', null, (string) $id, ['how' => 'download', 'status' => 'failure', 'error' => 'not found']);
            $this->json(['success' => false, 'message' => 'That backup file is no longer on the server.'], 404);
        }
        ActivityLog::record('iface_backup_downloaded', null, (string) $id, ['interfaces' => $b['interfaces'], 'file' => $b['file'], 'status' => 'success']);
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $b['file'] . '"');
        header('Content-Length: ' . filesize($b['path']));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        readfile($b['path']);
        exit;
    }

    private function submit(array $in, string $user): void
    {
        $picked = [
            'tables' => (array) ($in['tables'] ?? []), 'files' => (array) ($in['files'] ?? []), 'folders' => (array) ($in['folders'] ?? []),
        ];
        $check = InterfaceCleanup::checkPicked((array) ($in['interface_ids'] ?? []), $picked);
        if ($check['error'] !== null) {
            $this->json(['success' => false, 'message' => $check['error']], 422);
        }
        $repeat = (string) ($in['repeat'] ?? '');
        $res = InterfaceCleanup::submit($check['items'], $check['interfaces'], $user, $repeat, (string) ($in['run_at'] ?? ''),
            (string) ($in['password'] ?? ''), (string) ($in['password_confirm'] ?? ''));
        if ($res['error'] !== null) {
            $this->json(['success' => false, 'message' => $res['error']], 422);
        }
        $names = array_column($check['interfaces'], 'name');
        ActivityLog::record($res['status'] === 'scheduled' ? 'iface_cleanup_scheduled' : 'iface_cleanup_requested', null, (string) $res['id'], [
            'interfaces' => $names, 'tables' => $check['items']['tables'], 'files' => $check['items']['files'],
            'folders' => $check['items']['folders'], 'repeat' => $repeat ?: null, 'run_at' => $in['run_at'] ?? null, 'status' => 'success',
        ]);
        $this->changed('Cleanup ' . $res['status'], "{$user} made cleanup request #{$res['id']} for " . implode(', ', $names) . '.');
        $this->json(['success' => true, 'id' => $res['id'], 'status' => $res['status']]);
    }

    private function process(array $in, string $user): void
    {
        $this->needWord($in, 'DELETE');
        $password = (string) ($in['password'] ?? '');
        $problem = InterfaceBackup::passwordProblem($password, (string) ($in['password_confirm'] ?? ''));
        if ($problem !== null) {
            $this->json(['success' => false, 'message' => $problem], 422);
        }
        $res = InterfaceCleanup::process((int) ($in['id'] ?? 0), $password, $user);
        $this->finish($res, 'Cleanup processed');
    }

    /** The destructive actions: the word must be typed. */
    private function needWord(array $in, string $word): void
    {
        if (strtoupper(trim((string) ($in['confirm_text'] ?? ''))) !== $word) {
            $this->json(['success' => false, 'message' => "Type {$word} to confirm."], 422);
        }
    }

    private function finish(array $res, string $title): void
    {
        if ($res['ok']) {
            $this->changed($title, (string) $res['message']);
        }
        $this->json(['success' => (bool) $res['ok'], 'message' => (string) $res['message']], $res['ok'] ? 200 : 422);
    }

    /** Other open consoles refresh their Interface Manager. */
    private function changed(string $title, string $message): void
    {
        EventBroadcaster::publish('admin_interfaces_changed', $title, $message, ['action' => 'interfaces']);
    }

    /** @return array<string, mixed> a POST's fields, CSRF checked */
    private function post(): array
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->json(['success' => false, 'message' => 'Method not allowed.'], 405);
        }
        $in = $_POST;
        $raw = (string) file_get_contents('php://input');
        if ($raw !== '' && str_contains((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
            $decoded = json_decode($raw, true);
            $in = is_array($decoded) ? $decoded : [];
        }
        if (!AccessCsrf::verifyInput($in)) {
            $this->json(['success' => false, 'message' => 'Your session expired. Please refresh and try again.'], 403);
        }
        return $in;
    }

    private function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data);
        exit;
    }
}
