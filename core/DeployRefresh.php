<?php

declare(strict_types=1);

require_once __DIR__ . '/AppState.php';

/**
 * After a new zip is uploaded (user, 2026-12-07: "i have uploaded now the
 * current was not updated"): the first request that finds a new
 * deploy-manifest.json - every zip carries a new one - makes the server drop
 * what it still holds of the old files:
 *
 *  - PHP's OPcache: compiled copies of the old .php files. A host that does
 *    not re-check file dates keeps running the old code until it is reset.
 *  - LiteSpeed's page cache: pages stored before ATL said "do not store"
 *    (X-LiteSpeed-Cache-Control: no-cache, SecurityHeaders) stay until they
 *    expire. "X-LiteSpeed-Purge: *" clears them; on the shared domain it also
 *    clears the main site's stored pages once, which LiteSpeed rebuilds on
 *    their next visit. Nothing else of the main site is touched.
 *
 * Once per upload, not per request: the manifest's hash is kept in
 * 5_priv_app_state and only a different one triggers it.
 */
final class DeployRefresh
{
    public static function run(): void
    {
        $manifest = dirname(__DIR__) . '/deploy-manifest.json';
        if (!is_file($manifest)) {
            return; // this PC: no manifest outside the zip
        }
        $hash = (string) @md5_file($manifest);
        if ($hash === '') {
            return;
        }
        $key = 'deploy_seen_' . substr(md5(dirname(__DIR__)), 0, 8);
        if (!AppState::change($key, $hash)) {
            return;
        }
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        if (!headers_sent()) {
            header('X-LiteSpeed-Purge: *');
        }
        error_log('ATL: new upload found (deploy-manifest.json changed) - OPcache reset, LiteSpeed cache purged');
    }
}
