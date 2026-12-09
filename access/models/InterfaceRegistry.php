<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Database.php';
require_once __DIR__ . '/../../core/Env.php';
require_once __DIR__ . '/InterfaceCrypt.php';
require_once __DIR__ . '/Permission.php';

/**
 * The Interface Manager's interfaces and what each one maps (2026-12-09):
 * database tables, files and folders, and where its backups go.
 *
 * Interfaces: the built-in ones (BUILTIN) and, found by themselves, every
 * workflow module the permissions know (Permission::APP_MODULES) that is not
 * one of them, so a module added later shows up here unmapped.
 *
 * Mappings are stored encrypted (InterfaceCrypt), one row per target, with a
 * keyed hash to keep each one unique without storing it readable.
 *
 * What may be deleted (user, 2026-12-09: "3v_supplementary, 3p_plugmaster,
 * apref or plugdetails cannot and must not be deleted; tables relating to
 * user roles and admin in the admin dashboard are to be deleted, not the
 * ones fetching and relating with the tabs"):
 *   - tables: only the admin console's own (5_priv_…) and the login-attempt
 *     tables. Every table the workflow tabs read, and anything else in the
 *     database (it is shared with the main site), can be mapped and backed up
 *     but never deleted. Of the admin tables, those without which no one
 *     could sign in again to restore, the audit log, and this manager's own
 *     tables are never deleted either (LOCKED_TABLES).
 *   - files and folders: only inside this project, never the code that signs
 *     in, guards, backs up and restores (PROTECTED_PATHS).
 */
final class InterfaceRegistry
{
    public const T_INTERFACES = '5_priv_iface_interfaces';
    public const T_MAPPINGS = '5_priv_iface_mappings';

    public const KINDS = ['table', 'file', 'folder', 'backup_dir'];

    /** Tables renamed aside by a cleanup or a restore start with this. */
    public const TRASH_PREFIX = 'zz_iface_';

    /** Admin tables that are never deleted (see the class comment). */
    private const LOCKED_TABLES = [
        '5_priv_users', '5_priv_roles', '5_priv_admin_activity_log',
        '5_priv_iface_interfaces', '5_priv_iface_mappings', '5_priv_iface_requests',
        '5_priv_iface_runs', '5_priv_iface_backups',
    ];
    /** Outside 5_priv_…: the login-attempt tables, which may be deleted too. */
    private const ADMIN_EXTRA = ['5_login_attempt', 'login_attempts'];

    /** Project paths never deleted or overwritten (lower case; a folder covers what is in it). */
    private const PROTECTED_PATHS = [
        'core', 'access', 'vendor', 'storage', 'scripts', 'lib', 'database', 'doc', '.git',
        'index.php', '.htaccess', '.user.ini', 'php.ini', 'deploy-manifest.json',
        'controllers/authcontroller.php', 'controllers/accountcontroller.php',
        'controllers/eventstreamcontroller.php',
        'models/user.php', 'models/appguard.php',
        'views/login.php', 'views/verify.php', 'views/app-config.js.php', 'views/signed-in.php',
        'js/login.js', 'js/input-policy.js',
    ];

    /**
     * The built-in interfaces: key => [name, description, tables, files, folders].
     * Only the tables and files that exist are mapped when first made.
     */
    private const BUILTIN = [
        'main_dashboard' => ['Main Admin Dashboard', 'The workflow console’s home page and its layout.',
            [], ['views/dashboard.php', 'css/index1.css'], []],
        'login' => ['Login Interface', 'Signing in to either console, and the record of failed attempts.',
            ['5_login_attempt', '5_priv_login_attempts', 'login_attempts'], ['views/login.php', 'js/login.js'], []],
        'console' => ['Console Interface', 'The admin console: its activity, events, notifications and settings.',
            ['5_priv_system_events', '5_priv_notifications', '5_priv_notification_reads', '5_priv_app_settings', '5_priv_backup_schedules'], [], []],
        'user_management' => ['User Management', 'Accounts, roles, permissions and their sign-in records.',
            ['5_priv_users', '5_priv_roles', '5_priv_admin_permissions', '5_priv_admin_user_permissions', '5_priv_user_sessions', '5_priv_password_history', '5_priv_user_recovery_codes'], [], []],
        'security' => ['Security', 'The security log, IP bans, trusted addresses and request counts.',
            ['5_priv_security_events', '5_priv_security_settings', '5_priv_ip_bans', '5_priv_ip_trusted', '5_priv_rate_hits'], [], []],
        'vin' => ['VIN Module', 'VIN decoding, MAYT, prefixes and Incomplete VINs.',
            ['5_vin_process_tracking', '3v_mayt', 'prefixes', '5_m_countries'],
            ['controllers/VinLookupController.php', 'controllers/IncompleteVinController.php', 'controllers/MaytController.php', 'models/VinDetail.php', 'models/IncompleteVin.php', 'models/Mayt.php', 'models/LookupLearner.php'], []],
        'supplementary' => ['Supplementary Module', 'Vehicle records by VIN and VFAM.',
            ['3v_supplementary', '3v_vehiclemodels'], ['models/SuppLink.php', 'models/VfamRecords.php'], []],
        'plugmaster' => ['PlugMaster Module', 'Plug records, plugdetails, apref, prices and suppliers.',
            ['3p_plugmaster', 'plugdetails', 'apref', '3p_priceshistory', 'oems', '5v_supplier'],
            ['controllers/PlugMasterController.php', 'models/PlugMaster.php', 'models/PlugDetailsTable.php', 'models/FamlineFill.php'], []],
        'trim' => ['Trim Module', 'Trims and MSRP by model year.',
            ['vehicleprices'], ['controllers/TrimController.php', 'models/Trim.php'], []],
    ];
    /** Workflow modules that are part of a built-in interface (not listed again). */
    private const MODULE_ALIASES = ['incomplete' => 'vin', 'mayt' => 'vin', 'prefix' => 'vin', 'famline' => 'plugmaster', 'apref' => 'plugmaster'];

