<?php

declare(strict_types=1);

require_once __DIR__ . '/Env.php';

/**
 * Server errors, made visible in the browser console while debugging.
 *
 * The models catch their own database errors and fall back to an empty
 * answer, so a missing table or column used to look exactly like "no
 * records" — nothing on screen, nothing in the console. Every such catch now
 * reports here instead:
 *
 *  - always: the error goes to PHP's error log (on GoDaddy, the `error_log`
 *    file next to index.php, or cPanel > Metrics > Errors);
 *  - with APP_DEBUG=1 in core/.env: the same errors ride back on the JSON
 *    response as `debug`, and workflow-console.js prints them with
 *    console.error. A PHP fatal error or uncaught exception on an /api/
 *    route comes back as JSON with the message, file and line too.
 *
 * APP_DEBUG is off unless set: error text names tables, columns and file
 * paths, which is for whoever is fixing the site, not for every user of it.
 * Switch it off again once things work.
 */
final class Debug
{
    /** @var array<int, array{where:string, error:string}> */
    private static array $errors = [];

    public static function enabled(): bool
    {
        $v = strtolower(trim((string) Env::get('APP_DEBUG', '0')));
        if (!in_array($v, ['1', 'true', 'on', 'yes'], true)) {
            return false;
        }
        // Obeyed only on this PC (2026-12-07): on a live host APP_DEBUG=1 is
        // ignored, and logged once a day, so a .env copied up from a
        // development PC never puts table names and file paths in answers.
        require_once __DIR__ . '/SecurityHeaders.php';
        if (SecurityHeaders::isLocal()) {
            return true;
        }
        self::reportForcedOff();
        return false;
    }

    private static bool $reported = false;

    private static function reportForcedOff(): void
    {
        if (self::$reported) {
            return;
        }
        self::$reported = true;
        try {
            // Once a day, noted in the database (no stamp file since 2026-12-07).
            require_once __DIR__ . '/AppState.php';
            if (!AppState::claim('debug_forced_off', 86400)) {
                return;
            }
            require_once __DIR__ . '/SecurityEvent.php';
            SecurityEvent::record('debug_forced_off', 'high', ['note' => 'APP_DEBUG=1 in .env on a live host; ignored. Set APP_DEBUG=0.']);
        } catch (\Throwable $e) {
        }
    }

    public static function record(string $where, \Throwable $e): void
    {
        $msg = $e->getMessage();
        error_log($where . ': ' . $msg);
        self::$errors[] = ['where' => $where, 'error' => $msg];

        // "Table doesn't exist" is only half an answer without what does
        // exist — the live database may carry an older or differently-cased
        // name. Listed once per request, and only while debugging.
        if (self::$tablesListed || !self::enabled() || !str_contains($msg, '42S02')) {
            return;
        }
        self::$tablesListed = true;
        try {
            require_once __DIR__ . '/Database.php';
            $names = Database::connection()->pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN);
            self::$errors[] = ['where' => 'Tables in this database', 'error' => implode(', ', $names)];
        } catch (\Throwable $ignored) {
            // The table list is a hint; failing to get it changes nothing.
        }
    }

    private static bool $tablesListed = false;

    /**
     * Adds `debug` to a JSON response when debugging is on and anything was
     * recorded during this request.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function attach(array $data): array
    {
        if (self::$errors !== [] && self::enabled()) {
            $data['debug'] = self::$errors;
        }
        return $data;
    }

    /**
     * For /api/ routes: an uncaught exception or fatal error answers as JSON
     * rather than an HTML error page the client can't parse — with the
     * details when debugging, a plain message otherwise.
     */
    public static function registerApiHandlers(): void
    {
        ini_set('display_errors', '0');

        set_exception_handler(static function (\Throwable $e): void {
            error_log('Uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            self::fail($e->getMessage(), $e->getFile(), $e->getLine());
        });

        register_shutdown_function(static function (): void {
            $err = error_get_last();
            if ($err === null || !in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                return;
            }
            self::fail((string) $err['message'], (string) $err['file'], (int) $err['line']);
        });
    }

    private static function fail(string $message, string $file, int $line): void
    {
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        $out = ['success' => false, 'message' => 'Server error.'];
        if (self::enabled()) {
            $out['debug'] = array_merge(self::$errors, [[
                'where' => basename($file) . ':' . $line,
                'error' => $message,
            ]]);
        }
        echo json_encode($out);
    }
}
