<?php

declare(strict_types=1);

require_once __DIR__ . '/InterfaceRegistry.php';
require_once __DIR__ . '/InterfaceCrypt.php';
require_once __DIR__ . '/BackupCrypt.php';

/**
 * The Interface Manager's backups (2026-12-09): the tables, files and
 * folders chosen, in one ZIP whose every entry is encrypted with AES-256
 * under the password the admin gives. The password is needed to open it,
 * here and in any ZIP tool (7-Zip, WinRAR...). It is never stored: a
 * scheduled cleanup's is kept encrypted until it runs (InterfaceCleanup).
 *
 * Inside the ZIP:
 *   manifest.json        what is in it, each entry with its SHA-256
 *   tables/<name>.sql    the table: its CREATE TABLE and its rows, one
 *                        statement per line, the table named %T% (so a
 *                        restore can load it under another name first)
 *   files/<path>         each file, at its path in the project
 *
 * A backup counts only when the ZIP is written, every entry is encrypted
 * with AES-256, and opening it again with the password gives back every
 * entry with the SHA-256 the manifest names (verify()). A cleanup deletes
 * nothing until then.
 */
final class InterfaceBackup
{
    public const T_BACKUPS = '5_priv_iface_backups';
    public const FORMAT = 'atl-iface-backup/1';
    private const ROWS_PER_INSERT = 200;

