<?php

declare(strict_types=1);

/**
 * Deletes 5_login_attempt rows older than 24 hours (2026-12-07). The sign-in
 * pages already do this on about one failed attempt in 50, so this is only
 * needed as a cron job if you want it on a schedule. Command line only:
 *
 *   php /home/<account>/public_html/scripts/cleanup-login-attempts.php
 *
 * cPanel > Cron Jobs, once an hour:
 *   0 * * * * /usr/local/bin/php /home/<account>/public_html/scripts/cleanup-login-attempts.php >/dev/null 2>&1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../access/models/LoginThrottle.php';

$n = LoginThrottle::cleanup();
echo '5_login_attempt: ' . $n . " old row(s) deleted.\n";
