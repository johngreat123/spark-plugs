<?php

declare(strict_types=1);

require_once __DIR__ . '/InterfaceRegistry.php';
require_once __DIR__ . '/InterfaceBackup.php';
require_once __DIR__ . '/InterfaceCleanup.php';
require_once __DIR__ . '/BackupCrypt.php';

/**
 * Restoring an Interface Manager backup (2026-12-09).
 *
 *   upload()   keeps the ZIP sent (outside the web root's reach, in the
 *              backup folder) and checks it with the password: AES-256 on
 *              every entry, the manifest, every entry's SHA-256. Says what
 *              it holds. Nothing is changed.
 *   restore()  checks it again, then:
 *              tables  each is loaded under a new name first; when all have
 *                      loaded, one RENAME TABLE swaps them in (the tables
 *                      they replace are set aside, not dropped). A table that
 *                      fails to load leaves the database as it was.
 *              files   each is written to its place; a file already there is
 *                      moved to the trash first. Folders are made.
 *              What was replaced is kept as a "restore" run and deleted
 *              for good after the grace period (InterfaceCleanup::purge()).
 * Paths come from the manifest, and each is checked: inside the project, not
 * a protected one (InterfaceRegistry::pathLock()).
 */
final class InterfaceRestore
{
    private const TOKEN_TTL = 3600;

    private static function uploadDir(): string
    {
        $dir = BackupCrypt::dir() . '/.iface_uploads';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return $dir;
    }

