<?php

declare(strict_types=1);

/**
 * Silent backups (2026-12-09): a due schedule is carried on after a user's
 * save, without the user waiting or seeing anything.
 *
 * index.php calls watch() for every request. For a write (POST, PUT, PATCH,
 * DELETE under /api/) it registers afterWrite(), which runs once the
 * response is complete:
 *   1. the answer had an error (4xx/5xx): nothing;
 *   2. nothing is due (storage/backups/.next-due, one small file): nothing;
 *   3. the response is handed to the browser and the connection closed
 *      (fastcgi_finish_request / litespeed_finish_request), the session
 *      released; where the server has neither, nothing runs here and the
 *      cron does the work, since otherwise the user would wait;
 *   4. under the scheduler's lock (skipped if the cron or another request
 *      holds it), a few seconds of the queued backup (BackupSchedule::pumpOnce).
 * Errors go to the PHP error log and the schedule's status, never to the user.
 * No table of its own: .next-due and .trigger.json are files.
 */
final class BackupTrigger
{
    /** Seconds of backup work per request. */
    private const BUDGET = 3.0;

    /** Routes that never start backup work. */
    private const SKIP = ['/api/access/backup/', '/api/events/', '/api/sse', '/api/auth', '/login', '/logout'];

    public static function watch(string $route): void
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true) || !str_starts_with($route, '/api/')) {
            return;
        }
        foreach (self::SKIP as $prefix) {
            if (str_starts_with($route, $prefix)) {
                return;
            }
        }
        register_shutdown_function([self::class, 'afterWrite']);
    }

    /** How this server can run work after answering: fastcgi, litespeed, or none. */
    public static function mode(): string
    {
        if (function_exists('fastcgi_finish_request')) {
            return 'fastcgi';
        }
        if (function_exists('litespeed_finish_request')) {
            return 'litespeed';
        }
        return 'none';
    }

    public static function afterWrite(): void
    {
        try {
            $code = http_response_code();
            if (is_int($code) && $code >= 400) {
                return;
            }
            $err = error_get_last();
            if ($err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                return;
            }
            require_once __DIR__ . '/BackupSchedule.php';
            if (!BackupSchedule::maybeDue()) {
                return;
            }
            $mode = self::mode();
            if ($mode === 'none') {
                self::note('none', 'skipped');
                return;
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            ignore_user_abort(true);
            $mode === 'fastcgi' ? fastcgi_finish_request() : litespeed_finish_request();
            @set_time_limit(300);

            if (!BackupSchedule::lock()) {
                self::note($mode, 'busy');
                return;
            }
            try {
                $r = BackupSchedule::pumpOnce(self::BUDGET);
                self::note($mode, $r);
            } finally {
                BackupSchedule::writeNextDue();
                BackupSchedule::unlock();
            }
        } catch (Throwable $e) {
            error_log('BackupTrigger - ' . $e->getMessage());
        }
    }

    private static function file(): string
    {
        require_once __DIR__ . '/BackupCrypt.php';
        return BackupCrypt::dir() . '/.trigger.json';
    }

    private static function note(string $mode, string $result): void
    {
        @file_put_contents(self::file(), json_encode(['at' => date('Y-m-d H:i:s'), 'mode' => $mode, 'result' => $result]), LOCK_EX);
    }

    /** The last background check, for Monitoring. @return array<string, mixed> */
    public static function status(): array
    {
        $raw = @file_get_contents(self::file());
        $last = $raw !== false ? json_decode($raw, true) : null;
        return ['mode' => self::mode(), 'last' => is_array($last) ? $last : null];
    }
}
