<?php

declare(strict_types=1);

/**
 * Builds the deploy zip (2026-12-07). Command line only:
 *
 *   php scripts/build-deploy.php            doc/deploy/atl_deploy_<YYYYMMDD>.zip
 *                                           + doc/deploy/atl_live_update_<YYYYMMDD>.sql
 *   php scripts/build-deploy.php --list     only lists what would go in
 *
 * What goes in is an ALLOWLIST - the folders and root files the site runs on -
 * never "everything minus some": a file nobody thought about stays out.
 *
 * Left out, always: .env files (the database password and the keys), SQL
 * dumps (except this update's database/atl_live_update_<date>.sql), logs,
 * backups and uploads (storage/ goes as empty folders with its .htaccess;
 * this PC's storage/sessions, storage/events.json and storage/cache are
 * cleared before zipping, and the build stops if any storage file got in),
 * doc/, database/, scripts/ (rotate-keys.php excepted), .git, editor folders,
 * archives, README.md and DOCUMENTATION.md.
 *
 * Stops, writing nothing, when an included folder holds something that looks
 * like a secret (a private key, a stray .env) or a file over 8 MB.
 *
 * Writes deploy-manifest.json - the SHA-256 of every .php, .js, .htaccess and
 * .user.ini in the zip - into the zip and beside it. The Security page's file
 * check (access/models/IntegrityCheck.php) compares the server's files with
 * it, so it must be the one uploaded with this zip.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Backups stay out of the business screens (2026-12-09): no zip otherwise.
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/check-no-backup-ui.php'), $uiCheck);
if ($uiCheck !== 0) {
    fwrite(STDERR, "Build stopped: fix the lines above first.\n");
    exit(1);
}

require_once __DIR__ . '/../access/models/IntegrityCheck.php';

$root = (string) realpath(__DIR__ . '/..');
$listOnly = in_array('--list', $argv, true);
$date = date('Ymd');
$outDir = $root . '/doc/deploy';
$zipPath = $outDir . '/atl_deploy_' . $date . '.zip';
$liveSql = 'database/atl_live_update_' . $date . '.sql';

const INCLUDE_DIRS = ['access', 'controllers', 'core', 'css', 'fonts', 'images', 'js', 'lib', 'models', 'vendor', 'views'];
const INCLUDE_ROOT = ['index.php', '.htaccess', '.user.ini'];
const EXTRA_FILES = ['scripts/rotate-keys.php', 'scripts/cleanup-login-attempts.php', 'storage/.htaccess'];
const EMPTY_DIRS = ['storage', 'storage/backups', 'storage/sessions', 'storage/uploads', 'storage/uploads/supplementary', 'storage/uploads/users'];
const MAX_BYTES = 8 * 1024 * 1024;

/** Never shipped, wherever it is (relative path, lower case, forward slashes). */
function leftOut(string $rel): ?string
{
    $base = basename($rel);
    $checks = [
        'sql dump'      => '/\.(sql|sqlite3?|db)$/',
        'log'           => '/\.log$/',
        'archive'       => '/\.(zip|tar|gz|tgz|7z|rar)$/',
        'backup copy'   => '/\.(bak|backup|old|orig|save|swp|swo|tmp)$|~$/',
        'OS / editor'   => '/(^|\/)(\.ds_store|thumbs\.db|desktop\.ini)$/',
        'docs'          => '/\.md$/',
        // Scratch scripts dropped in the site root (core/Debug.php is real).
        'scratch'       => '/^(test|tmp|temp|scratch|debug|phpinfo)[^\/]*\.php$|(^|\/)(phpinfo|info)\.php$/',
        'migration sql' => '/(^|\/)migration\.sql$/',
    ];
    foreach ($checks as $why => $re) {
        if (preg_match($re, $rel)) {
            return $why;
        }
    }
    if ($base !== '.htaccess' && $base !== '.user.ini' && str_starts_with($base, '.')) {
        return 'dot file';
    }
    return null;
}

/** Looks like a secret: stops the build. */
function secretLike(string $rel): bool
{
    return (bool) preg_match('/(^|\/)\.env(\.|$)|\.(pem|key|p12|pfx|crt|csr)$|(^|\/)id_(rsa|ed25519|ecdsa)|credentials?\.json$|(^|\/)\.htpasswd$/', $rel);
}

$files = [];
$skipped = [];
$stops = [];

$add = static function (string $rel) use ($root, &$files, &$skipped, &$stops): void {
    $abs = $root . '/' . $rel;
    $lower = strtolower($rel);
    if ($lower === 'core/.env') {
        $skipped[$rel] = 'the .env (never shipped)';
        return;
    }
    if (secretLike($lower)) {
        $stops[] = $rel . ' looks like a secret';
        return;
    }
    $why = leftOut($lower);
    if ($why !== null) {
        $skipped[$rel] = $why;
        return;
    }
    $size = (int) filesize($abs);
    if ($size > MAX_BYTES) {
        $stops[] = $rel . ' is ' . round($size / 1048576, 1) . ' MB (over ' . (MAX_BYTES >> 20) . ' MB)';
        return;
    }
    $files[$rel] = $abs;
};

foreach (INCLUDE_DIRS as $dir) {
    if (!is_dir($root . '/' . $dir)) {
        continue;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        /** @var SplFileInfo $f */
        if ($f->isFile()) {
            $add(ltrim(str_replace('\\', '/', substr($f->getPathname(), strlen($root))), '/'));
        }
    }
}
foreach (array_merge(INCLUDE_ROOT, EXTRA_FILES) as $rel) {
    if (is_file($root . '/' . $rel)) {
        $add($rel);
    }
}
// This update's SQL, the one .sql that goes.
if (is_file($root . '/' . $liveSql)) {
    $files[$liveSql] = $root . '/' . $liveSql;
} else {
    fwrite(STDOUT, "note: {$liveSql} not found - no database update in this zip\n");
}
ksort($files);

