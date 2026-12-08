<?php
declare(strict_types=1);

/**
 * Minimal .env loader — no Composer dependency, matches the project's
 * "no framework" philosophy. Parses KEY=VALUE lines into $_ENV.
 *
 * Usage (once, at the very top of index.php, before Database is touched):
 *
 *     require_once __DIR__ . '/core/Env.php';
 *     Env::load(__DIR__ . '/config/.env');
 */
final class Env
{
    private static bool $loaded = false;

    public static function load(string $path): void
    {
        if (self::$loaded) {
            return; // idempotent — safe to call from more than one entry point
        }

        if (!is_file($path)) {
            // Fail loudly in dev, but never leak the path in a public response.
            error_log("Env::load — missing env file at: {$path}");
            throw new RuntimeException(
                'Configuration file missing. Copy config/.env.example to config/.env and fill in your values.'
            );
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (!str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);

            // Strip matching surrounding quotes, e.g. DB_PASS="my pass"
            if (strlen($value) >= 2) {
                $first = $value[0];
                $last = $value[strlen($value) - 1];
                if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                    $value = substr($value, 1, -1);
                }
            }

            if ($key === '') {
                continue;
            }

            // This file is the source of truth for every key it defines, set
            // fresh into $_ENV on every request rather than only if nothing
            // got there first. XAMPP's Apache runs every site under htdocs
            // as threads of one shared process, and putenv() mutates that
            // whole process's environment, not just the current request's —
            // a sibling site's own bootstrap calling putenv('DB_NAME=...')
            // (confirmed: C:\xampp\htdocs\krobodan\app\Core\env.php does
            // exactly this) leaks straight into this app's very next
            // request if get() below ever prefers getenv() over this file.
            // Real deployment config already goes through which .env FILE
            // gets loaded (local vs production), never through ambient host
            // env vars, so nothing legitimate here depends on the old
            // defer-to-getenv() behaviour.
            //
            // No putenv(): for the same reason it would hand this app's
            // DB_PASS and APP_ENC_KEY to every sibling site in that process.
            // Nothing here reads getenv() for a key this file defines.
            $_ENV[$key] = $value;
        }

        self::$loaded = true;
    }

    /**
     * Which .env this server uses (2026-12-07). Outside the web root first,
     * so the file holding the database password and APP_ENC_KEY is never
     * under a folder Apache serves:
     *
     *   1. ATL_ENV_FILE, an absolute path set by the host (cPanel's
     *      environment, or SetEnv in a server config);
     *   2. atl_private/.env one folder above the site's folder
     *      (/home/<account>/atl_private/.env for a site in public_html),
     *      then two folders above (a site in public_html/<folder>);
     *   3. core/.env, beside the code - kept for this PC and for a server
     *      not moved yet (the Security page warns about it on a live host).
     *
     * A candidate inside the web root (DOCUMENT_ROOT) is skipped.
     */
    public static function path(): string
    {
        $docRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? '')) ?: '';
        $outside = static function (string $p) use ($docRoot): bool {
            $real = realpath($p);
            if ($real === false || !is_file($real) || !is_readable($real)) {
                return false;
            }
            if ($docRoot === '') {
                return true;
            }
            $a = str_replace('\\', '/', strtolower($real));
            $b = rtrim(str_replace('\\', '/', strtolower($docRoot)), '/') . '/';
            return !str_starts_with($a, $b);
        };
        $set = (string) ($_SERVER['ATL_ENV_FILE'] ?? getenv('ATL_ENV_FILE') ?: '');
        if ($set !== '' && $outside($set)) {
            return $set;
        }
        $app = dirname(__DIR__);
        foreach ([dirname($app) . '/atl_private/.env', dirname($app, 2) . '/atl_private/.env'] as $p) {
            if ($outside($p)) {
                return $p;
            }
        }
        return __DIR__ . '/.env';
    }

    /** True when path() fell back to core/.env, inside the site's folder. */
    public static function insideApp(): bool
    {
        return realpath(self::path()) === realpath(__DIR__ . '/.env');
    }

    /** Read a value with an optional default. */
    public static function get(string $key, ?string $default = null): ?string
    {
        // $_ENV first: this app's own .env, reloaded fresh every request,
        // so it can never be a stale or another site's leaked value.
        // getenv() is only the fallback, for a key this app's own .env
        // doesn't define at all.
        if (array_key_exists($key, $_ENV)) {
            return $_ENV[$key];
        }
        $value = getenv($key);
        return $value === false ? $default : $value;
    }

    /** Read a value and fail hard if it's missing — use for required secrets. */
    public static function require(string $key): string
    {
        $value = self::get($key);
        if ($value === null || $value === '') {
            throw new RuntimeException("Missing required environment variable: {$key}");
        }
        return $value;
    }
}