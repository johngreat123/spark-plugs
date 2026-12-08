<?php

declare(strict_types=1);

/**
 * Input validation for every request (2026-12-03, user: "read and validate
 * all user inputs before saving, searching, updating or processing" - the
 * rules are written out, mapped to this system's fields, in
 * doc/INPUT_VALIDATION_RULES.md).
 *
 * Deny by default: every string a request carries - query string, JSON body,
 * form fields, and every cell of an imported sheet - must match the format of
 * its field. A value that does not is refused before any controller, query or
 * business rule runs; nothing is cleaned, trimmed or guessed. The refusal is
 * logged (user, time, field, reason - never the value itself, which may be
 * the attack) and answered with MESSAGE.
 *
 * One definition, two places: the same patterns go to the browser
 * (clientRules(), through /app-config.js and /access/config.js) and are
 * checked by js/input-policy.js before a request is sent. The patterns are
 * written in the syntax PCRE and JavaScript share (always with the u flag),
 * so the two checks cannot drift apart.
 *
 * Queries already use prepared statements everywhere, so SQL words in data
 * are not a danger in themselves; what is refused is the shape of an
 * injection ("' OR 1=1", "; DROP TABLE", "UNION SELECT", comment tricks),
 * not the words - a model or a note may say "select" or "update".
 */
final class InputPolicy
{
    public const MESSAGE = 'Invalid input detected. Only approved data for this field is allowed.';

    /** HTTP status of a refusal. */
    private const STATUS = 422;

    /** A field name (JSON key / form name / sheet heading). */
    private const KEY = '^[A-Za-z0-9_][A-Za-z0-9_ :.\-]{0,63}$';

    /**
     * Refused in every field: [reason, pattern, flags]. Checked in this order,
     * before the field's own format, so the log says what was found.
     */
    private const THREATS = [
        ['Control characters', '[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]', ''],
        ['HTML or markup', '[<>]|&#x?[0-9a-f]+;?|&(?:lt|gt|quot|amp|apos);', 'i'],
        ['Script code', 'javascript\s*:|vbscript\s*:|data\s*:\s*[a-z]+\/|\bon[a-z]{3,}\s*=|\b(?:eval|alert|prompt|settimeout|setinterval|fetch|function|constructor)\s*\(|\bdocument\s*\.|\bwindow\s*\.|\$\{|\{\{|\}\}|<%|%>', 'i'],
        ['URL or link', '\b(?:https?|ftp|ftps|sftp|file|ssh|mailto)\s*:|\/\/[a-z0-9]|\bwww\.|\b[a-z0-9\-]+\.(?:com|net|org|info|biz|xyz|io|ru|cn|top|site|online|app|dev|link|click)(?:\/|\s|$)', 'i'],
        // The shape of an injection, not SQL words: "select the trim from the
        // list" is a fine note (queries are prepared statements throughout).
        ['SQL injection pattern', '\'\s*(?:or|and|union|select)\b|\'\s*(?:;|--|#)|\b(?:or|and)\s+[0-9]+\s*=\s*[0-9]+\b|\bunion\b[\s\S]{0,30}\bselect\b|;\s*(?:drop|delete|insert|update|alter|truncate|create|exec|execute|grant|revoke|shutdown|select|declare)\b|\(\s*select\b|\bselect\s+(?:\*|@@|[a-z_]+\s*\()|\b(?:sleep|benchmark|load_file|pg_sleep|extractvalue|updatexml)\s*\(|\bwaitfor\s+delay\b|\binto\s+(?:out|dump)file\b|\binformation_schema\b|\bxp_[a-z]+|@@[a-z]+|\/\*|\*\/|\bdrop\s+(?:table|database)\b', 'i'],
        ['Command injection pattern', '\$\(|`[^`]*`|;\s*(?:rm|wget|curl|cat|ls|nc|bash|sh|powershell|cmd|chmod|chown|python|perl|php|del|format)\b|\|\s*(?:sh|bash|nc|cmd|powershell)\b|&&|\|\||\.\.[\/\\\\]|\bcmd\.exe\b|\/bin\/|\/etc\/passwd', 'i'],
        // 40+ characters of the base64 alphabet mixing lower case with upper
        // case or digits - not a long VIN list (upper case and digits only).
        ['Encoded (base64) content', '(?<![A-Za-z0-9+\/])(?=[A-Za-z0-9+\/]*[a-z])(?=[A-Za-z0-9+\/]*[A-Z0-9])[A-Za-z0-9+\/]{40,}|\bbase64\b', ''],
    ];

