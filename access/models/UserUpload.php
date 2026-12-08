<?php

declare(strict_types=1);

require_once __DIR__ . '/../../core/SheetReader.php';
require_once __DIR__ . '/../../core/SheetWriter.php';
require_once __DIR__ . '/AccessUser.php';
require_once __DIR__ . '/Role.php';

/**
 * Upload Users: many accounts at once from a sheet of Full name, Username and
 * Role. An uploaded file is read into a draft, kept per admin until its users
 * have been added or it is cleared, so it can be left, come back to, edited in
 * the sheet, added to or replaced. A draft holds names, usernames and roles,
 * never a password, in storage/, which the web server refuses to serve.
 *
 * Every account starts on its own random temporary password (tempPassword(),
 * 2026-12-07; it used to be 12345 for all of them). The admin sees each once,
 * with the sign-in PDF to send; the server keeps only the hash. The
 * controller's `user_create` log row makes the account replace it at first
 * sign-in (see AccountSecurity), and it stops working after the Security
 * page's "temporary password life" (72 hours) when that guard enforces.
 */
final class UserUpload
{
    public const ROLES = ['admin', 'customer'];
    public const MAX_ROWS = 500;
    public const MAX_BYTES = 2097152;
    /** Rows per import request: hashing is slow on purpose, and a host cuts long requests off. */
    public const BATCH = 40;

    private const FULLNAME_MAX = 100;
    private const USERNAME_MAX = 50;

    /**
     * A temporary password easy to read aloud or type from a PDF: three groups
     * of four from letters and digits that can't be mistaken for each other
     * (no 0/O, 1/l/I). 12 characters from 54: about 69 bits.
     */
    public static function tempPassword(): string
    {
        $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
        $out = '';
        for ($i = 0; $i < 12; $i++) {
            $out .= $abc[random_int(0, strlen($abc) - 1)];
            if ($i === 3 || $i === 7) {
                $out .= '-';
            }
        }
        return $out;
    }

    public static function templateXlsx(): string
    {
        $w = new SheetWriter();
        $sheet = $w->addSheet('Users');
        $w->setTabColor($sheet, 'C9793D');
        $head = $w->addStyle(['bold' => true, 'border' => true, 'fill' => 'F6DDC8']);
        $body = $w->addStyle(['text' => true, 'unlocked' => true]);
        $last = self::MAX_ROWS + 1;

        $columns = [
            ['Full name', 32, 'The person\'s full name.'],
            ['Username', 24, 'What they sign in with. No spaces.'],
            ['Role', 16, 'admin or customer.'],
        ];
        foreach ($columns as $i => [$label, $width, $prompt]) {
            $c = $i + 1;
            $name = SheetWriter::colName($c);
            $w->setCell($sheet, 1, $c, $label, $head);
            $w->setColumn($sheet, $c, $width, $body);
            $rule = ['title' => $label, 'prompt' => $prompt];
            if ($label === 'Role') {
                $rule += ['values' => self::ROLES, 'strict' => true];
            }
            $w->addValidation($sheet, "{$name}2:{$name}{$last}", $rule);
        }
        $w->freeze($sheet, 0, 1);
        return $w->toBytes();
    }

    /**
     * The rows of an uploaded file, as written in it.
     *
     * @return list<array{fullname: string, username: string, role: string}>
     * @throws RuntimeException with a message for the user
     */
    public static function read(string $path, string $originalName): array
    {
        $grid = SheetReader::read($path, $originalName);
        $key = static fn ($h): string => strtolower((string) preg_replace('/[^a-z]/i', '', (string) $h));
        $columns = array_flip(array_map($key, $grid[0] ?? []));
        foreach (['fullname' => 'Full name', 'username' => 'Username', 'role' => 'Role'] as $field => $label) {
            if (!isset($columns[$field])) {
                throw new RuntimeException("The first row must have the headers Full name, Username and Role. \"{$label}\" is missing.");
            }
        }

        $rows = [];
        foreach (array_slice($grid, 1) as $cells) {
            $row = [
                'fullname' => trim((string) ($cells[$columns['fullname']] ?? '')),
                'username' => trim((string) ($cells[$columns['username']] ?? '')),
                'role' => trim((string) ($cells[$columns['role']] ?? '')),
            ];
            if ($row['fullname'] !== '' || $row['username'] !== '' || $row['role'] !== '') {
                $rows[] = $row;
            }
        }
        if ($rows === []) {
            throw new RuntimeException('There are no users in this file. Add them under the headers.');
        }
        // Every cell against its column's format before anything is drafted
        // (core/InputPolicy.php): refused and logged, never cleaned.
        require_once __DIR__ . '/../../core/InputPolicy.php';
        $route = '/api/access/permissions/users-upload';
        foreach ($rows as $i => $row) {
            foreach (['fullname' => 'Full name', 'username' => 'Username', 'role' => 'Role'] as $field => $label) {
                $reason = InputPolicy::problem($route, $field, $row[$field]);
                if ($reason !== null) {
                    InputPolicy::log($route, $label, $reason, 'import', $i + 2);
                    throw new RuntimeException(InputPolicy::MESSAGE . " Row " . ($i + 2) . ", {$label}: {$reason}.");
                }
            }
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new RuntimeException('This file has ' . count($rows) . ' users. The most at once is ' . self::MAX_ROWS . '.');
        }
        return $rows;
    }

