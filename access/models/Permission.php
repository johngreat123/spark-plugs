<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Database.php';
require_once __DIR__ . '/TableRegistry.php';
require_once __DIR__ . '/Role.php';

use Medoo\Medoo;

/**
 * The entire access-control decision lives here. Every controller check is
 * this function or a thin wrapper around it — nothing hardcodes
 * `if ($role !== 'developer')` anywhere else.
 *
 * developer, not admin, carries the unconditional code-level bypass — see
 * can() below. developer is the system's own maintainer/vendor account;
 * admin is the client-facing role and is an ordinary, restrictable one.
 *
 * Backed by `5_priv_admin_permissions` and `5_priv_admin_user_permissions`
 * (renamed from `priv_admin_permissions`/`priv_admin_user_permissions`).
 * Leading-digit-named, so Medoo's own query builder can't address them (it
 * errors with "Incorrect table name"); every query here goes through raw
 * PDO instead.
 */
final class Permission
{
    /**
     * Main workflow console tab/section visibility keys — the same
     * role -> tab_key -> allowed model the admin console's own tabs use
     * (5_priv_admin_permissions), under a separate key namespace so the two
     * never collide. Seeded ALLOWED for every non-admin role at migration
     * time (see access/migration.sql section 7) since the main app had no
     * tab-level gating before this existed; an admin narrows it from the
     * Permissions & Roles matrix, same as any other row.
     *
     * @var array<int, string>
     */
    public const APP_TAB_KEYS = [
        // Each module on the console's Main Page (app_section:<module>),
        // followed by its own tabs (app_tab:<module>:<tab>), in the order the
        // console shows them: Supplementary, Plug Master, Prefixes, MAYT, Trim,
        // Incomplete VINs, plugdetails, Apref.
        // APP_MODULES below names every one; MODULE_TAB_PERMISSION in
        // workflow-console.js maps the console's tabs onto them, and
        // AppGuard::requireAnyTab() the writes each one allows.
        'app_section:supplementary',
        'app_tab:supplementary:create', 'app_tab:supplementary:edit',
        'app_tab:supplementary:duplicate', 'app_tab:supplementary:report',
        'app_section:plugmaster',
        'app_tab:plugmaster:create', 'app_tab:plugmaster:edit',
        'app_tab:plugmaster:duplicate', 'app_tab:plugmaster:lookup', 'app_tab:plugmaster:report',
        'app_section:prefix',
        'app_tab:prefix:create', 'app_tab:prefix:edit',
        'app_tab:prefix:duplicate', 'app_tab:prefix:report',
        'app_section:mayt',
        'app_tab:mayt:create', 'app_tab:mayt:edit',
        'app_tab:mayt:duplicate', 'app_tab:mayt:report',
        'app_section:trim',
        'app_tab:trim:create', 'app_tab:trim:rows', 'app_tab:trim:edit',
        'app_tab:trim:msrp', 'app_tab:trim:report',
        'app_section:incomplete',
        'app_tab:incomplete:input', 'app_tab:incomplete:report',
        // plugdetails and Apref (user, 2026-11-20): their rows, added and changed.
        'app_section:famline',
        'app_tab:famline:create', 'app_tab:famline:edit', 'app_tab:famline:duplicate',
        'app_section:apref',
        'app_tab:apref:create', 'app_tab:apref:edit',
        // The console's own account tools and notifications (user,
        // 2026-12-03): who sees the Account Security icon and its window, who
        // keeps the Reset Password icon (everyone else gets it only when a
        // new password is due or an admin opens it for a time), and who may
        // send notifications. FEATURE_DEFAULTS below says who starts with each.
        'app_feature:security', 'app_feature:password', 'app_feature:notify_send',
        // The admin console's Security page (2026-12-07): the security log,
        // bans, the guards' modes, file integrity.
        'app_feature:security_monitor',
        // The admin console's Interface Manager (2026-12-09): interfaces,
        // their mappings, encrypted backups, cleanups and restore.
        'app_feature:interface_manager',
    ];