    /**
     * Each kind of field: [pattern, flags, max length, what it allows].
     * Every pattern also accepts '' (a blank box); whether a field is
     * required is the form's and the model's business, as before.
     */
    private const KINDS = [
        // A VIN or a VIN prefix as this system keeps them: letters and digits,
        // * for a masked position, the leading * some records carry, and the
        // hyphen of a Japanese chassis number (ACA20-0035722, plugdetails).
        // The n/a placeholder too (Prefixes' second VIN).
        'vin'      => ['^(?:\*?[A-Za-z0-9*][A-Za-z0-9*\-]{0,19}|[Nn]\/?[Aa][Pp]?)?$', '', 21, 'letters, digits, * and - (a VIN or chassis number)'],
        'vfam'     => ['^[A-Za-z0-9*]{0,17}$', '', 17, 'letters, digits and *'],
        // 2019, 2017-2030, or plugdetails' month.year: 05.2014, 11.2000 - 05.2007.
        'year'     => ['^(?:(?:[0-9]{2}\.)?[0-9]{4}(?:\s?[-–]\s?(?:[0-9]{2}\.)?[0-9]{4})?|[Nn]\/?[Aa][Pp]?)?$', '', 19, 'a 4-digit year, a range of years, or n/a'],
        'number'   => ['^(?:-?[0-9][0-9,]*(?:\.[0-9]+)?|[Nn]\/?[Aa][Pp]?)?$', '', 20, 'a number (or n/a)'],
        'int'      => ['^(?:[0-9]{1,12}(?:,[0-9]{1,12})*)?$', '', 2000, 'whole numbers'],
        'username' => ['^(?:[A-Za-z0-9][A-Za-z0-9._\-]{0,63})?$', '', 64, 'letters, digits, . _ and -'],
        'name'     => ['^(?:[\p{L}][\p{L}\p{M} \'’.\-]{0,99})?$', '', 100, 'letters, spaces, apostrophes, hyphens and full stops'],
        'date'     => ['^(?:[0-9]{4}-[0-9]{2}-[0-9]{2})?$', '', 10, 'a date (YYYY-MM-DD)'],
        'code'     => ['^[\p{L}\p{N} ._\/*?#()+,&\-]*$', '', 100, 'letters, digits and . _ / * ? # ( ) + , & -'],
        'token'    => ['^[A-Za-z0-9_\-]{0,128}$', '', 128, 'letters and digits'],
        // Anything else: words, numbers and ordinary punctuation, one line.
        'text'     => ['^[\p{L}\p{M}\p{N}\p{Zs}.,:;\'’‘"“”()\/&+#*?!=_%@\-–—\x60\\\\]*$', '', 255, 'letters, digits, spaces and ordinary punctuation'],
        // Notes, comments, messages: the same, over several lines.
        'longtext' => ['^[\p{L}\p{M}\p{N}\p{Zs}.,:;\'’‘"“”()\/&+#*?!=_%@\-–—\x60\\\\\r\n\t]*$', '', 2000, 'letters, digits, spaces, ordinary punctuation and new lines'],
    ];