    /**
     * The rows and what is wrong with each. `line` is the row's number in the
     * sheet, which is what the messages refer to.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array{line: int, fullname: string, username: string, role: string, problem: ?string}>
     */
    public static function check(array $rows): array
    {
        $seen = [];
        $out = [];
        foreach (array_values($rows) as $i => $row) {
            $line = $i + 1;
            $fullname = trim((string) ($row['fullname'] ?? ''));
            $username = trim((string) ($row['username'] ?? ''));
            $role = strtolower(trim((string) ($row['role'] ?? '')));
            $key = mb_strtolower($username);

            $problem = null;
            if ($fullname === '') {
                $problem = 'Full name is missing.';
            } elseif (mb_strlen($fullname) > self::FULLNAME_MAX) {
                $problem = 'Full name is longer than ' . self::FULLNAME_MAX . ' characters.';
            } elseif ($username === '') {
                $problem = 'Username is missing.';
            } elseif (preg_match('/\s/u', $username)) {
                $problem = 'A username cannot have spaces.';
            } elseif (mb_strlen($username) > self::USERNAME_MAX) {
                $problem = 'Username is longer than ' . self::USERNAME_MAX . ' characters.';
            } elseif (!in_array($role, self::ROLES, true) || !Role::exists($role)) {
                $problem = 'Role must be admin or customer.';
            } elseif (isset($seen[$key])) {
                $problem = 'Same username as row ' . $seen[$key] . '.';
            } elseif (AccessUser::usernameTaken($username)) {
                $problem = 'This username already exists.';
            }
            $seen[$key] ??= $line;

            $out[] = ['line' => $line, 'fullname' => $fullname, 'username' => $username, 'role' => $role, 'problem' => $problem];
        }
        return $out;
    }

    // ------------------------------------------------------------- Drafts

    private static function userDir(int $userId): string
    {
        return dirname(__DIR__, 2) . '/storage/uploads/users/u' . $userId;
    }

    /** A draft's file; a made-up id never reaches the disk. */
    private static function draftPath(int $userId, string $id): string
    {
        if (!preg_match('/^[0-9a-f]{16}$/', $id)) {
            throw new RuntimeException('That file is no longer waiting.');
        }
        return self::userDir($userId) . '/' . $id . '.json';
    }

    /**
     * @return array{id: string, name: string, size: int, uploadedAt: string, rows: list<array<string, string>>}
     * @throws RuntimeException with a message for the user
     */
    public static function load(int $userId, string $id): array
    {
        $raw = @file_get_contents(self::draftPath($userId, $id));
        $draft = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($draft)) {
            throw new RuntimeException('That file is no longer waiting.');
        }
        return $draft;
    }

    /** @param array<string, mixed> $draft */
    public static function store(int $userId, array $draft): void
    {
        $dir = self::userDir($userId);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $json = json_encode($draft, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
        if ($json === false || @file_put_contents(self::draftPath($userId, (string) $draft['id']), $json, LOCK_EX) === false) {
            throw new RuntimeException('The server could not keep this file: storage/ is not writable.');
        }
    }

    public static function clear(int $userId, string $id): void
    {
        @unlink(self::draftPath($userId, $id));
    }

    /**
     * The admin's files waiting to be added, newest first.
     *
     * @return list<array{id: string, name: string, uploadedAt: string, rows: int, ready: int}>
     */
    public static function drafts(int $userId): array
    {
        $out = [];
        foreach (glob(self::userDir($userId) . '/*.json') ?: [] as $file) {
            try {
                $draft = self::load($userId, basename($file, '.json'));
            } catch (RuntimeException) {
                continue;
            }
            $checked = self::check($draft['rows']);
            $out[] = [
                'id' => $draft['id'],
                'name' => $draft['name'],
                'uploadedAt' => $draft['uploadedAt'],
                'rows' => count($checked),
                'ready' => count(array_filter($checked, static fn (array $r): bool => $r['problem'] === null)),
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($b['uploadedAt'], $a['uploadedAt']));
        return $out;
    }

    /**
     * Keeps an uploaded file's rows as a new draft, or in place of $replace's.
     *
     * @return array<string, mixed> the draft, as view() gives it
     */
    public static function keep(int $userId, string $path, string $name, int $size, string $replace = ''): array
    {
        $rows = self::read($path, $name);
        $draft = [
            'id' => $replace !== '' ? (string) self::load($userId, $replace)['id'] : bin2hex(random_bytes(8)),
            'name' => mb_substr($name, 0, 120),
            'size' => $size,
            'uploadedAt' => date('Y-m-d H:i:s'),
            'rows' => $rows,
        ];
        self::store($userId, $draft);
        return self::view($draft);
    }

    /**
     * Keeps the sheet's rows as they now stand.
     *
     * @param list<mixed> $rows
     * @return array<string, mixed> the draft, as view() gives it
     */
    public static function change(int $userId, string $id, array $rows): array
    {
        if (count($rows) > self::MAX_ROWS) {
            throw new RuntimeException('The most at once is ' . self::MAX_ROWS . ' users.');
        }
        $draft = self::load($userId, $id);
        $text = static fn ($v): string => is_scalar($v) ? mb_substr(trim((string) $v), 0, 255) : '';
        $draft['rows'] = array_map(static fn ($r): array => [
            'fullname' => $text($r['fullname'] ?? ''),
            'username' => $text($r['username'] ?? ''),
            'role' => $text($r['role'] ?? ''),
        ], array_values(array_filter($rows, 'is_array')));
        self::store($userId, $draft);
        return self::view($draft);
    }

    /**
     * A draft with its rows checked.
     *
     * @param array<string, mixed> $draft
     * @return array<string, mixed>
     */
    public static function view(array $draft): array
    {
        return [
            'id' => $draft['id'],
            'name' => $draft['name'],
            'size' => $draft['size'],
            'uploadedAt' => $draft['uploadedAt'],
            'rows' => self::check($draft['rows']),
        ];
    }
}