    /**
     * Who starts with each app_feature key when its rows are first made:
     * '*' every role, else the roles listed (none: no role). An admin changes
     * them afterwards in Permissions & Roles, by role or per user.
     *
     * @var array<string, string|list<string>>
     */
    public const FEATURE_DEFAULTS = [
        // As before: everyone had the Account Security icon.
        'app_feature:security' => '*',
        // Only admins keep Reset Password (they change their own from the
        // admin console too); for everyone else it shows for a new account's
        // first password, after a reset, and while an admin has opened it.
        'app_feature:password' => ['admin'],
        'app_feature:notify_send' => ['admin'],
        'app_feature:security_monitor' => ['admin'],
        'app_feature:interface_manager' => ['admin'],
    ];

    /**
     * The modules and their tabs as the console names them. Each tab also
     * names the key that switched it before tabs were set per module — the
     * four shared app_tab:add / edit / duplicate / manage — so a role keeps
     * what it had when its per-module rows are first made (see
     * ensureAppTabDefaults()).
     *
     * @var array<string, array{0: string, 1: array<string, array{0: string, 1: string}>}>
     */
    public const APP_MODULES = [
        'supplementary' => ['Supplementary', [
            'create' => ['Create', 'app_tab:add'], 'edit' => ['Edit', 'app_tab:edit'],
            'duplicate' => ['Duplicate', 'app_tab:duplicate'], 'report' => ['Report', 'app_tab:manage'],
        ]],
        'plugmaster' => ['Plug Master', [
            'create' => ['Create', 'app_tab:add'], 'edit' => ['Edit', 'app_tab:edit'],
            'duplicate' => ['Duplicate', 'app_tab:duplicate'],
            // Only reads, so a role starts with it as it has Report.
            'lookup' => ['Plug Lookup', 'app_tab:manage'],
            'report' => ['Report', 'app_tab:manage'],
        ]],
        'prefix' => ['Prefixes', [
            'create' => ['Create', 'app_tab:add'], 'edit' => ['Edit', 'app_tab:edit'],
            'duplicate' => ['Duplicate', 'app_tab:duplicate'], 'report' => ['Report', 'app_tab:manage'],
        ]],
        'mayt' => ['MAYT', [
            'create' => ['Create', 'app_tab:add'], 'edit' => ['End to End', 'app_tab:edit'],
            'duplicate' => ['Duplicate', 'app_tab:duplicate'], 'report' => ['Report', 'app_tab:manage'],
        ]],
        'trim' => ['Trim', [
            'create' => ['Create Trim', 'app_tab:add'], 'edit' => ['Edit Trim', 'app_tab:edit'],
            'rows' => ['Add Trim', 'app_tab:add'], 'msrp' => ['Add MSRP', 'app_tab:edit'],
            'report' => ['Reports', 'app_tab:manage'],
        ]],
        // Report changes the Plug / Duty ticks too, so it starts as Edit does.
        'incomplete' => ['Incomplete VINs', [
            'input' => ['Input', 'app_tab:add'], 'report' => ['Report', 'app_tab:edit'],
        ]],
        // Create adds rows, Edit changes them (models/DataSheet.php).
        'famline' => ['plugdetails', [
            'create' => ['Create', 'app_tab:add'], 'edit' => ['Edit', 'app_tab:edit'],
            // Writes new rows, so a role starts with it as it has Create.
            'duplicate' => ['Duplicate', 'app_tab:add'],
        ]],
        'apref' => ['Apref', [
            'create' => ['Create', 'app_tab:add'], 'edit' => ['Edit', 'app_tab:edit'],
        ]],
    ];

    /** Admin-console tabs that aren't a database table. */
    private const STATIC_ADMIN_TAB_KEYS = ['activity_log', 'permissions', 'backup'];

    private static bool $appDefaultsEnsured = false;

    private static function pdo(): PDO
    {
        return Database::connection()->pdo;
    }

    /**
     * The key each per-module tab key was switched by before tabs were set
     * per module (APP_MODULES), or null for a module key.
     */
    private static function legacyTabKey(string $key): ?string
    {
        $parts = explode(':', $key);
        if (count($parts) !== 3 || $parts[0] !== 'app_tab') {
            return null;
        }
        return self::APP_MODULES[$parts[1]][1][$parts[2]][1] ?? null;
    }