    /** Fields whose kind is not plain text, by name (lower case). */
    private const FIELD_KINDS = [
        'vin' => 'vin', 'uservin' => 'vin', 'uservin2' => 'vin',
        'vfam' => 'vfam',
        'vinyear' => 'year', 'year' => 'year', 'genfr' => 'year', 'gento' => 'year',
        'yearfrom' => 'year', 'yearto' => 'year', 'partgenfr' => 'year', 'partgento' => 'year',
        'msrp' => 'number', 'price' => 'number', 'wholesaleprice' => 'number', 'proqty' => 'number',
        'id' => 'int', 'ids' => 'int', 'page' => 'int', 'pagesize' => 'int', 'user_id' => 'int',
        'supp_id' => 'int', 'sourceid' => 'int', 'minutes' => 'int',
        'limit' => 'int', 'offset' => 'int', 'recipient_id' => 'int', 'notification_id' => 'int',
        'vfamref' => 'int', 'vfamlen' => 'int', 'genlen' => 'int', 'yearpos' => 'code',
        'username' => 'username', 'staff' => 'username', 'user' => 'username',
        'fullname' => 'name',
        'afpartno' => 'code', 'oemno' => 'code', 'oem_no' => 'code', 'crossrefno' => 'code',
        'oemmanno' => 'code', 'oem_man_no' => 'code', 'localref' => 'code', 'makecode' => 'code',
        'modelcode' => 'code', 'plug_ngk_oem' => 'code', 'plug_denso_oem' => 'code',
        'serialfr' => 'code', 'serialto' => 'code', 'wmi' => 'code', 'vinprefix' => 'code',
        'module' => 'code', 'modulesub' => 'code', 'seriallen' => 'code',
        'sig' => 'token', 'supp_sig' => 'token', 'session_id' => 'token',
        'note' => 'longtext', 'notes' => 'longtext', 'comment' => 'longtext', 'complain' => 'longtext',
        'remarks' => 'longtext', 'message' => 'longtext', 'body' => 'longtext',
        'description' => 'longtext', 'maintenance_message' => 'longtext',
    ];

    /** The same names with a different kind on one group of routes. */
    private const ROUTE_KINDS = [
        // Activity History: its two dates.
        '/api/activity/' => ['from' => 'date', 'to' => 'date'],
        // Trim: replicate's "from" is a year; q is the VIN or VFAM searched.
        '/api/trim/' => ['from' => 'year', 'q' => 'vin'],
        // plugdetails / Apref Find: q may be a pasted list, one per line.
        '/api/sheet/' => ['q' => 'longtext'],
        // Plug Master's Create stages are numbered (a category's stage is "STAGE1").
        '/api/plugmaster/' => ['stage' => 'int'],
        // Upload Users: a draft's id is 16 hex characters, not a number
        // (2026-12-07: as 'int' it refused nearly every import).
        '/api/access/permissions/users-' => ['id' => 'token', 'replace' => 'token'],
    ];

    /** Fixed lists ("dropdowns" whose values are not learned), by name. */
    private const LISTS = [
        '/api/activity/' => ['period' => ['today', 'yesterday', 'week', 'month', 'custom', 'all']],
        '/api/notifications/' => ['to' => ['all', 'user'], 'audience' => ['', 'all', 'user']],
        '/api/access/notifications/' => ['to' => ['all', 'user'], 'audience' => ['', 'all', 'user'], 'mine' => ['', '0', '1']],
        '/api/access/permissions/' => ['status' => ['active', 'blocked']],
    ];

    /**
     * Never content-checked: secrets, whose every character is allowed and
     * which must not be logged, and the session's own tokens.
     */
    private const SECRET_FIELDS = [
        'password', 'current_password', 'new_password', 'confirm_password', 'password_confirm',
        'new_password_confirm', 'csrf_token', 'code', 'totp', 'recovery_code', 'secret', 'totp_secret', 'token',
    ];

    /** A file's bytes, checked cell by cell once read (checkGrid()). */
    private const FILE_FIELDS = [
        '/api/access/permissions/users-upload' => ['data'],
    ];

