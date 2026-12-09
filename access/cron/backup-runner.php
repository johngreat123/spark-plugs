<?php

declare(strict_types=1);

/**
 * Runs the backup schedules that are due (Admin console → Backup →
 * Scheduled backups), and the Interface Manager's scheduled cleanups and
 * purges (InterfaceCleanup::runDue()). The server's cron starts it every 5 minutes:
 *
 *   cPanel → Cron Jobs → Common settings "Once Per Five Minutes" (*\/5 * * * *),
 *   command:  php /home/<account>/public_html/atl/access/cron/backup-runner.php
 *
 * The Backup tab shows the exact line for this server. Run by hand to see
 * what it does:  php access/cron/backup-runner.php
 *
 * Command line only: a web request is refused (and access/cron/.htaccess
 * refuses it before PHP is reached).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Command line only.\n");
}

require_once __DIR__ . '/../../core/Debug.php';
require_once __DIR__ . '/../../core/Database.php';
require_once __DIR__ . '/../models/BackupSchedule.php';
require_once __DIR__ . '/../models/InterfaceCleanup.php';
require_once __DIR__ . '/../models/DbRestore.php';

@set_time_limit(0);
ini_set('memory_limit', '512M');
$_SESSION = ['user' => ['id' => null, 'username' => 'scheduler', 'role' => 'system']];

$log = static function (string $line): void {
    echo '[' . date('Y-m-d H:i:s') . '] ' . $line . "\n";
};

try {
    $ran = BackupSchedule::runDue($log);
    $log($ran === 0 ? 'Nothing due.' : "{$ran} scheduled backup" . ($ran === 1 ? '' : 's') . ' run.');
    // Interface Manager (2026-12-09): scheduled cleanups whose time has come,
    // and what cleanups set aside once their grace period is over.
    $done = InterfaceCleanup::runDue($log);
    if ($done > 0) {
        $log("{$done} Interface Manager job" . ($done === 1 ? '' : 's') . ' run.');
    }
    // Database restores (2026-12-09): the tables they set aside, after the grace period.
    DbRestore::purgeDue($log);
    exit(0);
} catch (Throwable $e) {
    $log('Runner failed: ' . $e->getMessage());
    exit(1);
}
