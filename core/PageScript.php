<?php

declare(strict_types=1);

/**
 * A page's own settings, sent as a script the page loads by address
 * (/app-config.js for the workflow console, /access/config.js for the admin
 * console) instead of written into the page (user, 2026-11-26: "let them be
 * referenced simple like <script src=...>").
 *
 * They are this session's own (its username, CSRF token, the tabs its role
 * may see), so the answer is:
 *  - never kept by the browser or a proxy (no-store);
 *  - for this site's own pages only: another site's <script src> pointing
 *    here is refused (Sec-Fetch-Site), and modern browsers will not hand it
 *    over to another site either (Cross-Origin-Resource-Policy). The session
 *    cookie is SameSite=Lax as well, so such a request is not signed in.
 */
final class PageScript
{
    /** Headers for a settings script; ends the request when another site asks. */
    public static function begin(): void
    {
        header('Content-Type: application/javascript; charset=utf-8');
        header('Cache-Control: no-store, private');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');
        header('Cross-Origin-Resource-Policy: same-origin');

        // Sent by every current browser. Absent (an old browser) is let through:
        // the SameSite cookie still keeps another site's request signed out.
        $site = strtolower((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
        if ($site !== '' && $site !== 'same-origin' && $site !== 'none') {
            http_response_code(403);
            echo "/* refused: this script belongs to this site's own pages */\n";
            exit;
        }
    }

    /**
     * Signed out, blocked or ended elsewhere: the page goes to the sign-in
     * page instead (a script answered with an error status would not run).
     */
    public static function redirect(string $path): never
    {
        $base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
        echo 'window.location.replace(' . json_encode($base . $path, JSON_UNESCAPED_SLASHES) . ");\n";
        exit;
    }

    /** One JavaScript value. */
    public static function value(mixed $v): string
    {
        return (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }
}