if ($stops !== []) {
    fwrite(STDERR, "STOPPED, nothing written:\n  - " . implode("\n  - ", $stops) . "\n");
    exit(1);
}

// The manifest: what IntegrityCheck watches, as shipped.
$hashes = [];
foreach ($files as $rel => $abs) {
    if (IntegrityCheck::watched($rel) && !str_starts_with($rel, 'scripts/')) {
        $hashes[$rel] = hash_file('sha256', $abs);
    }
}
ksort($hashes);
$manifest = json_encode([
    'generated_at' => date('Y-m-d H:i:s'),
    'by'           => 'scripts/build-deploy.php',
    'zip'          => basename($zipPath),
    'files'        => $hashes,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

$total = array_sum(array_map('filesize', $files));
fwrite(STDOUT, sprintf("%d files, %.1f MB; %d watched by the file check; %d left out\n", count($files), $total / 1048576, count($hashes), count($skipped)));
$byTop = [];
foreach (array_keys($files) as $rel) {
    $top = str_contains($rel, '/') ? strstr($rel, '/', true) : $rel;
    $byTop[$top] = ($byTop[$top] ?? 0) + 1;
}
foreach ($byTop as $top => $n) {
    fwrite(STDOUT, sprintf("  %-14s %4d\n", $top, $n));
}
if ($skipped !== []) {
    fwrite(STDOUT, "left out:\n");
    foreach ($skipped as $rel => $why) {
        fwrite(STDOUT, "  {$rel}  ({$why})\n");
    }
}
if ($listOnly) {
    foreach (array_keys($files) as $rel) {
        fwrite(STDOUT, '  + ' . $rel . "\n");
    }
    exit(0);
}

// Cleared before zipping (user, 2026-12-07: "when zipping clear storage
// sessions and storage events"): this PC's session files, the old event file
// and anything left of storage/cache. Nothing in them is shipped anyway (the
// zip carries storage/ as empty folders); this keeps the folder clean too.
// Signs out whoever is signed in on this PC.
$cleared = 0;
$clearDir = static function (string $dir) use (&$cleared, &$clearDir): void {
    if (!is_dir($dir)) {
        return;
    }
    foreach (new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS) as $f) {
        /** @var SplFileInfo $f */
        if ($f->isDir()) {
            $clearDir($f->getPathname());
            @rmdir($f->getPathname());
        } elseif ($f->getFilename() !== '.htaccess' && @unlink($f->getPathname())) {
            $cleared++;
        }
    }
};
$clearDir($root . '/storage/sessions');
$clearDir($root . '/storage/cache');
@rmdir($root . '/storage/cache');
foreach (['storage/events.json'] as $rel) {
    if (is_file($root . '/' . $rel) && @unlink($root . '/' . $rel)) {
        $cleared++;
    }
}
fwrite(STDOUT, "cleared storage/sessions, storage/events.json, storage/cache: {$cleared} file(s) removed\n");

if (!is_dir($outDir)) {
    mkdir($outDir, 0775, true);
}
$tmp = $zipPath . '.part';
@unlink($tmp);
$zip = new ZipArchive();
if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "cannot write {$tmp}\n");
    exit(1);
}
foreach (EMPTY_DIRS as $d) {
    $zip->addEmptyDir($d);
}
foreach ($files as $rel => $abs) {
    $zip->addFile($abs, $rel);
    $zip->setCompressionName($rel, ZipArchive::CM_DEFLATE, 9); // smallest upload
}
$zip->addFromString(IntegrityCheck::MANIFEST, $manifest);
$zip->close();

// Read back: no .env, nothing outside the list, the manifest matches.
$check = new ZipArchive();
$check->open($tmp);
$bad = [];
for ($i = 0; $i < $check->numFiles; $i++) {
    $n = (string) $check->getNameIndex($i);
    if (secretLike(strtolower($n)) || (preg_match('/\.sql$/i', $n) && $n !== $liveSql)) {
        $bad[] = $n;
    }
    // storage/ goes empty: its folders and its .htaccess, no session, event,
    // cache, backup or upload file.
    if (str_starts_with($n, 'storage/') && !str_ends_with($n, '/') && $n !== 'storage/.htaccess') {
        $bad[] = $n;
    }
}
$check->close();
if ($bad !== []) {
    @unlink($tmp);
    fwrite(STDERR, "STOPPED, the zip held: " . implode(', ', $bad) . "\n");
    exit(1);
}
@unlink($zipPath);
rename($tmp, $zipPath);
file_put_contents($outDir . '/' . IntegrityCheck::MANIFEST, $manifest);
// This update's SQL beside the zip too, to run in phpMyAdmin without unzipping.
$sqlOut = null;
if (is_file($root . '/' . $liveSql)) {
    $sqlOut = $outDir . '/' . basename($liveSql);
    copy($root . '/' . $liveSql, $sqlOut);
}

fwrite(STDOUT, "\nwrote " . str_replace('\\', '/', substr($zipPath, strlen($root) + 1)) . sprintf(' (%.1f MB)', filesize($zipPath) / 1048576) . "\n");
fwrite(STDOUT, 'sha256 ' . hash_file('sha256', $zipPath) . "\n");
if ($sqlOut !== null) {
    fwrite(STDOUT, 'and doc/deploy/' . basename($sqlOut) . " (the database update, also inside the zip)\n");
}
fwrite(STDOUT, "and doc/deploy/" . IntegrityCheck::MANIFEST . " (also inside the zip)\n");