    /**
     * Gives every role (except developer, which needs none) a row for each
     * APP_TAB_KEYS key it has no row for yet.
     *
     * A missing row means "denied", and the rows only come from
     * access/migration.sql. A database migrated before a key existed — or
     * one that never ran the migration's later sections, as on the live
     * server — never got them, so the console showed Supplementary and hid
     * Trim and the newer Prefixes. Main-console tabs default to allowed
     * (see the migration's section 7), so the missing rows are filled in
     * here on first use. INSERT IGNORE on the (role, tab_key) unique key
     * never touches an existing row: a tab an admin switched off stays off.
     * Checked once per request, and only written when something is missing.
     *
     * A per-module tab key (app_tab:supplementary:edit) starts as whatever
     * the role had on the shared key it replaces (app_tab:edit — see
     * APP_MODULES), so a role that had Edit switched off keeps it off in
     * every module. The first time the per-module keys are made, each user's
     * own override on a shared key is carried over the same way.
     */
    private static function ensureAppTabDefaults(PDO $pdo): void
    {
        if (self::$appDefaultsEnsured) {
            return;
        }
        self::$appDefaultsEnsured = true;

        try {
            // Only the rows of the roles filled in below count. Counting every
            // row let developer rows (or a role's leftovers) make up the total
            // while admin and customer still lacked the newest keys, so a new
            // tab (Plug Lookup, Incomplete VINs) never got its rows and stayed
            // hidden on such a database.
            $in = self::inClause('k', self::APP_TAB_KEYS);
            $have = $pdo->prepare(
                "SELECT COUNT(*) FROM `5_priv_admin_permissions`
                 WHERE `tab_key` IN ({$in['sql']})
                   AND `role` IN (SELECT `name` FROM `5_priv_roles` WHERE `name` <> 'developer')"
            );
            $have->execute($in['params']);
            $roleNames = $pdo->query("SELECT `name` FROM `5_priv_roles` WHERE `name` <> 'developer'")->fetchAll(PDO::FETCH_COLUMN);
            if ((int) $have->fetchColumn() >= count($roleNames) * count(self::APP_TAB_KEYS)) {
                return;
            }

            // Made for the first time: no per-module tab row exists yet.
            $firstTime = (int) $pdo->query(
                "SELECT COUNT(*) FROM `5_priv_admin_permissions` WHERE `tab_key` LIKE 'app_tab:%:%'"
            )->fetchColumn() === 0;

            $legacy = [];
            foreach ($pdo->query(
                "SELECT `role`, `tab_key`, `allowed` FROM `5_priv_admin_permissions`
                 WHERE `tab_key` IN ('app_tab:add', 'app_tab:edit', 'app_tab:duplicate', 'app_tab:manage')"
            )->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $legacy[$row['role'] . '|' . $row['tab_key']] = (int) $row['allowed'];
            }

            $pdo->beginTransaction();
            $ins = $pdo->prepare(
                'INSERT IGNORE INTO `5_priv_admin_permissions` (`role`, `tab_key`, `allowed`) VALUES (:role, :tab_key, :allowed)'
            );
            foreach ($roleNames as $role) {
                foreach (self::APP_TAB_KEYS as $key) {
                    $old = self::legacyTabKey($key);
                    $allowed = $old !== null ? ($legacy[$role . '|' . $old] ?? 1) : 1;
                    if (isset(self::FEATURE_DEFAULTS[$key])) {
                        $who = self::FEATURE_DEFAULTS[$key];
                        $allowed = ($who === '*' || in_array(strtolower((string) $role), $who, true)) ? 1 : 0;
                    }
                    $ins->execute(['role' => $role, 'tab_key' => $key, 'allowed' => $allowed]);
                }
            }

            if ($firstTime) {
                $insUser = $pdo->prepare(
                    'INSERT IGNORE INTO `5_priv_admin_user_permissions` (`user_id`, `tab_key`, `allowed`) VALUES (:user_id, :tab_key, :allowed)'
                );
                $overrides = $pdo->query(
                    "SELECT `user_id`, `tab_key`, `allowed` FROM `5_priv_admin_user_permissions`
                     WHERE `tab_key` IN ('app_tab:add', 'app_tab:edit', 'app_tab:duplicate', 'app_tab:manage')"
                )->fetchAll(PDO::FETCH_ASSOC);
                foreach ($overrides as $row) {
                    foreach (self::APP_TAB_KEYS as $key) {
                        if (self::legacyTabKey($key) === $row['tab_key']) {
                            $insUser->execute(['user_id' => (int) $row['user_id'], 'tab_key' => $key, 'allowed' => (int) $row['allowed']]);
                        }
                    }
                }
            }
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // The check below still answers from whatever rows exist.
            error_log('Permission::ensureAppTabDefaults — ' . $e->getMessage());
        }
    }

