<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Env.php';
require_once __DIR__ . '/../../core/SecurityEvent.php';
require_once __DIR__ . '/../../core/AppState.php';

/**
 * File integrity (2026-12-07). Hashes every .php, .js and .htaccess file the
 * site runs on and compares them with deploy-manifest.json, the SHA-256 list
 * scripts/build-deploy.php writes into each deploy zip.
 *
 * Reported: a file changed, a file added, a file gone, and any PHP file where
 * none belongs (storage/, uploads, the asset folders) - the usual shape of a
 * web shell. Findings are a critical security event (toast, webhook).
 *
 * Run by access/cron/integrity-check.php from the server's cron, or by the
 * Security page's "Check now". "Accept current files" writes a new manifest
 * from what is on disk (after an upload made by hand, or on this PC, which
 * has no deploy manifest).
 */
final class IntegrityCheck
{
    public const MANIFEST = 'deploy-manifest.json';

    /** Folders never part of what is checked (not deployed, or the app's own data). */
    private const SKIP_DIRS = ['storage', 'doc', 'database', 'scripts', '.git', '.claude', 'node_modules', '.idea', '.vscode'];

    /** Folders where a PHP file has no business being. */
    private const NO_PHP_DIRS = ['storage', 'images', 'fonts', 'css', 'js', 'lib', 'access/css', 'access/js'];

    /**
     * ATL's own top-level folders (as scripts/build-deploy.php ships them).
     * A file added anywhere in these, or in the site root, is a finding. A
     * folder not on this list belongs to something else sharing the site
     * folder (live, 2026-12-07: another site's app/ with 108 files): its
     * files are listed apart as "not part of ATL" - the root .htaccess refuses
     * every request into them - except a .htaccess or .user.ini there, which
     * could switch PHP back on for that folder and so stays a finding.
     */
    public const OWN_DIRS = ['access', 'controllers', 'core', 'css', 'fonts', 'images', 'js', 'lib', 'models', 'vendor', 'views', 'storage'];

    /** Files inside SKIP_DIRS that are still checked. */
    private const ALSO_WATCH = ['storage/.htaccess'];

    public static function root(): string
    {
        return (string) realpath(__DIR__ . '/../..');
    }

    /** The last check's result is kept in the database (AppState), not in storage/cache (2026-12-07). */
    private const STATUS_KEY = 'integrity_status';

    public static function watched(string $rel): bool
    {
        return (bool) preg_match('/(\.php|\.js|(^|\/)\.htaccess|(^|\/)\.user\.ini)$/i', $rel);
    }

