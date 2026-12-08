<?php

declare(strict_types=1);

require_once __DIR__ . '/SecuritySettings.php';

/**
 * Security headers on every response index.php makes (2026-12-07). Sent
 * from PHP so they hold where the host has no mod_headers; .htaccess sets
 * the same ones for the files Apache serves itself.
 *
 * The Content Security Policy follows the `csp` mode on the Security page:
 * monitor sends it report-only (the browser reports what it would refuse to
 * /api/security/csp-report and refuses nothing); enforce makes the browser
 * refuse it. Every script is a file since 2026-11-26, so script-src is
 * 'self' alone. Styles keep 'unsafe-inline': the consoles set style=""
 * attributes throughout, which carry no script.
 */
final class SecurityHeaders
{
    public static function send(): void
    {
        if (PHP_SAPI === 'cli' || headers_sent()) {
            return;
        }
        header_remove('X-Powered-By');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        header('Cross-Origin-Opener-Policy: same-origin');
        if (self::isHttps()) {
            // No includeSubDomains (2026-12-07): ATL shares its domain with
            // another site (apsparkplugs.com, ATL in quickfix/), and the
            // browser would keep that rule for the whole domain for a year.
            header('Strict-Transport-Security: max-age=31536000');
        }

        // Every page and API answer is per user: no copy is kept anywhere
        // (2026-12-07). The LiteSpeed header stops the host's page cache (the
        // main site's LiteSpeed Cache rules reach into quickfix/) from storing
        // ATL's pages and serving them to someone else. A route that wants
        // otherwise sets its own Cache-Control after this.
        header('Cache-Control: no-store, private');
        header('X-LiteSpeed-Cache-Control: no-cache');

        $mode = 'monitor';
        try {
            $mode = SecuritySettings::mode('csp');
        } catch (\Throwable $e) {
        }
        if ($mode === 'off') {
            return;
        }
        header(($mode === 'enforce' ? 'Content-Security-Policy: ' : 'Content-Security-Policy-Report-Only: ') . self::policy());
    }

    public static function policy(): string
    {
        // Sent before index.php defines APP_BASE_PATH: the folder of index.php.
        $base = defined('APP_BASE_PATH') ? APP_BASE_PATH
            : rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self'",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob:",
            "font-src 'self' data:",
            "connect-src 'self'",
            "worker-src 'self' blob:",
            "frame-src 'self' blob:",
            "frame-ancestors 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "object-src 'none'",
            'report-uri ' . $base . '/api/security/csp-report',
        ]);
    }

    public static function isHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    }

    /**
     * This PC rather than a live host: the browser and server are the same
     * machine, or the site is addressed as localhost. APP_DEBUG is obeyed
     * only here.
     */
    public static function isLocal(): bool
    {
        if (PHP_SAPI === 'cli') {
            return true;
        }
        $host = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '')));
        $host = trim($host, '[]');
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $localHost = in_array($host, ['localhost', '127.0.0.1', '::1'], true) || str_ends_with($host, '.localhost') || str_ends_with($host, '.test');
        $localRemote = in_array($remote, ['127.0.0.1', '::1'], true);
        return $localHost && $localRemote;
    }
}