    /** Nothing to check: no input, or a stream. */
    private const SKIP_ROUTES = [
        '/api/events/stream',
        // The browser's own CSP report: read field by field, and only an
        // origin and a directive name kept (AccessSecurityController::cspReport).
        '/api/security/csp-report',
    ];

    /**
     * Every /api/ request, from index.php before routing. Answers 422 and
     * stops when anything fails.
     */
    public static function guardRequest(string $route): void
    {
        if (!str_starts_with($route, '/api/') || in_array($route, self::SKIP_ROUTES, true)) {
            return;
        }
        $bad = self::check($route, $_GET);
        if ($bad === null) {
            $raw = (string) file_get_contents('php://input');
            $type = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
            if ($raw !== '' && !str_contains($type, 'multipart/form-data') && !str_contains($type, 'application/x-www-form-urlencoded')) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $bad = self::check($route, $decoded);
                } elseif (json_last_error() !== JSON_ERROR_NONE) {
                    $bad = ['field' => '(request)', 'reason' => 'Not valid JSON'];
                }
            }
            if ($bad === null && $_POST !== []) {
                $bad = self::check($route, $_POST);
            }
        }
        if ($bad !== null) {
            self::refuse($route, $bad['field'], $bad['reason'], 'server');
        }
    }

    /**
     * The first problem in $data (nested arrays walked; a list's items take
     * the name of the list), or null.
     *
     * @param array<mixed> $data
     * @return array{field: string, reason: string}|null
     */
    public static function check(string $route, array $data, string $parent = ''): ?array
    {
        foreach ($data as $k => $v) {
            $name = is_int($k) ? $parent : (string) $k;
            if (!is_int($k) && !self::matches(self::KEY, '', $name)) {
                return ['field' => '(field name)', 'reason' => 'Invalid field name'];
            }
            if (is_array($v)) {
                $bad = self::check($route, $v, $name);
                if ($bad !== null) {
                    return $bad;
                }
                continue;
            }
            if (!is_string($v)) {
                continue; // numbers, true / false, null
            }
            $reason = self::problem($route, $name, $v);
            if ($reason !== null) {
                return ['field' => $name, 'reason' => $reason];
            }
        }
        return null;
    }

    /** Why $value is not allowed in field $name, or null when it is. */
    public static function problem(string $route, string $name, string $value): ?string
    {
        $key = strtolower($name);
        if (in_array($key, self::SECRET_FIELDS, true)) {
            return null;
        }
        foreach (self::FILE_FIELDS as $r => $names) {
            if ($route === $r && in_array($key, $names, true)) {
                return null;
            }
        }
        if ($value === '') {
            return null;
        }
        foreach (self::THREATS as [$reason, $pattern, $flags]) {
            if (self::matches($pattern, $flags, $value)) {
                return $reason;
            }
        }
        foreach (self::LISTS as $prefix => $lists) {
            if (str_starts_with($route, $prefix) && isset($lists[$key])) {
                return in_array($value, $lists[$key], true) ? null : 'Not one of the listed values';
            }
        }
        $kind = self::kindOf($route, $key);
        [$pattern, $flags, $max] = self::KINDS[$kind];
        if (mb_strlen($value) > $max) {
            return 'Too long (at most ' . $max . ' characters)';
        }
        if (!self::matches($pattern, $flags, $value)) {
            return 'Characters not allowed for this field (' . self::KINDS[$kind][3] . ')';
        }
        if ($kind === 'date') {
            [$y, $m, $d] = array_map('intval', explode('-', $value));
            if (!checkdate($m, $d, $y)) {
                return 'Not a valid date';
            }
        }
        return null;
    }

    private static function kindOf(string $route, string $key): string
    {
        foreach (self::ROUTE_KINDS as $prefix => $kinds) {
            if (str_starts_with($route, $prefix) && isset($kinds[$key])) {
                return $kinds[$key];
            }
        }
        return self::FIELD_KINDS[$key] ?? 'text';
    }

    /**
     * An imported sheet, row by row: the first row names the columns.
     *
     * @param array<int, array<int, mixed>> $grid
     * @return array{field: string, reason: string, row: int}|null
     */
    public static function checkGrid(string $route, array $grid): ?array
    {
        $head = array_map(static fn ($h): string => trim((string) $h), $grid[0] ?? []);
        foreach ($head as $h) {
            if ($h !== '' && !self::matches(self::KEY, '', $h)) {
                return ['field' => '(column heading)', 'reason' => 'Invalid column name', 'row' => 1];
            }
        }
        foreach (array_slice($grid, 1, null, true) as $i => $row) {
            foreach ((array) $row as $c => $cell) {
                if ($cell === null || is_int($cell) || is_float($cell) || is_bool($cell)) {
                    continue;
                }
                $name = $head[$c] ?? ('column ' . ($c + 1));
                $reason = self::problem($route, $name !== '' ? $name : 'text', (string) $cell);
                if ($reason !== null) {
                    return ['field' => $name, 'reason' => $reason, 'row' => (int) $i + 1];
                }
            }
        }
        return null;
    }

    /**
     * Logs the refusal and answers it. The value is never logged or echoed:
     * it may be the attack.
     */
    public static function refuse(string $route, string $field, string $reason, string $source, ?int $row = null): never
    {
        self::log($route, $field, $reason, $source, $row);
        http_response_code(self::STATUS);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'message' => self::MESSAGE,
            'invalid' => array_filter(['field' => $field, 'reason' => $reason, 'row' => $row], static fn ($v): bool => $v !== null),
        ]);
        exit;
    }

    /** One `input_rejected` line in the activity log. */
    public static function log(string $route, string $field, string $reason, string $source, ?int $row = null): void
    {
        require_once __DIR__ . '/../access/models/ActivityLog.php';
        ActivityLog::record('input_rejected', null, null, array_filter([
            'field'  => mb_substr($field, 0, 64),
            'reason' => mb_substr($reason, 0, 120),
            'where'  => mb_substr($route, 0, 120),
            'row'    => $row,
            'source' => $source,
        ], static fn ($v): bool => $v !== null));
        // The security log, and a ban for an address that keeps sending what
        // is refused (core/ThreatGuard.php). Only requests the server itself
        // refused: the browser reporting a typing mistake, or a bad cell in an
        // uploaded sheet, is not an attack.
        if ($source === 'server') {
            require_once __DIR__ . '/ThreatGuard.php';
            ThreatGuard::noteRejected($route, $field, $reason);
        }
    }

    /**
     * The rules for js/input-policy.js: the same patterns, kinds, names and
     * lists, so the browser refuses exactly what the server would.
     *
     * @return array<string, mixed>
     */
    public static function clientRules(): array
    {
        $kinds = [];
        foreach (self::KINDS as $name => [$p, $f, $max, $what]) {
            $kinds[$name] = ['src' => $p, 'flags' => $f, 'max' => $max, 'what' => $what];
        }
        return [
            'message'    => self::MESSAGE,
            'key'        => self::KEY,
            'threats'    => array_map(static fn (array $t): array => ['reason' => $t[0], 'src' => $t[1], 'flags' => $t[2]], self::THREATS),
            'kinds'      => $kinds,
            'fields'     => self::FIELD_KINDS,
            'routeKinds' => self::ROUTE_KINDS,
            'lists'      => self::LISTS,
            'secret'     => self::SECRET_FIELDS,
            'fileFields' => self::FILE_FIELDS,
            'skip'       => self::SKIP_ROUTES,
        ];
    }

    private static function matches(string $pattern, string $flags, string $value): bool
    {
        return preg_match('~' . $pattern . '~u' . $flags, $value) === 1;
    }
}