    /**
     * The admin console's own tab candidates — static tabs plus one
     * db_table:<name> per table TableRegistry currently exposes. Single
     * source of truth for AccessController::boot() (which tabs render) and
     * allValidTabKeys() below (which tab_keys the Permissions matrix may
     * show) so the two can never drift apart the way they did before this
     * existed.
     *
     * @return array<int, string>
     */
    public static function adminTabCandidates(): array
    {
        // Names only: no row is counted for a tab key (TableRegistry::tableNames()).
        $tableTabs = array_map(
            static fn(string $name): string => 'db_table:' . $name,
            TableRegistry::tableNames()
        );

        return array_merge(self::STATIC_ADMIN_TAB_KEYS, $tableTabs);
    }

    /**
     * Every tab_key that could actually be granted right now, across both
     * namespaces the Permissions & Roles matrix edits in one screen: the
     * admin console's own tabs (adminTabCandidates()) and the main workflow
     * console's (APP_TAB_KEYS). Used to keep the matrix from showing a row
     * for a table that was renamed, dropped, or hidden from the admin
     * console — RENAME TABLE/DROP TABLE change the schema, not any
     * already-seeded row in 5_priv_admin_permissions, so without this
     * filter a renamed-away table's tab_key (e.g. the old `db_table:trim`)
     * lingers in the matrix forever, editable but pointing at nothing.
     *
     * @return array<int, string>
     */
    public static function allValidTabKeys(): array
    {
        return array_merge(self::adminTabCandidates(), self::APP_TAB_KEYS);
    }

    /**
     * @param array<int, string> $values
     * @return array{sql: string, params: array<string, mixed>}
     */
    private static function inClause(string $paramPrefix, array $values): array
    {
        $placeholders = [];
        $params = [];
        foreach (array_values($values) as $i => $v) {
            $key = $paramPrefix . $i;
            $placeholders[] = ':' . $key;
            $params[$key] = $v;
        }
        return ['sql' => implode(', ', $placeholders), 'params' => $params];
    }

    /**
     * $userId, when given, lets a per-user row in 5_priv_admin_user_permissions
     * win outright over the role's own row — in either direction (it can
     * grant something the role denies, or revoke something the role
     * grants). An absent user row falls back to the role default exactly as
     * before.
     */
    public static function can(string $role, string $tabKey, ?int $userId = null): bool
    {
        // developer, not admin: developer is the system's own
        // maintainer/vendor account and is never restricted, in either
        // direction — not even by a per-user override below. admin is the
        // client-facing role and is deliberately an ordinary, restrictable
        // one, same as customer.
        if ($role === 'developer') {
            return true;
        }

        $pdo = self::pdo();
        if (in_array($tabKey, self::APP_TAB_KEYS, true)) {
            self::ensureAppTabDefaults($pdo);
        }

        if ($userId !== null) {
            $stmt = $pdo->prepare(
                'SELECT `allowed` FROM `5_priv_admin_user_permissions` WHERE `user_id` = :user_id AND `tab_key` = :tab_key'
            );
            $stmt->execute(['user_id' => $userId, 'tab_key' => $tabKey]);
            $override = $stmt->fetchColumn();
            if ($override !== false) {
                return (bool) $override;
            }
        }

        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM `5_priv_admin_permissions` WHERE `role` = :role AND `tab_key` = :tab_key AND `allowed` = 1'
        );
        $stmt->execute(['role' => $role, 'tab_key' => $tabKey]);