    /** @return array<string, string> relative path => sha256, of the watched files on disk */
    public static function scan(): array
    {
        $root = self::root();
        $out = [];
        $it = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                static function (SplFileInfo $f) use ($root): bool {
                    $rel = self::rel($root, $f->getPathname());
                    if ($f->isDir()) {
                        return !in_array($rel, self::SKIP_DIRS, true);
                    }
                    return true;
                }
            )
        );
        foreach ($it as $f) {
            /** @var SplFileInfo $f */
            $rel = self::rel($root, $f->getPathname());
            if ($f->isFile() && self::watched($rel)) {
                $out[$rel] = (string) hash_file('sha256', $f->getPathname());
            }
        }
        // storage/ is skipped (the app's own data), but its lock is not: the
        // manifest lists storage/.htaccess, and without this it was always
        // reported missing (live, 2026-12-07).
        foreach (self::ALSO_WATCH as $rel) {
            if (is_file($root . '/' . $rel)) {
                $out[$rel] = (string) hash_file('sha256', $root . '/' . $rel);
            }
        }
        ksort($out);
        return $out;
    }

    /** Whether a file belongs to ATL: in the site root or in one of its own folders. */
    public static function ownPath(string $rel): bool
    {
        if (!str_contains($rel, '/')) {
            return true;
        }
        return in_array(strstr($rel, '/', true), self::OWN_DIRS, true);
    }

    /** PHP files where none belongs. @return list<string> */
    public static function strayPhp(): array
    {
        $root = self::root();
        $dirs = array_map(static fn ($d) => $root . '/' . $d, self::NO_PHP_DIRS);
        $backupDir = trim((string) Env::get('BACKUP_DIR', ''));
        if ($backupDir !== '' && is_dir($backupDir)) {
            $dirs[] = $backupDir;
        }
        $found = [];
        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile() && preg_match('/\.(php\d?|phtml|phar|pht)$/i', $f->getFilename())) {
                    $found[] = self::rel($root, $f->getPathname());
                }
            }
        }
        sort($found);
        return array_values(array_unique($found));
    }

    /** @return array{generated_at: string|null, by: string|null, files: array<string, string>}|null */
    public static function manifest(): ?array
    {
        $file = self::root() . '/' . self::MANIFEST;
        if (!is_file($file)) {
            return null;
        }
        $d = json_decode((string) file_get_contents($file), true);
        if (!is_array($d) || !isset($d['files']) || !is_array($d['files'])) {
            return null;
        }
        return ['generated_at' => $d['generated_at'] ?? null, 'by' => $d['by'] ?? null, 'files' => $d['files']];
    }

    /**
     * @return array<string, mixed> the status the Security page shows
     */
    public static function run(string $via = 'manual'): array
    {
        $manifest = self::manifest();
        $disk = self::scan();
        $stray = self::strayPhp();
        $changed = $added = $missing = [];
        $foreign = [];   // top folder => file count, of what is not ATL's
        if ($manifest !== null) {
            $want = array_filter($manifest['files'], static fn ($h, $p) => self::watched((string) $p), ARRAY_FILTER_USE_BOTH);
            foreach ($disk as $p => $h) {
                if (!isset($want[$p])) {
                    $p = (string) $p;
                    if (!self::ownPath($p) && !preg_match('/(^|\/)(\.htaccess|\.user\.ini)$/i', $p)) {
                        $top = (string) strstr($p, '/', true);
                        $foreign[$top] = ($foreign[$top] ?? 0) + 1;
                        continue;
                    }
                    $added[] = $p;
                } elseif (!hash_equals((string) $want[$p], $h)) {
                    $changed[] = $p;
                }
            }
            foreach ($want as $p => $h) {
                if (!isset($disk[$p])) {
                    $missing[] = (string) $p;
                }
            }
        }
        $status = [
            'checked_at'   => date('Y-m-d H:i:s'),
            'via'          => $via,
            'manifest'     => $manifest !== null,
            'manifest_at'  => $manifest['generated_at'] ?? null,
            'files'        => count($disk),
            'changed'      => $changed,
            'added'        => $added,
            'missing'      => $missing,
            'stray_php'    => $stray,
            'foreign'      => $foreign,
        ];
        ksort($status['foreign']);
        $status['ok'] = $manifest !== null && $changed === [] && $added === [] && $missing === [] && $stray === [];

        $prev = self::status();
        $sig = sha1(json_encode([$changed, $added, $missing, $stray]));
        $prevSig = $prev['sig'] ?? '';
        $status['sig'] = $sig;
        if (!$status['ok'] && ($manifest !== null || $stray !== [])) {
            // Once per new set of findings, and again once a day while they stand.
            $lastAlert = (int) ($prev['alerted_at'] ?? 0);
            if ($sig !== $prevSig || time() - $lastAlert > 86400) {
                SecurityEvent::record('integrity_changed', 'critical', [
                    'changed' => array_slice($changed, 0, 20), 'added' => array_slice($added, 0, 20),
                    'missing' => array_slice($missing, 0, 20), 'stray_php' => array_slice($stray, 0, 20),
                    'via' => $via,
                ], 'logged', 100);
                $status['alerted_at'] = time();
            } else {
                $status['alerted_at'] = $lastAlert;
            }
        }
        AppState::put(self::STATUS_KEY, (string) json_encode($status, JSON_UNESCAPED_SLASHES));
        return $status;
    }

    /** @return array<string, mixed> */
    public static function status(): array
    {
        $raw = AppState::get(self::STATUS_KEY);
        $d = $raw !== null ? json_decode($raw, true) : null;
        return is_array($d) ? $d : [];
    }

    /** Writes deploy-manifest.json from the files on disk now. */
    public static function writeBaseline(string $by): int
    {
        // ATL's own files only: another site's folder is not accepted into it.
        $files = array_filter(self::scan(), static fn ($h, $p) => self::ownPath((string) $p), ARRAY_FILTER_USE_BOTH);
        $doc = [
            'generated_at' => date('Y-m-d H:i:s'),
            'by'           => 'baseline accepted by ' . $by,
            'files'        => $files,
        ];
        if (@file_put_contents(self::root() . '/' . self::MANIFEST, json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
            throw new RuntimeException('deploy-manifest.json could not be written in the site folder.');
        }
        SecurityEvent::record('integrity_baseline', 'medium', ['files' => count($files), 'by' => $by]);
        return count($files);
    }

    private static function rel(string $root, string $path): string
    {
        $p = str_replace('\\', '/', substr($path, strlen($root)));
        return ltrim($p, '/');
    }
}