    private static bool $ready = false;

    public static function pdo(): PDO
    {
        return Database::connection()->pdo;
    }

    /** The project folder, with forward slashes and no trailing one. */
    public static function root(): string
    {
        return str_replace('\\', '/', (string) realpath(__DIR__ . '/../..'));
    }

    // ---------------------------------------------------------------- tables

    /** Makes the tables (first use), the built-in interfaces and any new module's. */
    public static function ensure(): void
    {
        if (self::$ready) {
            return;
        }
        $pdo = self::pdo();
        $pdo->exec('CREATE TABLE IF NOT EXISTS `' . self::T_INTERFACES . '` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `ikey` VARCHAR(64) NOT NULL UNIQUE,
            `name` VARCHAR(120) NOT NULL,
            `description` VARCHAR(255) NOT NULL DEFAULT \'\',
            `builtin` TINYINT(1) NOT NULL DEFAULT 0,
            `last_backup_at` DATETIME NULL,
            `last_cleanup_at` DATETIME NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $pdo->exec('CREATE TABLE IF NOT EXISTS `' . self::T_MAPPINGS . '` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `interface_id` INT UNSIGNED NOT NULL,
            `kind` VARCHAR(16) NOT NULL,
            `target_enc` TEXT NOT NULL,
            `target_hash` CHAR(64) NOT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_map` (`interface_id`, `kind`, `target_hash`),
            KEY `idx_iface` (`interface_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        self::$ready = true;
        self::seed();
    }

    private static function seed(): void
    {
        $pdo = self::pdo();
        $have = $pdo->query('SELECT `ikey` FROM `' . self::T_INTERFACES . '`')->fetchAll(PDO::FETCH_COLUMN);
        $have = array_flip(array_map('strval', $have));
        $tables = array_flip(array_map('strtolower', self::realTables()));
        $ins = $pdo->prepare('INSERT IGNORE INTO `' . self::T_INTERFACES . '` (`ikey`, `name`, `description`, `builtin`) VALUES (:k, :n, :d, :b)');
        foreach (self::BUILTIN as $key => [$name, $desc, $tbls, $files, $folders]) {
            if (isset($have[$key])) {
                continue;
            }
            $ins->execute(['k' => $key, 'n' => $name, 'd' => $desc, 'b' => 1]);
            $id = (int) $pdo->lastInsertId();
            if ($id === 0 || !InterfaceCrypt::ready()) {
                continue;
            }
            foreach ($tbls as $t) {
                if (isset($tables[strtolower($t)])) {
                    self::addMapping($id, 'table', strtolower($t));
                }
            }
            foreach ($files as $f) {
                if (is_file(self::root() . '/' . $f)) {
                    self::addMapping($id, 'file', $f);
                }
            }
            foreach ($folders as $f) {
                if (is_dir(self::root() . '/' . $f)) {
                    self::addMapping($id, 'folder', $f);
                }
            }
        }
        // Found by themselves: a workflow module not covered above.
        foreach (Permission::APP_MODULES as $key => $module) {
            if (isset(self::BUILTIN[$key]) || isset(self::MODULE_ALIASES[$key]) || isset($have[$key])) {
                continue;
            }
            $ins->execute(['k' => $key, 'n' => (string) $module[0], 'd' => 'Found automatically: map its tables and files.', 'b' => 0]);
        }
    }

    private static function addMapping(int $interfaceId, string $kind, string $target): void
    {
        self::pdo()->prepare('INSERT IGNORE INTO `' . self::T_MAPPINGS . '` (`interface_id`, `kind`, `target_enc`, `target_hash`)
            VALUES (:i, :k, :e, :h)')->execute([
            'i' => $interfaceId, 'k' => $kind, 'e' => InterfaceCrypt::encrypt($target),
            'h' => InterfaceCrypt::lookup($kind . '|' . strtolower($target)),
        ]);
    }

    // ------------------------------------------------------------ interfaces

    /**
     * Every interface with its mappings (decrypted) and their state.
     *
     * @return list<array<string, mixed>>
     */
    public static function all(): array
    {
        self::ensure();
        $pdo = self::pdo();
        $rows = $pdo->query('SELECT * FROM `' . self::T_INTERFACES . '` ORDER BY `builtin` DESC, `id`')->fetchAll(PDO::FETCH_ASSOC);
        $maps = $pdo->query('SELECT `interface_id`, `kind`, `target_enc` FROM `' . self::T_MAPPINGS . '` ORDER BY `id`')->fetchAll(PDO::FETCH_ASSOC);
        $by = [];
        foreach ($maps as $m) {
            $t = InterfaceCrypt::decrypt((string) $m['target_enc']);
            if ($t !== null) {
                $by[(int) $m['interface_id']][(string) $m['kind']][] = $t;
            }
        }
        $real = array_flip(array_map('strtolower', self::realTables()));
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $tables = $by[$id]['table'] ?? [];
            $files = $by[$id]['file'] ?? [];
            $folders = $by[$id]['folder'] ?? [];
            $missing = 0;
            foreach ($tables as $t) {
                $missing += isset($real[strtolower($t)]) ? 0 : 1;
            }
            foreach ($files as $f) {
                $missing += is_file(self::root() . '/' . $f) ? 0 : 1;
            }
            foreach ($folders as $f) {
                $missing += is_dir(self::root() . '/' . $f) ? 0 : 1;
            }
            $count = count($tables) + count($files) + count($folders);
            $out[] = [
                'id' => $id, 'key' => (string) $r['ikey'], 'name' => (string) $r['name'],
                'description' => (string) $r['description'], 'builtin' => (bool) $r['builtin'],
                'tables' => $tables, 'files' => $files, 'folders' => $folders,
                'backup_dir' => ($by[$id]['backup_dir'] ?? [''])[0],
                'last_backup_at' => $r['last_backup_at'], 'last_cleanup_at' => $r['last_cleanup_at'],
                'status' => $count === 0 ? 'unmapped' : ($missing === 0 ? 'ok' : ($missing === $count ? 'removed' : 'partial')),
                'missing' => $missing,
            ];
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    public static function find(int $id): ?array
    {
        foreach (self::all() as $i) {
            if ($i['id'] === $id) {
                return $i;
            }
        }
        return null;
    }

    /**
     * Replaces an interface's mappings. Each table must exist, each file and
     * folder must be in the project; the backup folder must exist and be
     * writable. Protected items may be mapped (to back them up) - only their
     * deletion is refused.
     *
     * @param list<string> $tables
     * @param list<string> $files
     * @param list<string> $folders
     * @return string|null an error, or null when saved
     */
    public static function saveMappings(int $id, array $tables, array $files, array $folders, string $backupDir): ?string
    {
        self::ensure();
        if (!InterfaceCrypt::ready()) {
            return 'Mappings are stored encrypted: set APP_ENC_KEY (or IFACE_ENC_KEY) in core/.env first.';
        }
        if (self::find($id) === null) {
            return 'That interface no longer exists.';
        }
        $real = [];
        foreach (self::realTables() as $t) {
            $real[strtolower($t)] = $t;
        }
        $clean = ['table' => [], 'file' => [], 'folder' => [], 'backup_dir' => []];
        foreach ($tables as $t) {
            $t = strtolower(trim((string) $t));
            if ($t === '') {
                continue;
            }
            if (!isset($real[$t]) || str_starts_with($t, self::TRASH_PREFIX)) {
                return "There is no table \"{$t}\" in the database.";
            }
            $clean['table'][$t] = $t;
        }
        foreach (['file' => $files, 'folder' => $folders] as $kind => $list) {
            foreach ($list as $p) {
                $p = trim((string) $p);
                if ($p === '') {
                    continue;
                }
                $rel = self::relPath($p);
                if ($rel === null) {
                    return "\"{$p}\" is not a path inside the project.";
                }
                $abs = self::root() . '/' . $rel;
                if ($kind === 'file' ? !is_file($abs) : !is_dir($abs)) {
                    return ($kind === 'file' ? 'There is no file' : 'There is no folder') . " \"{$rel}\" in the project.";
                }
                $clean[$kind][strtolower($rel)] = $rel;
            }
        }
        $backupDir = trim($backupDir);
        if ($backupDir !== '') {
            $dir = realpath($backupDir);
            if ($dir === false || !is_dir($dir) || !is_writable($dir)) {
                return 'The backup location must be a folder that exists on the server and can be written to.';
            }
            $clean['backup_dir'][] = str_replace('\\', '/', $dir);
        }
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM `' . self::T_MAPPINGS . '` WHERE `interface_id` = :i')->execute(['i' => $id]);
            foreach ($clean as $kind => $list) {
                foreach ($list as $target) {
                    self::addMapping($id, $kind, $target);
                }
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            error_log('InterfaceRegistry::saveMappings - ' . $e->getMessage());
            return 'The mapping could not be saved.';
        }
        return null;
    }

    public static function touch(int $id, string $column): void
    {
        if (!in_array($column, ['last_backup_at', 'last_cleanup_at'], true)) {
            return;
        }
        self::pdo()->prepare('UPDATE `' . self::T_INTERFACES . "` SET `{$column}` = NOW() WHERE `id` = :i")->execute(['i' => $id]);
    }

    // ------------------------------------------------------- what exists

    /** @return list<string> every table's real name, the ones set aside left out */
    public static function realTables(): array
    {
        $names = self::pdo()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        return array_values(array_filter(array_map('strval', $names), static fn (string $n): bool => !str_starts_with(strtolower($n), self::TRASH_PREFIX)));
    }

    /** A table's real name (its capitals on this server), or null. */
    public static function realName(string $table): ?string
    {
        foreach (self::realTables() as $t) {
            if (strcasecmp($t, $table) === 0) {
                return $t;
            }
        }
        return null;
    }

    /**
     * Every table, with its rows and whether it may be deleted.
     *
     * @return list<array{name: string, rows: int, deletable: bool, reason: string}>
     */
    public static function tableList(): array
    {
        $rows = [];
        $stmt = self::pdo()->query('SELECT `TABLE_NAME`, `TABLE_ROWS` FROM information_schema.TABLES WHERE `TABLE_SCHEMA` = DATABASE()');
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[strtolower((string) $r['TABLE_NAME'])] = (int) $r['TABLE_ROWS'];
        }
        $out = [];
        foreach (self::realTables() as $t) {
            $why = self::tableLock($t);
            $out[] = ['name' => strtolower($t), 'rows' => $rows[strtolower($t)] ?? 0, 'deletable' => $why === null, 'reason' => (string) $why];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        return $out;
    }

    /** Why $table may not be deleted, or null when it may. */
    public static function tableLock(string $table): ?string
    {
        $t = strtolower(trim($table));
        $extra = array_filter(array_map('strtolower', array_map('trim', explode(',', (string) Env::get('IFACE_PROTECTED_TABLES', '')))));
        if (in_array($t, self::LOCKED_TABLES, true)) {
            return 'Needed to sign in, to keep the audit trail or to restore: never deleted.';
        }
        if (in_array($t, $extra, true)) {
            return 'Protected in core/.env (IFACE_PROTECTED_TABLES).';
        }
        if (str_starts_with($t, '5_priv_') || in_array($t, self::ADMIN_EXTRA, true)) {
            return null;
        }
        return 'Data the workflow tabs (or the main site) read: it can be backed up, never deleted.';
    }

    /**
     * A path inside the project, cleaned (forward slashes, no leading slash,
     * no "." or ".."), or null when it is not one.
     */
    public static function relPath(string $path): ?string
    {
        $p = str_replace('\\', '/', trim($path));
        $root = self::root();
        if (stripos($p, $root . '/') === 0) {
            $p = substr($p, strlen($root) + 1);
        }
        $p = trim($p, '/');
        if ($p === '' || preg_match('#^[A-Za-z]:#', $p) || !preg_match('#^[A-Za-z0-9_\-./ ]+$#', $p)) {
            return null;
        }
        foreach (explode('/', $p) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return null;
            }
        }
        // Whatever links there may be, it must land inside the project.
        $abs = realpath($root . '/' . $p);
        if ($abs !== false && stripos(str_replace('\\', '/', $abs) . '/', $root . '/') !== 0) {
            return null;
        }
        return $p;
    }

    /** Why the file or folder $rel may not be deleted or overwritten, or null when it may. */
    public static function pathLock(string $rel): ?string
    {
        $p = strtolower(trim(str_replace('\\', '/', $rel), '/'));
        if (str_contains($p, '.env') || str_ends_with($p, '.pem') || str_ends_with($p, '.key')) {
            return 'Holds secrets: never deleted.';
        }
        foreach (self::PROTECTED_PATHS as $lock) {
            if ($p === $lock || str_starts_with($p, $lock . '/') || str_starts_with($lock, $p . '/')) {
                return 'Part of signing in, security, backup or restore: never deleted.';
            }
        }
        return null;
    }
}