        return ((int) $stmt->fetchColumn()) > 0;
    }

    /**
     * Batched form — avoids an N+1 permission check when filtering a dynamic
     * tab list (e.g. one row per database table) on every boot call.
     *
     * @param array<int, string> $candidateKeys
     * @return array<int, string>
     */
    public static function permittedTabs(string $role, array $candidateKeys, ?int $userId = null): array
    {
        if ($candidateKeys === []) {
            return [];
        }

        if ($role === 'developer') {
            return $candidateKeys;
        }

        $pdo = self::pdo();
        if (array_intersect($candidateKeys, self::APP_TAB_KEYS) !== []) {
            self::ensureAppTabDefaults($pdo);
        }
        $in = self::inClause('k', $candidateKeys);

        $stmt = $pdo->prepare(
            "SELECT `tab_key` FROM `5_priv_admin_permissions`
             WHERE `role` = :role AND `tab_key` IN ({$in['sql']}) AND `allowed` = 1"
        );
        $stmt->execute(array_merge(['role' => $role], $in['params']));
        $allowed = $stmt->fetchAll(PDO::FETCH_COLUMN);

        // Keyed in lowercase: the IN () above matches tab_keys ignoring case
        // (the column's collation), so `db_table:3V_supplementary` finds a
        // row stored as `db_table:3v_supplementary` — the lookups below must
        // too, or a table whose real name has capitals (Linux hosting) loses
        // its tab.
        $result = array_flip(array_map('strtolower', $allowed));

        if ($userId !== null) {
            // Every override row for this user among the candidates — an
            // allowed=1 row adds a key the role lacked, an allowed=0 row
            // removes one the role granted.
            $in2 = self::inClause('k', $candidateKeys);
            $stmt = $pdo->prepare(
                "SELECT `tab_key`, `allowed` FROM `5_priv_admin_user_permissions`
                 WHERE `user_id` = :user_id AND `tab_key` IN ({$in2['sql']})"
            );
            $stmt->execute(array_merge(['user_id' => $userId], $in2['params']));
            $overrides = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($overrides as $row) {
                if ((int) $row['allowed'] === 1) {
                    $result[strtolower((string) $row['tab_key'])] = true;
                } else {
                    unset($result[strtolower((string) $row['tab_key'])]);
                }
            }
        }

        return array_values(array_filter($candidateKeys, static fn(string $k): bool => isset($result[strtolower($k)])));
    }

    /**
     * Full role -> tab_key -> allowed matrix, for the Permissions UI.
     * Only rows for roles that actually exist are considered — admin never
     * appears (its access is unconditional and not editable here). Also
     * filtered to allValidTabKeys() — a row left over from a table that has
     * since been renamed, dropped, or hidden from the admin console (e.g.
     * the old `db_table:trim` after trim became vehicleprices) would
     * otherwise sit in the matrix forever, editable but grantable for
     * nothing.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function matrix(): array
    {
        // The matrix lists only rows that exist, so a console tab whose row
        // was never seeded (Prefixes, on a database migrated before it
        // existed) had no line here to switch on.
        self::ensureAppTabDefaults(self::pdo());

        $stmt = self::pdo()->query(
            'SELECT `id`, `role`, `tab_key`, `allowed`, `updated_at` FROM `5_priv_admin_permissions` ORDER BY `role` ASC, `tab_key` ASC'
        );
        $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        // Ignoring case, as permittedTabs() — a row for `db_table:3v_supplementary`
        // is the row for the `3V_supplementary` table on a Linux server.
        $validKeys = self::allValidTabKeys();
        $valid = array_flip(array_map('strtolower', $validKeys));

        $rows = array_values(array_filter($rows, static fn(array $r): bool => isset($valid[strtolower((string) $r['tab_key'])])));

        // A tab no role has a row for yet (a table added since, like plugdetails,
        // apref or 3V_mayt) is listed too, off for every role, so it can be
        // switched on here. Ticking it makes the row (setAllowed()).
        $have = [];
        foreach ($rows as $r) {
            $have[strtolower((string) $r['role']) . '|' . strtolower((string) $r['tab_key'])] = true;
        }
        $roles = array_values(array_filter(Role::names(), static fn(string $r): bool => $r !== 'developer'));
        foreach ($validKeys as $key) {
            foreach ($roles as $role) {
                if (!isset($have[strtolower($role) . '|' . strtolower($key)])) {
                    $rows[] = ['id' => null, 'role' => $role, 'tab_key' => $key, 'allowed' => 0, 'updated_at' => null];
                    $have[strtolower($role) . '|' . strtolower($key)] = true;
                }
            }
        }
        return $rows;
    }

    /**
     * Every tab key a permission can be set for, as listed (allValidTabKeys()),
     * keyed in lower case: the key a request names, matched ignoring case.
     *
     * @return array<string, string>
     */
    public static function validKeyMap(): array
    {
        $map = [];
        foreach (self::allValidTabKeys() as $k) {
            $map[strtolower($k)] = $k;
        }
        return $map;
    }

    /**
     * One user's overrides, saved together (the "specific user" popup's
     * Submit): each change is allow, deny or inherit (the override removed,
     * so the role decides). All or nothing.
     *
     * @param array<int, array{tab_key: string, mode: string}> $changes
     */
    public static function saveUserOverrides(int $userId, array $changes): void
    {
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            foreach ($changes as $c) {
                if ($c['mode'] === 'inherit') {
                    self::clearUserOverride($userId, $c['tab_key']);
                } else {
                    self::setUserAllowed($userId, $c['tab_key'], $c['mode'] === 'allow');
                }
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Every per-user override row for one user, for the Permissions UI's
     * "specific user" scope — the frontend diffs this against the role
     * matrix it already has to show which cells are overridden vs inherited.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function userOverrides(int $userId): array
    {
        $stmt = self::pdo()->prepare(
            'SELECT `id`, `user_id`, `tab_key`, `allowed`, `updated_at` FROM `5_priv_admin_user_permissions`
             WHERE `user_id` = :user_id ORDER BY `tab_key` ASC'
        );
        $stmt->execute(['user_id' => $userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function setAllowed(string $role, string $tabKey, bool $allowed): void
    {
        $pdo = self::pdo();
        $stmt = $pdo->prepare('SELECT `id` FROM `5_priv_admin_permissions` WHERE `role` = :role AND `tab_key` = :tab_key');
        $stmt->execute(['role' => $role, 'tab_key' => $tabKey]);
        $existing = $stmt->fetchColumn();

        if ($existing !== false) {
            $upd = $pdo->prepare('UPDATE `5_priv_admin_permissions` SET `allowed` = :allowed WHERE `role` = :role AND `tab_key` = :tab_key');
            $upd->execute(['allowed' => $allowed ? 1 : 0, 'role' => $role, 'tab_key' => $tabKey]);
        } else {
            $ins = $pdo->prepare('INSERT INTO `5_priv_admin_permissions` (`role`, `tab_key`, `allowed`) VALUES (:role, :tab_key, :allowed)');
            $ins->execute(['role' => $role, 'tab_key' => $tabKey, 'allowed' => $allowed ? 1 : 0]);
        }
    }

    public static function setUserAllowed(int $userId, string $tabKey, bool $allowed): void
    {
        $pdo = self::pdo();
        $stmt = $pdo->prepare('SELECT `id` FROM `5_priv_admin_user_permissions` WHERE `user_id` = :user_id AND `tab_key` = :tab_key');
        $stmt->execute(['user_id' => $userId, 'tab_key' => $tabKey]);
        $existing = $stmt->fetchColumn();

        if ($existing !== false) {
            $upd = $pdo->prepare('UPDATE `5_priv_admin_user_permissions` SET `allowed` = :allowed WHERE `user_id` = :user_id AND `tab_key` = :tab_key');
            $upd->execute(['allowed' => $allowed ? 1 : 0, 'user_id' => $userId, 'tab_key' => $tabKey]);
        } else {
            $ins = $pdo->prepare('INSERT INTO `5_priv_admin_user_permissions` (`user_id`, `tab_key`, `allowed`) VALUES (:user_id, :tab_key, :allowed)');
            $ins->execute(['user_id' => $userId, 'tab_key' => $tabKey, 'allowed' => $allowed ? 1 : 0]);
        }
    }

    /** Reverts one cell back to "inherit from role" by deleting its override row. */
    public static function clearUserOverride(int $userId, string $tabKey): void
    {
        $stmt = self::pdo()->prepare('DELETE FROM `5_priv_admin_user_permissions` WHERE `user_id` = :user_id AND `tab_key` = :tab_key');
        $stmt->execute(['user_id' => $userId, 'tab_key' => $tabKey]);
    }
}