    /**
     * Keeps an uploaded ZIP and checks it.
     *
     * @param array<string, mixed> $file one entry of $_FILES
     * @return array{error: string|null, token?: string, manifest?: array<string, mixed>}
     */
    public static function upload(array $file, string $password): array
    {
        if (!InterfaceBackup::supported()) {
            return ['error' => 'This server’s PHP cannot open password-protected (AES-256) ZIP files.'];
        }
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            $code = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
            return ['error' => $code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE
                ? 'The file is bigger than this server accepts (' . ini_get('upload_max_filesize') . ').'
                : 'Choose the backup ZIP to upload.'];
        }
        if (!preg_match('/\.zip$/i', (string) ($file['name'] ?? ''))) {
            return ['error' => 'Upload the .zip file the Interface Manager made.'];
        }
        self::sweep();
        $token = bin2hex(random_bytes(16));
        $path = self::uploadDir() . '/' . $token . '.zip';
        if (!move_uploaded_file((string) $file['tmp_name'], $path)) {
            return ['error' => 'The upload could not be kept on the server.'];
        }
        $check = InterfaceBackup::verify($path, $password);
        if ($check['error'] !== null) {
            @unlink($path);
            return ['error' => $check['error']];
        }
        $_SESSION['iface_restore'][$token] = time();
        return ['error' => null, 'token' => $token, 'manifest' => self::describe($check['manifest'])];
    }

    /** What the manifest holds, for the screen. */
    private static function describe(array $m): array
    {
        $tables = [];
        foreach ($m['tables'] ?? [] as $t) {
            $name = (string) ($t['name'] ?? '');
            $tables[] = ['name' => $name, 'rows' => (int) ($t['rows'] ?? 0), 'exists' => InterfaceRegistry::realName($name) !== null];
        }
        $files = [];
        foreach ($m['files'] ?? [] as $f) {
            $p = (string) ($f['path'] ?? '');
            $files[] = ['path' => $p, 'exists' => is_file(InterfaceRegistry::root() . '/' . $p), 'locked' => InterfaceRegistry::pathLock($p) !== null];
        }
        return ['created_at' => (string) ($m['created_at'] ?? ''), 'created_by' => (string) ($m['created_by'] ?? ''),
            'interfaces' => $m['interfaces'] ?? [], 'tables' => $tables, 'files' => $files, 'folders' => $m['folders'] ?? []];
    }

    /** @return string|null the kept ZIP of $token, when it is this session's and not too old */
    private static function pathOf(string $token): ?string
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }
        $at = (int) ($_SESSION['iface_restore'][$token] ?? 0);
        $path = self::uploadDir() . '/' . $token . '.zip';
        return $at > time() - self::TOKEN_TTL && is_file($path) ? $path : null;
    }

    /** Removes uploads older than an hour. */
    private static function sweep(): void
    {
        foreach (glob(self::uploadDir() . '/*.zip') ?: [] as $f) {
            if (filemtime($f) < time() - self::TOKEN_TTL) {
                @unlink($f);
            }
        }
    }

    /**
     * Restores the uploaded backup $token.
     *
     * @return array{ok: bool, message: string}
     */
    public static function restore(string $token, string $password, string $user): array
    {
        $path = self::pathOf($token);
        if ($path === null) {
            return ['ok' => false, 'message' => 'Upload the backup again: the one sent has expired.'];
        }
        @set_time_limit(0);
        $check = InterfaceBackup::verify($path, $password);
        if ($check['error'] !== null) {
            return ['ok' => false, 'message' => $check['error']];
        }
        $m = $check['manifest'];
        $root = InterfaceRegistry::root();
        // Every path checked before anything is changed.
        foreach ($m['files'] ?? [] as $f) {
            $rel = InterfaceRegistry::relPath((string) ($f['path'] ?? ''));
            if ($rel === null || $rel !== (string) $f['path'] || ('files/' . $rel) !== (string) ($f['entry'] ?? '')) {
                return ['ok' => false, 'message' => 'The backup names a path outside the project: nothing was restored.'];
            }
            if (InterfaceRegistry::pathLock($rel) !== null) {
                return ['ok' => false, 'message' => "\"{$rel}\" is protected and cannot be restored over: nothing was restored."];
            }
        }
        foreach ($m['tables'] ?? [] as $t) {
            $name = (string) ($t['name'] ?? '');
            if (!preg_match('/^[A-Za-z0-9_$]{1,64}$/', $name) || str_starts_with(strtolower($name), InterfaceRegistry::TRASH_PREFIX)) {
                return ['ok' => false, 'message' => 'The backup names a table that cannot be restored: nothing was restored.'];
            }
        }

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return ['ok' => false, 'message' => 'The backup could not be opened.'];
        }
        $zip->setPassword($password);
        $pdo = InterfaceRegistry::pdo();
        $stamp = substr(bin2hex(random_bytes(4)), 0, 8);
        $loaded = [];   // [name, temp name]
        try {
            // 1. Each table under a new name.
            foreach (array_values($m['tables'] ?? []) as $n => $t) {
                $temp = InterfaceRegistry::TRASH_PREFIX . 'r' . $stamp . '_' . $n;
                $stream = $zip->getStream((string) $t['entry']);
                if ($stream === false) {
                    throw new RuntimeException("{$t['name']} is missing from the backup.");
                }
                $loaded[] = [(string) $t['name'], $temp];
                $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
                try {
                    while (($line = fgets($stream)) !== false) {
                        $line = rtrim($line, "\r\n");
                        if ($line === '') {
                            continue;
                        }
                        if (!str_starts_with($line, 'CREATE TABLE `%T%`') && !str_starts_with($line, 'INSERT INTO `%T%`')) {
                            throw new RuntimeException("{$t['name']}: the backup holds a statement that is not part of a table.");
                        }
                        self::raw($pdo, self::named($line, $temp));
                    }
                } finally {
                    fclose($stream);
                    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
                }
            }
        } catch (\Throwable $e) {
            foreach ($loaded as [, $temp]) {
                try {
                    $pdo->exec('DROP TABLE IF EXISTS `' . $temp . '`');
                } catch (\Throwable $ignored) {
                }
            }
            $zip->close();
            ActivityLog::record('iface_failed', null, null, ['how' => 'restore', 'status' => 'failure', 'error' => $e->getMessage()]);
            return ['ok' => false, 'message' => 'A table could not be loaded, so nothing was restored: ' . $e->getMessage()];
        }

        // 2. All loaded: swap them in, in one RENAME (the ones replaced are set aside).
        $moved = ['tables' => [], 'paths' => []];
        if ($loaded !== []) {
            $pairs = [];
            foreach ($loaded as $n => [$name, $temp]) {
                $real = InterfaceRegistry::realName($name);
                if ($real !== null) {
                    $old = InterfaceRegistry::TRASH_PREFIX . 'o' . $stamp . '_' . $n;
                    $pairs[] = '`' . str_replace('`', '``', $real) . '` TO `' . $old . '`';
                    $moved['tables'][] = [$real, $old];
                }
                $pairs[] = '`' . $temp . '` TO `' . str_replace('`', '``', $real ?? $name) . '`';
            }
            try {
                $pdo->exec('RENAME TABLE ' . implode(', ', $pairs));
                if ($pdo instanceof TablePdo) {
                    $pdo->forgetTables();
                }
            } catch (\Throwable $e) {
                foreach ($loaded as [, $temp]) {
                    try {
                        $pdo->exec('DROP TABLE IF EXISTS `' . $temp . '`');
                    } catch (\Throwable $ignored) {
                    }
                }
                $zip->close();
                ActivityLog::record('iface_failed', null, null, ['how' => 'restore', 'status' => 'failure', 'error' => $e->getMessage()]);
                return ['ok' => false, 'message' => 'The tables could not be swapped in, so nothing was restored: ' . $e->getMessage()];
            }
        }

        // 3. Folders, then files (a file already there goes to the trash first).
        $errors = [];
        foreach ($m['folders'] ?? [] as $dir) {
            $rel = InterfaceRegistry::relPath((string) $dir);
            if ($rel !== null && InterfaceRegistry::pathLock($rel) === null && !is_dir($root . '/' . $rel)) {
                @mkdir($root . '/' . $rel, 0775, true);
            }
        }
        $trash = InterfaceCleanup::trashDir() . '/restore_' . $stamp;
        $n = 0;
        foreach ($m['files'] ?? [] as $f) {
            $rel = (string) $f['path'];
            $to = $root . '/' . $rel;
            if (file_exists($to)) {
                if (!is_dir($trash)) {
                    @mkdir($trash, 0775, true);
                }
                $aside = $trash . '/' . ($n++);
                if (!@rename($to, $aside)) {
                    $errors[] = "{$rel} (the file there could not be moved aside)";
                    continue;
                }
                $moved['paths'][] = [$rel, str_replace('\\', '/', $aside)];
            }
            if (!is_dir(dirname($to))) {
                @mkdir(dirname($to), 0775, true);
            }
            $in = $zip->getStream((string) $f['entry']);
            $out = @fopen($to, 'wb');
            if ($in === false || $out === false) {
                $errors[] = $rel;
                continue;
            }
            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);
        }
        $zip->close();
        @unlink($path);
        unset($_SESSION['iface_restore'][$token]);

        $summary = count($loaded) . ' table(s), ' . count($m['files'] ?? []) . ' file(s)';
        $names = implode(', ', (array) ($m['interfaces'] ?? []));
        if ($moved['tables'] !== [] || $moved['paths'] !== []) {
            InterfaceCleanup::recordRestore($names, $summary, $moved, $user);
        }
        $ok = $errors === [];
        ActivityLog::record($ok ? 'iface_restore' : 'iface_failed', null, null, [
            'interfaces' => $m['interfaces'] ?? [], 'how' => 'backup upload', 'tables' => array_column($loaded, 0),
            'files' => array_column($m['files'] ?? [], 'path'), 'status' => $ok ? 'success' : 'failure',
            'error' => $ok ? null : 'Not written: ' . implode(', ', $errors),
        ]);
        return $ok
            ? ['ok' => true, 'message' => 'Restored ' . $summary . '. What they replaced is kept for ' . InterfaceCleanup::graceDays() . ' days.']
            : ['ok' => false, 'message' => 'The tables are restored, but these files could not be written: ' . implode(', ', $errors) . '.'];
    }

    /**
     * Runs $sql as written: TablePdo would rewrite any quoted word that is a
     * table's name, and a row's text may hold one.
     */
    private static function raw(PDO $pdo, string $sql): void
    {
        if ($pdo instanceof TablePdo) {
            (fn (string $s) => parent::exec($s))->call($pdo, $sql);
            return;
        }
        $pdo->exec($sql);
    }

    /** $line with the table %T% named $name (only where a statement names it). */
    private static function named(string $line, string $name): string
    {
        foreach (['CREATE TABLE `%T%`', 'INSERT INTO `%T%`'] as $head) {
            if (str_starts_with($line, $head)) {
                return str_replace('%T%', $name, $head) . substr($line, strlen($head));
            }
        }
        return $line;
    }
}
