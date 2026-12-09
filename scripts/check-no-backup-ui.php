<?php

declare(strict_types=1);

/**
 * Keeps backups out of the business screens (2026-12-09).
 *
 * Supplementary, Plug Master, Prefixes, MAYT, Trim, Incomplete VINs,
 * plugdetails, Apref and every subtab, now and later, live in js/ and
 * views/. None of them may call the backup or Interface Manager APIs or
 * draw their screens: those belong to the admin console (access/) only.
 *
 *   php scripts/check-no-backup-ui.php      exit 0 clean, 1 with the lines found
 *
 * scripts/build-deploy.php runs it and stops when it fails.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = (string) realpath(__DIR__ . '/..');
$patterns = [
    '#/api/access/backup#',
    '#/api/access/interfaces#',
    '#\bAccessBackup\b#',
    '#\bAccessInterfaces\b#',
    '#access-backup\.js|access-interfaces\.js#',
    '#Backup Manager|Scheduler Manager#',
    "#addEventListener\\(\\s*'admin_backup_complete'#",
];
$found = [];
foreach (['js', 'views'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!preg_match('/\.(js|php|html)$/', $f->getFilename())) {
            continue;
        }
        foreach (file($f->getPathname()) ?: [] as $n => $line) {
            foreach ($patterns as $p) {
                if (preg_match($p, $line)) {
                    $found[] = substr($f->getPathname(), strlen($root) + 1) . ':' . ($n + 1) . '  ' . trim(mb_substr($line, 0, 140));
                    break;
                }
            }
        }
    }
}
if ($found !== []) {
    fwrite(STDERR, "Backup screens or calls found in the business screens (they belong in access/ only):\n  " . implode("\n  ", $found) . "\n");
    exit(1);
}
echo "No backup screens in the business screens.\n";
exit(0);
