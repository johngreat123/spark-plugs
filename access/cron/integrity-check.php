<?php

declare(strict_types=1);

/**
 * File integrity check, for the server's cron (2026-12-07). Command line only.
 *
 * cPanel > Cron Jobs, every 15 minutes:
 *
 *   * /15 * * * * php /home/<account>/public_html/access/cron/integrity-check.php >/dev/null 2>&1
 *
 * (no space between * and /15). Compares every .php, .js and .htaccess file
 * with deploy-manifest.json and looks for PHP files in storage/ and the asset
 * folders (access/models/IntegrityCheck.php). Findings are a critical security
 * event: a toast in the consoles and, when set up, the alert webhook.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../models/IntegrityCheck.php';

$s = IntegrityCheck::run('cron');
$line = sprintf(
    "%s integrity: %s (%d files; changed %d, added %d, missing %d, stray PHP %d)%s\n",
    date('Y-m-d H:i:s'),
    $s['ok'] ? 'ok' : 'FINDINGS',
    $s['files'],
    count($s['changed']),
    count($s['added']),
    count($s['missing']),
    count($s['stray_php']),
    $s['manifest'] ? '' : ' - no deploy-manifest.json: accept a baseline on the Security page'
);
echo $line;
exit($s['ok'] ? 0 : 1);
