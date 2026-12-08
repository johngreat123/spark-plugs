<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/Database.php';
require_once __DIR__ . '/ActivityLog.php';

/**
 * The password rule, for every place a person chooses a password: the
 * self-service change in the workflow console (and the forced one after a
 * reset, a new account, or an admin's "require a change"), and the admin
 * console's Add User / Edit all / Upload Users. Temporary passwords the system
 * generates (admin reset) are not checked here - they are 64 random bits, and
 * the account must replace them at next sign-in anyway (see AccountSecurity).
 *
 * The admin decides the rules (user, 2026-11-18), on Permissions & Roles ->
 * Password Policy: the shortest length; lowercase, uppercase, a number, a
 * symbol each required or not; the username refused or not; common passwords
 * refused or not; how many previous passwords cannot be used again. Until an
 * admin sets them, any password is accepted (DEFAULTS) - none of the character
 * kinds is required.
 *
 * The rules in force are the newest `password_policy` entry in
 * `5_priv_admin_activity_log` (its details hold them) - the append-only log
 * AccountSecurity already reads "must change password" from - so no column
 * was added, and every change is on record with who made it.
 *
 * One user can have rules of their own (user, 2026-11-18): the newest
 * `password_policy_user` entry for that user (record_id = their id) holds
 * them, and they replace the general rules for that user only. An entry whose
 * rules are null puts the user back on the general policy. Still no new table
 * or column.
 */
final class PasswordPolicy
{
    /** The action whose newest log entry holds the rules in force. */
    public const LOG_ACTION = 'password_policy';

    /** The action whose newest entry for a user holds that user's own rules (or null: the general ones). */
    public const USER_ACTION = 'password_policy_user';

    /** The table those per-user entries name, as AccountSecurity's do. */
    private const USER_TABLE = '5_priv_users';

    /** The range an admin can set the shortest length in. */
    public const LENGTH_FLOOR = 1;
    public const LENGTH_CEIL = 64;

    /** Previous passwords that can be refused (PasswordHistory keeps 10). */
    public const HISTORY_CEIL = 10;

    /** No rule set by an admin yet: any password (user, 2026-11-18). */
    public const DEFAULTS = [
        'min_length'  => 1,
        'lower'       => false,
        'upper'       => false,
        'digit'       => false,
        'symbol'      => false,
        'no_username' => false,
        'no_common'   => false,
        'history'     => 0,
    ];

    /**
     * Refused when no_common is on, once trailing digits and symbols are
     * stripped and case is folded, so "Password123!" is caught with "password".
     */
    private const COMMON = [
        'password', 'passw', 'qwerty', 'qwertyuiop', 'letmein', 'welcome', 'admin',
        'administrator', 'iloveyou', 'monkey', 'dragon', 'football', 'baseball',
        'sunshine', 'princess', 'master', 'login', 'changeme', 'secret', 'abc',
        'abcdef', 'trustno', 'default', 'developer', 'quickfix', 'workflow',
    ];

    /** @var array<string, int|bool>|null */
    private static ?array $cache = null;

    /** @var array<int, array<string, int|bool>|null> user id => their own rules, or null (the general ones) */
    private static array $userCache = [];

    /**
     * The rules in force: for a user with their own, theirs; else the newest
     * general rules the admin saved, else DEFAULTS.
     *
     * @return array{min_length: int, lower: bool, upper: bool, digit: bool, symbol: bool, no_username: bool, no_common: bool, history: int}
     */
    public static function rules(?int $userId = null): array
    {
        if ($userId !== null && $userId > 0) {
            $own = self::ownRules($userId);
            if ($own !== null) {
                return $own;
            }
        }
        if (self::$cache !== null) {
            return self::$cache;
        }
        $rules = self::DEFAULTS;
        try {
            $stmt = Database::connection()->pdo->prepare(
                'SELECT `details` FROM `5_priv_admin_activity_log` WHERE `action` = ? ORDER BY `id` DESC LIMIT 1'
            );
            $stmt->execute([self::LOG_ACTION]);
            $raw = $stmt->fetchColumn();
            $saved = $raw !== false ? json_decode((string) $raw, true) : null;
            if (is_array($saved) && is_array($saved['rules'] ?? null)) {
                $rules = self::clean($saved['rules']);
            }
        } catch (\Throwable $e) {
            // Unreadable: the defaults, as before any admin set the rules.
            error_log('PasswordPolicy::rules — ' . $e->getMessage());
        }
        return self::$cache = $rules;
    }

