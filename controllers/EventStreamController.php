<?php

declare(strict_types=1);

require_once __DIR__ . '/../core/EventBroadcaster.php';
require_once __DIR__ . '/../core/AppBuild.php';
require_once __DIR__ . '/../models/AppGuard.php';
require_once __DIR__ . '/../access/models/Permission.php';

/**
 * The live update stream (Server-Sent Events) both consoles keep open: new
 * events from EventBroadcaster as they are published, filtered to what the
 * signed-in user may see, and the current build id so an open console knows
 * when new files were uploaded (AppBuild). The number of streams open at
 * once is limited per user and per address with MySQL named locks.
 */
final class EventStreamController
{
    /**
     * Event types every signed-in user may receive: the workflow console's
     * own "someone saved a record" notices. Everything else on the bus —
     * admin_activity, admin_backup_complete, security_alert — describes who
     * did what across the whole system, and goes only to sessions that could
     * read the same thing in the Activity Log tab.
     */
    private const PUBLIC_TYPES = ['record_saved', 'record_updated', 'system_notice', 'lookups_changed'];

    /**
     * The record tables a write can change, ignoring case. Any event about one
     * of them is also sent to every session as a bare `data_changed` — no
     * VIN, no username, nothing but that something changed — so each open
     * console drops the searches it has kept (workflow-console.js'
     * cachedJson) and the next one reads what is there now.
     */
    private const DATA_TABLES = ['3v_supplementary', '3p_plugmaster', 'prefixes', 'vehicleprices', '5_plugdetails', '3p_priceshistory', '3v_mayt', '5_vin_process_tracking', 'plugdetails', 'apref', 'oems'];

    /** A backup's news: shown in the admin console only. @param array<string, mixed> $ev */
    private static function isBackupEvent(string $type, array $ev): bool
    {
        $action = (string) ($ev['payload']['action'] ?? '');
        return $type === 'admin_backup_complete' || str_starts_with($action, 'backup');
    }