    public static function ensure(): void
    {
        InterfaceRegistry::pdo()->exec('CREATE TABLE IF NOT EXISTS `' . self::T_BACKUPS . '` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `file` VARCHAR(190) NOT NULL,
            `size` BIGINT UNSIGNED NOT NULL DEFAULT 0,
            `sha256` CHAR(64) NOT NULL DEFAULT \'\',
            `interfaces` VARCHAR(255) NOT NULL DEFAULT \'\',
            `summary` VARCHAR(255) NOT NULL DEFAULT \'\',
            `meta_enc` MEDIUMTEXT NULL,
            `request_id` INT UNSIGNED NULL,
            `created_by` VARCHAR(100) NOT NULL DEFAULT \'\',
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    /** True when this PHP can write and read AES-256 ZIPs. */
    public static function supported(): bool
    {
        return class_exists('ZipArchive') && defined('ZipArchive::EM_AES_256')
            && method_exists('ZipArchive', 'setEncryptionName');
    }

    /**
     * Why $password is not good enough, or null. At least 12 characters,
     * with a capital, a small letter, a digit and a symbol; $confirm the same.
     */
    public static function passwordProblem(string $password, ?string $confirm = null): ?string
    {
        if ($confirm !== null && !hash_equals($password, $confirm)) {
            return 'The two passwords are not the same.';
        }
        if (strlen($password) < 12) {
            return 'The backup password needs at least 12 characters.';
        }
        if (strlen($password) > 128) {
            return 'The backup password can have at most 128 characters.';
        }
        if (!preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password)
            || !preg_match('/\d/', $password) || !preg_match('/[^A-Za-z0-9]/', $password)) {
            return 'The backup password needs a capital letter, a small letter, a digit and a symbol.';
        }
        return null;
    }

    /** Where this backup goes: the interface's backup folder, else BACKUP_DIR/interfaces. */
    public static function dirFor(string $mapped = ''): string
    {
        $dir = $mapped !== '' && is_dir($mapped) && is_writable($mapped)
            ? rtrim($mapped, '/\\')
            : BackupCrypt::dir() . '/interfaces';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }

    /**
     * Backs up $items ({tables, files, folders}) to an encrypted ZIP and checks it.
     *
     * @param array{tables?: list<string>, files?: list<string>, folders?: list<string>} $items
     * @param list<string> $interfaceNames
     * @return array{ok: bool, error: string|null, id?: int, file?: string, path?: string, sha256?: string, size?: int, manifest?: array<string, mixed>}
     */
    public static function create(array $items, string $password, array $interfaceNames, string $user, string $dir = '', ?int $requestId = null): array
    {
        self::ensure();
        if (!self::supported()) {
            return ['ok' => false, 'error' => 'This server’s PHP cannot make password-protected (AES-256) ZIP files.'];
        }
        $problem = self::passwordProblem($password);
        if ($problem !== null) {
            return ['ok' => false, 'error' => $problem];
        }
        @set_time_limit(0);
        $dir = self::dirFor($dir);
        $name = 'iface_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.zip';
        $path = $dir . '/' . $name;
        $work = BackupCrypt::dir() . '/.iface_work_' . bin2hex(random_bytes(6));
        if (!@mkdir($work, 0700, true)) {
            return ['ok' => false, 'error' => 'The backup could not make its work folder.'];
        }

        $manifest = [
            'format' => self::FORMAT, 'created_at' => date('c'), 'created_by' => $user,
            'interfaces' => array_values($interfaceNames), 'tables' => [], 'files' => [], 'folders' => [],
        ];
        $zip = new ZipArchive();
        try {
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new RuntimeException('The ZIP file could not be created.');
            }
            $entries = [];
            foreach ($items['tables'] ?? [] as $table) {
                $real = InterfaceRegistry::realName((string) $table);
                if ($real === null) {
                    continue;
                }
                $sql = $work . '/' . count($entries) . '.sql';
                $rows = self::exportTable($real, $sql);
                $entry = 'tables/' . strtolower($real) . '.sql';
                $manifest['tables'][] = ['name' => strtolower($real), 'entry' => $entry, 'rows' => $rows, 'sha256' => hash_file('sha256', $sql), 'size' => filesize($sql)];
                $entries[$entry] = $sql;
            }
            $root = InterfaceRegistry::root();
            $addFile = function (string $rel) use (&$entries, &$manifest, $root): void {
                $abs = $root . '/' . $rel;
                if (!is_file($abs) || is_link($abs)) {
                    return;
                }
                $entry = 'files/' . $rel;
                if (isset($entries[$entry])) {
                    return;
                }
                $manifest['files'][] = ['path' => $rel, 'entry' => $entry, 'sha256' => hash_file('sha256', $abs), 'size' => filesize($abs)];
                $entries[$entry] = $abs;
            };
            foreach ($items['files'] ?? [] as $f) {
                $rel = InterfaceRegistry::relPath((string) $f);
                if ($rel !== null) {
                    $addFile($rel);
                }
            }
            foreach ($items['folders'] ?? [] as $f) {
                $rel = InterfaceRegistry::relPath((string) $f);
                if ($rel === null || !is_dir($root . '/' . $rel)) {
                    continue;
                }
                $manifest['folders'][] = $rel;
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $rel, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
                foreach ($it as $node) {
                    $sub = $rel . '/' . str_replace('\\', '/', substr($node->getPathname(), strlen($root . '/' . $rel) + 1));
                    if ($node->isDir() && !$node->isLink()) {
                        $manifest['folders'][] = $sub;
                    } elseif ($node->isFile() && !$node->isLink()) {
                        $addFile($sub);
                    }
                }
            }
            if ($entries === [] && $manifest['folders'] === []) {
                throw new RuntimeException('Nothing that exists was chosen: there is nothing to back up.');
            }
            $manifestJson = (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $all = ['manifest.json' => null] + $entries;
            foreach ($all as $entry => $src) {
                $ok = $src === null ? $zip->addFromString($entry, $manifestJson) : $zip->addFile($src, $entry);
                if (!$ok || !$zip->setEncryptionName($entry, ZipArchive::EM_AES_256, $password)) {
                    throw new RuntimeException("\"{$entry}\" could not be added and encrypted.");
                }
            }
            if (!$zip->close()) {
                throw new RuntimeException('The ZIP file could not be written: ' . $zip->getStatusString());
            }
            $check = self::verify($path, $password);
            if ($check['error'] !== null) {
                throw new RuntimeException('The backup failed its check: ' . $check['error']);
            }
        } catch (\Throwable $e) {
            @$zip->close();
            @unlink($path);
            self::removeDir($work);
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        self::removeDir($work);

        $sha = (string) hash_file('sha256', $path);
        $size = (int) filesize($path);
        $summary = count($manifest['tables']) . ' table(s), ' . count($manifest['files']) . ' file(s)';
        $meta = ['path' => str_replace('\\', '/', $path), 'tables' => array_column($manifest['tables'], 'name'),
            'files' => array_column($manifest['files'], 'path'), 'folders' => $manifest['folders']];
        $pdo = InterfaceRegistry::pdo();
        $pdo->prepare('INSERT INTO `' . self::T_BACKUPS . '` (`file`, `size`, `sha256`, `interfaces`, `summary`, `meta_enc`, `request_id`, `created_by`)
            VALUES (:f, :s, :h, :i, :m, :e, :r, :u)')->execute([
            'f' => $name, 's' => $size, 'h' => $sha, 'i' => mb_substr(implode(', ', $interfaceNames), 0, 255),
            'm' => $summary, 'e' => InterfaceCrypt::encryptJson($meta), 'r' => $requestId, 'u' => $user,
        ]);
        return ['ok' => true, 'error' => null, 'id' => (int) $pdo->lastInsertId(), 'file' => $name, 'path' => $path,
            'sha256' => $sha, 'size' => $size, 'manifest' => $manifest];
    }

    /**
     * Opens the ZIP with $password and checks it: every entry AES-256
     * encrypted, a manifest of this format, and every entry it names present
     * with its SHA-256.
     *
     * @return array{error: string|null, manifest: array<string, mixed>|null}
     */
    public static function verify(string $path, string $password): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return ['error' => 'It is not a ZIP file, or it is damaged.', 'manifest' => null];
        }
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $st = $zip->statIndex($i);
                if ($st === false || (int) ($st['encryption_method'] ?? 0) !== ZipArchive::EM_AES_256) {
                    return ['error' => 'Not every entry is encrypted with AES-256: it is not an Interface Manager backup.', 'manifest' => null];
                }
                if (!self::safeEntry((string) $st['name'])) {
                    return ['error' => 'It holds an entry with an unsafe name: "' . $st['name'] . '".', 'manifest' => null];
                }
            }
            $zip->setPassword($password);
            $raw = $zip->getFromName('manifest.json');
            $manifest = $raw === false ? null : json_decode($raw, true);
            if (!is_array($manifest)) {
                return ['error' => 'The password is wrong, or the backup has no manifest.', 'manifest' => null];
            }
            if (($manifest['format'] ?? '') !== self::FORMAT) {
                return ['error' => 'It is not an Interface Manager backup.', 'manifest' => null];
            }
            foreach (array_merge($manifest['tables'] ?? [], $manifest['files'] ?? []) as $e) {
                $entry = (string) ($e['entry'] ?? '');
                $stream = $zip->getStream($entry);
                if ($stream === false) {
                    return ['error' => "\"{$entry}\" is missing from the backup.", 'manifest' => null];
                }
                $ctx = hash_init('sha256');
                hash_update_stream($ctx, $stream);
                fclose($stream);
                if (!hash_equals((string) ($e['sha256'] ?? ''), hash_final($ctx))) {
                    return ['error' => "\"{$entry}\" is not what was backed up (its checksum differs).", 'manifest' => null];
                }
            }
            return ['error' => null, 'manifest' => $manifest];
        } finally {
            $zip->close();
        }
    }

    /** An entry name that cannot land outside where it is extracted. */
    public static function safeEntry(string $name): bool
    {
        if ($name === 'manifest.json') {
            return true;
        }
        if (!preg_match('#^(tables|files)/[A-Za-z0-9_\-./ ]+$#', $name) || str_contains($name, '\\')) {
            return false;
        }
        foreach (explode('/', $name) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return false;
            }
        }
        return true;
    }

    /**
     * Writes $table to $file: its CREATE TABLE, then its rows, one statement
     * per line, the table named %T%. Foreign keys keep no name of their own,
     * so the table can be loaded next to the one it replaces.
     *
     * @return int the rows written
     */
    public static function exportTable(string $table, string $file): int
    {
        $pdo = InterfaceRegistry::pdo();
        $q = '`' . str_replace('`', '``', $table) . '`';
        // The connection runs with ANSI_QUOTES, under which SHOW CREATE TABLE
        // names things in "double quotes": read without it, for backticks,
        // which load the same under any mode.
        $mode = (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        $pdo->exec('SET SESSION sql_mode = ' . $pdo->quote(implode(',', array_diff(explode(',', $mode), ['ANSI_QUOTES', 'ANSI']))));
        try {
            $create = (string) $pdo->query('SHOW CREATE TABLE ' . $q)->fetchColumn(1);
        } finally {
            $pdo->exec('SET SESSION sql_mode = ' . $pdo->quote($mode));
        }
        $create = (string) preg_replace('/^CREATE TABLE `(?:[^`]|``)+`/', 'CREATE TABLE `%T%`', $create);
        $create = (string) preg_replace('/CONSTRAINT `(?:[^`]|``)+` FOREIGN KEY/', 'FOREIGN KEY', $create);
        $create = str_replace(["\r\n", "\n", "\r"], ' ', $create);
        if (!str_starts_with($create, 'CREATE TABLE `%T%`')) {
            throw new RuntimeException("The structure of {$table} could not be read.");
        }
        $out = fopen($file, 'wb');
        if ($out === false) {
            throw new RuntimeException("The export of {$table} could not be written.");
        }
        fwrite($out, $create . ";\n");
        $count = 0;
        // Rows streamed, not all held in memory (Pdo\Mysql's name from PHP 8.4).
        $attr = defined('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY') ? constant('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY') : constant('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY');
        $buffered = $pdo->getAttribute($attr);
        $pdo->setAttribute($attr, false);
        try {
            $stmt = $pdo->query('SELECT * FROM ' . $q);
            $batch = [];
            $cols = null;
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                if ($cols === null) {
                    $cols = '(' . implode(', ', array_map(static fn ($c): string => '`' . str_replace('`', '``', (string) $c) . '`', array_keys($row))) . ')';
                }
                $vals = [];
                foreach ($row as $v) {
                    $vals[] = $v === null ? 'NULL' : $pdo->quote((string) $v);
                }
                $line = '(' . implode(', ', $vals) . ')';
                if (str_contains($line, "\n") || str_contains($line, "\r")) {
                    throw new RuntimeException("A value of {$table} could not be written on one line.");
                }
                $batch[] = $line;
                $count++;
                if (count($batch) >= self::ROWS_PER_INSERT) {
                    fwrite($out, 'INSERT INTO `%T%` ' . $cols . ' VALUES ' . implode(', ', $batch) . ";\n");
                    $batch = [];
                }
            }
            if ($batch !== []) {
                fwrite($out, 'INSERT INTO `%T%` ' . $cols . ' VALUES ' . implode(', ', $batch) . ";\n");
            }
            $stmt->closeCursor();
        } finally {
            $pdo->setAttribute($attr, $buffered);
            fclose($out);
        }
        return $count;
    }

    /**
     * Every backup kept, newest first (what is in each, decrypted).
     *
     * @return list<array<string, mixed>>
     */
    public static function all(): array
    {
        self::ensure();
        $rows = InterfaceRegistry::pdo()->query('SELECT * FROM `' . self::T_BACKUPS . '` ORDER BY `id` DESC LIMIT 200')->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) {
            $meta = InterfaceCrypt::decryptJson($r['meta_enc'] ?? null);
            $out[] = [
                'id' => (int) $r['id'], 'file' => (string) $r['file'], 'size' => (int) $r['size'],
                'sha256' => (string) $r['sha256'], 'interfaces' => (string) $r['interfaces'],
                'summary' => (string) $r['summary'], 'created_by' => (string) $r['created_by'],
                'created_at' => (string) $r['created_at'], 'request_id' => $r['request_id'] === null ? null : (int) $r['request_id'],
                'tables' => $meta['tables'] ?? [], 'files' => $meta['files'] ?? [],
                'exists' => isset($meta['path']) && is_file((string) $meta['path']),
            ];
        }
        return $out;
    }

    /** The backup's file on disk, or null. */
    public static function pathOf(int $id): ?array
    {
        self::ensure();
        $stmt = InterfaceRegistry::pdo()->prepare('SELECT * FROM `' . self::T_BACKUPS . '` WHERE `id` = :i');
        $stmt->execute(['i' => $id]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            return null;
        }
        $meta = InterfaceCrypt::decryptJson($r['meta_enc'] ?? null);
        $path = (string) ($meta['path'] ?? '');
        return $path !== '' && is_file($path) ? ['path' => $path, 'file' => (string) $r['file'], 'interfaces' => (string) $r['interfaces']] : null;
    }

    public static function removeDir(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            if (is_file($dir) || is_link($dir)) {
                @unlink($dir);
            }
            return;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $node) {
            $node->isDir() && !$node->isLink() ? @rmdir($node->getPathname()) : @unlink($node->getPathname());
        }
        @rmdir($dir);
    }
}