    /**
     * Rules as sent, made whole and kept in range.
     *
     * @param array<string, mixed> $in
     * @return array{min_length: int, lower: bool, upper: bool, digit: bool, symbol: bool, no_username: bool, no_common: bool, history: int}
     */
    public static function clean(array $in): array
    {
        $out = self::DEFAULTS;
        $out['min_length'] = max(self::LENGTH_FLOOR, min(self::LENGTH_CEIL, (int) ($in['min_length'] ?? self::DEFAULTS['min_length'])));
        foreach (['lower', 'upper', 'digit', 'symbol', 'no_username', 'no_common'] as $k) {
            $out[$k] = filter_var($in[$k] ?? false, FILTER_VALIDATE_BOOLEAN);
        }
        $out['history'] = max(0, min(self::HISTORY_CEIL, (int) ($in['history'] ?? 0)));
        return $out;
    }

    /**
     * Saves the rules (a new log entry) and returns them as now in force, or
     * null when the save did not take (the log could not be written).
     *
     * @param array<string, mixed> $in
     * @return array<string, int|bool>|null
     */
    public static function save(array $in): ?array
    {
        $rules = self::clean($in);
        ActivityLog::record(self::LOG_ACTION, '5_priv_app_settings', '1', ['rules' => $rules]);
        self::$cache = null;
        return self::rules() === $rules ? $rules : null;
    }

    /**
     * A user's own rules, or null when they follow the general policy.
     *
     * @return array<string, int|bool>|null
     */
    public static function ownRules(int $userId): ?array
    {
        if (array_key_exists($userId, self::$userCache)) {
            return self::$userCache[$userId];
        }
        $own = null;
        try {
            $stmt = Database::connection()->pdo->prepare(
                'SELECT `details` FROM `5_priv_admin_activity_log`
                 WHERE `action` = ? AND `table_name` = ? AND `record_id` = ? ORDER BY `id` DESC LIMIT 1'
            );
            $stmt->execute([self::USER_ACTION, self::USER_TABLE, (string) $userId]);
            $raw = $stmt->fetchColumn();
            $saved = $raw !== false ? json_decode((string) $raw, true) : null;
            if (is_array($saved) && is_array($saved['rules'] ?? null)) {
                $own = self::clean($saved['rules']);
            }
        } catch (\Throwable $e) {
            // Unreadable: the general rules, as for a user with none of their own.
            error_log('PasswordPolicy::ownRules — ' . $e->getMessage());
        }
        return self::$userCache[$userId] = $own;
    }