    /**
     * Handle Server-Sent Events (SSE) stream.
     */
    public function stream(): void
    {
        // The session is read (and checked) before its write lock is let go.
        // This stream used to be open to anyone with the URL, from any
        // origin, and carried VINs, usernames, backup file names and
        // security alerts.
        $user = AppGuard::requireAuth();
        $seesAdminEvents = Permission::can(
            (string) ($user['role'] ?? ''),
            'activity_log',
            isset($user['id']) ? (int) $user['id'] : null
        );

        // Backup news (2026-12-09) goes only to the admin console's stream
        // (?console=admin): the business screens never show backups.
        $adminConsole = (string) ($_GET['console'] ?? '') === 'admin';

        // Close session write lock immediately to prevent blocking concurrent PHP requests
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        // Open streams are capped (2026-12-07): each holds a PHP worker for
        // its 25 seconds, and a host has few. Held as file locks, so a slot
        // frees itself when the request ends, however it ends.
        $slots = [];
        foreach ([['u' . (int) ($user['id'] ?? 0), self::MAX_PER_USER], ['ip' . (string) ($_SERVER['REMOTE_ADDR'] ?? ''), self::MAX_PER_IP]] as [$key, $max]) {
            $slot = self::takeSlot($key, $max);
            if ($slot === null) {
                require_once __DIR__ . '/../core/SecurityEvent.php';
                SecurityEvent::record('sse_limit', 'low', ['limit' => $max, 'per' => $key[0] === 'u' ? 'account' : 'address'], 'blocked');
                http_response_code(429);
                header('Content-Type: text/event-stream; charset=utf-8');
                header('Cache-Control: no-cache');
                // The browser tries again after `retry`, by when a slot is free.
                echo "retry: 30000\n\n";
                exit;
            }
            $slots[] = $slot;
        }

        // Set SSE response headers
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache, no-transform');
        header('Connection: keep-alive');
        header('X-Accel-Buffering: no');

        // Turn off all output buffering
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        ob_implicit_flush(true);

        // Determine starting event ID
        $lastEventId = (string) ($_SERVER['HTTP_LAST_EVENT_ID'] ?? $_GET['lastEventId'] ?? '');
        if ($lastEventId === '') {
            $lastEventId = null;
        }

        // Initial handshake event. `build` is the console files the server
        // holds now (AppBuild) — null while an upload is still landing — so a
        // page loaded before new files went up learns of them on reconnect.
        $build = AppBuild::current();
        $sentBuild = $build['settled'] ? $build['id'] : null;
        $initData = [
            'status'    => 'connected',
            'timestamp' => time(),
            'time_fmt'  => date('H:i:s'),
            'message'   => 'Real-time workflow event stream active',
            'build'     => $sentBuild,
        ];
        echo "event: connected\n";
        echo 'data: ' . json_encode($initData, JSON_UNESCAPED_UNICODE) . "\n\n";
        flush();

        // Max execution timeout for this stream loop iteration (25 seconds)
        // Browsers automatically reconnect when the stream closes, ensuring low resource usage
        $startTime = time();
        $maxDuration = 25;

        while (time() - $startTime < $maxDuration) {
            if (connection_aborted()) {
                break;
            }

            $newEvents = EventBroadcaster::getEventsSince($lastEventId);
            $sent = false;

            foreach ($newEvents as $ev) {
                // Advanced past every event, delivered or not. Filtered events
                // still sit in the table, and a cursor that stopped at them
                // would fetch the same page forever once 25 had piled up.
                $lastEventId = (string) ($ev['id'] ?? '');

                $type = (string) ($ev['type'] ?? 'message');
                $table = strtolower((string) ($ev['payload']['table_name'] ?? ''));
                if (in_array($table, self::DATA_TABLES, true)) {
                    echo "event: data_changed\n";
                    echo 'data: ' . json_encode(['table' => $table]) . "\n\n";
                    flush();
                    $sent = true;
                }
                // A notification (NotificationController::announce()) goes to
                // its recipient only, or to everyone when it has none - and
                // not to admin sessions it is not for. It carries no text.
                if ($type === 'user_notification') {
                    $to = $ev['payload']['recipient_id'] ?? null;
                    if ($to !== null && (int) $to !== (int) ($user['id'] ?? 0)) {
                        continue;
                    }
                    echo "id: {$lastEventId}\n";
                    echo "event: user_notification\n";
                    echo 'data: ' . json_encode(['notification_id' => $ev['payload']['notification_id'] ?? null, 'actor' => $ev['payload']['actor'] ?? ''], JSON_UNESCAPED_UNICODE) . "\n\n";
                    flush();
                    $sent = true;
                    continue;
                }
                if (!$seesAdminEvents && !in_array($type, self::PUBLIC_TYPES, true)) {
                    continue;
                }
                if (!$adminConsole && self::isBackupEvent($type, $ev)) {
                    continue;
                }

                echo "id: {$lastEventId}\n";
                echo "event: {$type}\n";
                echo 'data: ' . json_encode($ev, JSON_UNESCAPED_UNICODE) . "\n\n";
                flush();
                $sent = true;
            }

            // New console files uploaded mid-stream: said as soon as the last
            // of them has settled, not at the next reconnect.
            if ((time() - $startTime) % 5 === 0) {
                $build = AppBuild::current();
                if ($build['settled'] && $build['id'] !== $sentBuild) {
                    $sentBuild = $build['id'];
                    echo "event: app_updated\n";
                    echo 'data: ' . json_encode(['build' => $sentBuild]) . "\n\n";
                    flush();
                    $sent = true;
                }
            }

            if (!$sent) {
                // Heartbeat ping comment to keep TCP connection warm
                echo ": ping " . time() . "\n\n";
                flush();
            }

            // Sleep 1 second before checking next events
            sleep(1);
        }

        foreach ($slots as $name) {
            self::releaseSlot($name);
        }
        exit;
    }

    /** Open streams at once: per account (tabs), per address (an office shares one). */
    private const MAX_PER_USER = 6;
    private const MAX_PER_IP = 40;

    /**
     * A slot is a MySQL named lock (GET_LOCK), held by this request's database
     * connection and freed when the request ends, however it ends. Lock files
     * in storage/cache/sse until 2026-12-07. Named for this database, as the
     * MySQL server is shared with other sites.
     *
     * @return string|null the lock held ('' when the database cannot be asked:
     *                     no limit rather than no stream), or null when all
     *                     $max are taken
     */
    private static function takeSlot(string $key, int $max): ?string
    {
        try {
            $pdo = Database::connection()->pdo;
            $base = 'atl_sse_' . substr(sha1((string) Env::get('DB_NAME', '') . '|' . __DIR__ . '|' . $key), 0, 20) . '_';
            $stmt = $pdo->prepare('SELECT GET_LOCK(:n, 0)');
            for ($i = 0; $i < $max; $i++) {
                $stmt->execute(['n' => $base . $i]);
                if ((int) $stmt->fetchColumn() === 1) {
                    return $base . $i;
                }
            }
            return null;
        } catch (\Throwable $e) {
            return '';
        }
    }

    private static function releaseSlot(string $name): void
    {
        if ($name === '') {
            return;
        }
        try {
            Database::connection()->pdo->prepare('SELECT RELEASE_LOCK(:n)')->execute(['n' => $name]);
        } catch (\Throwable $e) {
        }
    }
}