    /**
     * Every user with rules of their own, in one query: id => rules.
     *
     * @return array<int, array<string, int|bool>>
     */
    public static function ownRulesAll(): array
    {
        $out = [];
        try {
            $stmt = Database::connection()->pdo->prepare(
                'SELECT l.`record_id`, l.`details` FROM `5_priv_admin_activity_log` l
                 JOIN (SELECT MAX(`id`) AS `id` FROM `5_priv_admin_activity_log`
                       WHERE `action` = ? AND `table_name` = ? GROUP BY `record_id`) n ON n.`id` = l.`id`'
            );
            $stmt->execute([self::USER_ACTION, self::USER_TABLE]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $saved = json_decode((string) $r['details'], true);
                if (is_array($saved) && is_array($saved['rules'] ?? null)) {
                    $out[(int) $r['record_id']] = self::clean($saved['rules']);
                }
            }
        } catch (\Throwable $e) {
            error_log('PasswordPolicy::ownRulesAll — ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * Gives one user rules of their own ($in), or puts them back on the
     * general policy ($in null). True when the log now says so.
     *
     * @param array<string, mixed>|null $in
     */
    public static function saveForUser(int $userId, string $username, ?array $in): bool
    {
        $rules = $in === null ? null : self::clean($in);
        ActivityLog::record(self::USER_ACTION, self::USER_TABLE, (string) $userId, ['username' => $username, 'rules' => $rules]);
        unset(self::$userCache[$userId]);
        return self::ownRules($userId) === $rules;
    }

    /** The shortest password accepted (for this user, when given). */
    public static function minLength(?int $userId = null): int
    {
        return self::rules($userId)['min_length'];
    }

    /** Previous passwords a new one must differ from; 0 = none. */
    public static function historyDepth(?int $userId = null): int
    {
        return self::rules($userId)['history'];
    }

    /** Shown under every "new password" field, so the rule is read before it is failed. */
    public static function hint(?int $userId = null): string
    {
        return self::describe(self::rules($userId));
    }

    /**
     * Any set of rules in the words users read.
     *
     * @param array<string, int|bool> $r
     */
    public static function describe(array $r): string
    {
        $r = self::clean($r);
        $need = self::kindsRequired($r);
        $parts = [];
        if ($r['min_length'] > 1) {
            $parts[] = 'At least ' . $r['min_length'] . ' characters';
        }
        if ($need !== []) {
            $parts[] = ($parts === [] ? 'With ' : 'with ') . self::listWords($need);
        }
        $text = $parts === [] ? 'Any password.' : implode(', ', $parts) . '.';
        if ($r['no_username']) {
            $text .= ' Must not contain your username.';
        }
        if ($r['no_common']) {
            $text .= ' Not a common password.';
        }
        if ($r['history'] > 0) {
            $text .= ' Not one of your last ' . $r['history'] . ' password' . ($r['history'] === 1 ? '' : 's') . '.';
        }
        return $text;
    }

    /**
     * @return string|null the reason it is refused, or null if it passes
     */
    public static function check(string $password, string $username = '', ?int $userId = null): ?string
    {
        $r = self::rules($userId);
        if ($password === '') {
            return 'Enter a password.';
        }
        if (mb_strlen($password) < $r['min_length']) {
            return 'Password must be at least ' . $r['min_length'] . ' characters.';
        }

        // bcrypt (PASSWORD_DEFAULT) reads only the first 72 bytes; beyond
        // that, extra characters would look like security and add none.
        if (strlen($password) > 72) {
            return 'Password must be at most 72 bytes long.';
        }

        $missing = [];
        foreach (self::KINDS as $k => [$pattern, $words]) {
            if ($r[$k] && !preg_match($pattern, $password)) {
                $missing[] = $words;
            }
        }
        if ($missing !== []) {
            return 'Password must have ' . self::listWords($missing) . '.';
        }

        $username = trim($username);
        if ($r['no_username'] && $username !== '' && mb_stripos($password, $username) !== false) {
            return 'Password must not contain the username.';
        }

        if ($r['no_common']) {
            $core = rtrim(mb_strtolower($password), "0123456789!@#\$%^&*()-_=+.,?~ ");
            if (in_array($core, self::COMMON, true)) {
                return 'That password is too common. Choose something less guessable.';
            }
        }

        return null;
    }

    /** Each character kind: the rule key, its test, its words. */
    private const KINDS = [
        'lower'  => ['/\p{Ll}/u', 'a lowercase letter'],
        'upper'  => ['/\p{Lu}/u', 'an uppercase letter'],
        'digit'  => ['/[0-9]/', 'a number'],
        'symbol' => ['/[^\p{L}0-9]/u', 'a symbol'],
    ];

    /**
     * @param array<string, int|bool> $r
     * @return list<string>
     */
    private static function kindsRequired(array $r): array
    {
        $need = [];
        foreach (self::KINDS as $k => [, $words]) {
            if ($r[$k]) {
                $need[] = $words;
            }
        }
        return $need;
    }

    /** @param list<string> $words "a, b and c" */
    private static function listWords(array $words): string
    {
        if (count($words) < 2) {
            return (string) ($words[0] ?? '');
        }
        $last = array_pop($words);
        return implode(', ', $words) . ' and ' . $last;
    }
}
