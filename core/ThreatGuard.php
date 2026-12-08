<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Env.php';
require_once __DIR__ . '/SecuritySettings.php';
require_once __DIR__ . '/SecurityEvent.php';
require_once __DIR__ . '/SecurityHeaders.php';

/**
 * Automated browsers, scanners and bots (2026-12-07). index.php calls
 * inspect() before routing; the sign-in pages add formFields() and check
 * them with checkForm().
 *
 * Every request gets a risk score from what the server sees - the
 * User-Agent, whether its headers fit a real browser, the trap URLs, the
 * rate it arrives at - and a sign-in form adds a hidden trap field, the time
 * it took to fill in, a signed token and the browser's own signals
 * (js/env-check.js). Score -> action: below 25 allow; 25 log; 50 challenge
 * (a proof-of-work the sign-in page solves before posting); 80 block (403,
 * and a ban for repeat offenders).
 *
 * The browser's signals can be faked by anyone who knows they are read, so
 * they only ever add to a score (at most 45) and never block on their own.
 * The defence that holds is on the server: passwords, 2FA, the login
 * throttle, rate limits and bans.
 *
 * Mode `threat_guard` (Security page): off / monitor (log only - the
 * default) / enforce. Trusted addresses (office IPs) are never scored,
 * limited or banned.
 */
final class ThreatGuard
{
    public const BANS = '5_priv_ip_bans';
    public const TRUSTED = '5_priv_ip_trusted';
    public const HITS = '5_priv_rate_hits';

    public const LOG_AT = 25;
    public const CHALLENGE_AT = 50;
    public const BLOCK_AT = 80;
    /** The most the browser's own signals may add. */
    public const CLIENT_CAP = 45;
    /** Leading zero bits the proof-of-work needs when a sign-in is challenged (~65,000 hashes, under a second). */
    public const POW_BITS = 16;

    /**
     * Paths no real user of this app asks for. Matched on the route (the path
     * under the app). Any hit: a high event, and a ban when enforcing.
     */
    private const HONEYPOTS = [
        '#^/\.env#i', '#^/\.git(/|$)#i', '#^/\.svn#i', '#^/\.hg#i', '#^/\.ds_store$#i', '#^/\.aws#i', '#^/\.ssh#i', '#^/\.htpasswd#i',
        '#^/wp-(admin|login|content|includes|config)#i', '#^/xmlrpc\.php#i', '#^/wordpress#i',
        '#^/phpmyadmin#i', '#^/pma(/|$)#i', '#^/myadmin#i', '#^/adminer#i', '#^/mysql(admin)?(/|$)#i',
        '#^/vendor/phpunit#i', '#^/phpunit#i', '#eval-stdin\.php#i',
        '#^/server-status#i', '#^/server-info#i', '#^/cgi-bin#i', '#^/actuator#i', '#^/solr#i', '#^/jenkins#i',
        '#^/(config|configuration|settings|wp-config|database|db|backup|dump|site)\.(php|inc)?\.?(bak|old|orig|save|swp|txt|zip|tar|gz|sql)$#i',
        '#^/(backup|dump|db|database|data|site|www|htdocs|public_html)\.(sql|zip|tar|tgz|tar\.gz|rar|7z)$#i',
        '#^/(shell|cmd|c99|r57|webshell|wso|alfa|b374k)\.php#i', '#^/phpinfo\.php#i', '#^/info\.php#i', '#^/test\.php#i',
        '#^/\.well-known/security\.txt\.bak#i', '#^/composer\.(json|lock)$#i', '#^/package\.json$#i', '#^/docker-compose#i',
        '#^/owa(/|$)#i', '#^/autodiscover#i', '#^/boaform#i', '#^/hnap1#i', '#^/console(/|$)#i', '#^/manager/html#i',
    ];

    /** Paths that, asked for, mean someone went looking for secrets: critical. */
    private const CRITICAL_HONEYPOTS = ['#^/\.env#i', '#^/\.git(/|$)#i', '#^/\.aws#i', '#^/\.ssh#i', '#^/(backup|dump|db|database)\.(sql|zip)#i'];

    /** Named attack tools: block. */
    private const ATTACK_UA = '/sqlmap|nikto|nuclei|nmap|masscan|zgrab|wpscan|dirbuster|gobuster|ffuf|feroxbuster|acunetix|nessus|openvas|qualys|netsparker|burp ?collaborator|w3af|arachni|skipfish|wfuzz|hydra|medusa|commix|xsstrike|jaeles|httpx|katana|phantomjs|slimerjs|zap\//i';

    /** Generic scripts and headless browsers: challenge. */
    private const SCRIPT_UA = '/python-requests|python-urllib|aiohttp|httpie|curl\/|wget\/|go-http-client|libwww-perl|lwp::|java\/|okhttp|apache-httpclient|node-fetch|axios\/|headlesschrome|puppeteer|playwright|selenium|webdriver|scrapy|guzzlehttp|winhttp|powershell/i';

    private static ?array $ipCache = null;
    private static int $requestScore = 0;
    /** @var list<string> */
    private static array $requestReasons = [];

    // ---- the per-request check -------------------------------------------

    public static function inspect(string $route): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        try {
            $mode = SecuritySettings::mode('threat_guard');
            if ($mode === 'off') {
                return;
            }
            $ip = self::ip();
            if ($ip === '' || self::isTrusted($ip)) {
                return;
            }
            $enforce = $mode === 'enforce';

            // 1. Banned.
            $until = self::bannedUntil($ip);
            if ($until !== null) {
                SecurityEvent::record('banned_request', 'low', ['path' => $route, 'until' => date('Y-m-d H:i', $until)], $enforce ? 'blocked' : 'would_block', 100);
                if ($enforce) {
                    self::bumpBanHits($ip);
                    self::refuse(403, 'Access from your network has been blocked for a while. If this is a mistake, contact the administrator.');
                }
            }

            // 2. Trap URLs.
            if (self::isHoneypot($route)) {
                $critical = self::matchesAny($route, self::CRITICAL_HONEYPOTS);
                SecurityEvent::record('honeypot_route', $critical ? 'critical' : 'high', ['path' => mb_substr($route, 0, 200)], $enforce ? 'blocked' : 'would_block', 100);
                if ($enforce) {
                    self::ban($ip, 'Trap URL ' . mb_substr($route, 0, 120), 100);
                    self::refuse(404, 'Not found.', false);
                }
                return; // monitor: the request goes on to the 404 it would have had
            }

            // 3. What the request itself looks like.
            [$score, $reasons] = self::requestScore();
            self::$requestScore = $score;
            self::$requestReasons = $reasons;
            if ($score >= self::LOG_AT) {
                $type = in_array('attack_tool', $reasons, true) || in_array('script_client', $reasons, true) || in_array('empty_ua', $reasons, true) ? 'scanner_ua' : 'header_mismatch';
                $block = $score >= self::BLOCK_AT;
                SecurityEvent::record($type, $block ? 'high' : 'medium', ['path' => $route, 'reasons' => $reasons], $block ? ($enforce ? 'blocked' : 'would_block') : 'logged', $score);
                if ($block && $enforce) {
                    self::refuse(403, 'Request refused.');
                }
            }

            // 4. Rates.
            $perMin = self::hit('all:' . $ip, 60);
            $limit = max(60, SecuritySettings::int('rate_per_minute'));
            if ($perMin > $limit) {
                SecurityEvent::record('rate_limited', 'medium', ['group' => 'all', 'count' => $perMin, 'limit' => $limit], $enforce ? 'blocked' : 'would_block', 60);
                if ($enforce) {
                    if ($perMin > $limit * 3) {
                        self::ban($ip, "More than {$limit} requests a minute, three times over", 80);
                    }
                    self::refuse(429, 'Too many requests. Wait a minute and try again.');
                }
            }
            if (self::isLoginPost($route)) {
                $n = self::hit('login:' . $ip, 60);
                $lim = max(5, SecuritySettings::int('login_per_minute'));
                if ($n > $lim) {
                    SecurityEvent::record('rate_limited', 'high', ['group' => 'login', 'count' => $n, 'limit' => $lim], $enforce ? 'blocked' : 'would_block', 80);
                    if ($enforce) {
                        self::refuse(429, 'Too many sign-in attempts. Wait a minute and try again.');
                    }
                }
            }
        } catch (\Throwable $e) {
            // A guard that fails must not take the site down: let it through.
            error_log('ThreatGuard::inspect - ' . $e->getMessage());
        }
    }

    /** The score inspect() gave this request (sign-in pages add their form checks to it). */
    public static function currentScore(): int
    {
        return self::$requestScore;
    }

    /**
     * @return array{0: int, 1: list<string>}
     */
    public static function requestScore(): array
    {
        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $score = 0;
        $why = [];
        if (trim($ua) === '') {
            $score += 60;
            $why[] = 'empty_ua';
        } elseif (preg_match(self::ATTACK_UA, $ua)) {
            $score += 90;
            $why[] = 'attack_tool';
        } elseif (preg_match(self::SCRIPT_UA, $ua)) {
            $score += 55;
            $why[] = 'script_client';
        }

        // A browser's headers fit its User-Agent. Sec-Fetch-* and Sec-CH-UA are
        // sent only over HTTPS (and to localhost), so they are only asked for there.
        $isChromium = (bool) preg_match('/Chrome\/\d+/', $ua) && !preg_match('/Edge\/1[2-8]\./', $ua);
        $isBrowser = (bool) preg_match('/Mozilla\/5\.0/', $ua);
        if ($isBrowser && $score === 0) {
            $h = 0;
            if (trim((string) ($_SERVER['HTTP_ACCEPT'] ?? '')) === '') {
                $h += 15;
                $why[] = 'no_accept';
            }
            if (trim((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')) === '' && !self::isApiOrStream()) {
                $h += 10;
                $why[] = 'no_accept_language';
            }
            if (self::isHttps() && $isChromium) {
                if (!isset($_SERVER['HTTP_SEC_FETCH_SITE'])) {
                    $h += 15;
                    $why[] = 'chrome_without_sec_fetch';
                }
                if (!isset($_SERVER['HTTP_SEC_CH_UA']) && preg_match('/Chrome\/(\d+)/', $ua, $m) && (int) $m[1] >= 90) {
                    $h += 10;
                    $why[] = 'chrome_without_client_hints';
                }
            }
            $score += min(30, $h);
        }
        return [$score, $why];
    }

    private static function isApiOrStream(): bool
    {
        $p = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        return str_contains($p, '/api/');
    }

    private static function isLoginPost(string $route): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
            && in_array($route, ['/', '/login', '/login/verify', '/access/login', '/access'], true);
    }

    public static function isHoneypot(string $route): bool
    {
        return self::matchesAny($route, self::HONEYPOTS);
    }

    /** @param list<string> $patterns */
    private static function matchesAny(string $s, array $patterns): bool
    {
        foreach ($patterns as $p) {
            if (preg_match($p, $s)) {
                return true;
            }
        }
        return false;
    }

    // ---- the counters fed from elsewhere ---------------------------------

    /** index.php's 404: a burst of them is a scanner walking paths. */
    public static function noteNotFound(string $route): void
    {
        self::burst('nf', 300, 'notfound_per_5min', 'not_found_burst', ['path' => mb_substr($route, 0, 200)], 'Burst of 404s');
    }

    /** InputPolicy refused a request (server side). */
    public static function noteRejected(string $route, string $field, string $reason): void
    {
        SecurityEvent::record('input_rejected', 'low', ['path' => $route, 'field' => mb_substr($field, 0, 64), 'reason' => mb_substr($reason, 0, 120)], 'logged', 20);
        self::burst('rej', 600, 'rejected_per_10min', 'input_rejected', ['path' => $route, 'burst' => true], 'Repeated rejected input');
    }

    /**
     * @param array<string, mixed> $details
     */
    private static function burst(string $bucket, int $window, string $limitKey, string $type, array $details, string $banReason): void
    {
        try {
            $mode = SecuritySettings::mode('threat_guard');
            $ip = self::ip();
            if ($mode === 'off' || $ip === '' || self::isTrusted($ip)) {
                return;
            }
            $n = self::hit($bucket . ':' . $ip, $window);
            $limit = max(3, SecuritySettings::int($limitKey));
            if ($n === $limit + 1 || ($n > $limit && $n % $limit === 0)) {
                $enforce = $mode === 'enforce';
                SecurityEvent::record($type, 'high', $details + ['count' => $n, 'limit' => $limit], $enforce ? 'blocked' : 'would_block', 85);
                if ($enforce) {
                    self::ban($ip, $banReason . " ({$n} in " . intdiv($window, 60) . ' min)', 85);
                }
            }
        } catch (\Throwable $e) {
            error_log('ThreatGuard::burst - ' . $e->getMessage());
        }
    }

    // ---- sign-in forms ---------------------------------------------------

    /**
     * The hidden fields every sign-in form carries: a signed token (when the
     * page was made, and how hard a proof-of-work it needs), the trap field
     * real users never see, and the boxes js/env-check.js fills.
     */
    public static function formFields(string $form): string
    {
        $bits = 0;
        try {
            // Only where the browser can solve it: WebCrypto exists on HTTPS
            // (and localhost) pages only.
            $canSolve = self::isHttps() || SecurityHeaders::isLocal();
            if ($canSolve && SecuritySettings::mode('threat_guard') !== 'off' && !self::isTrusted(self::ip())) {
                $score = self::$requestScore + (int) ($_SESSION['bot_score'] ?? 0);
                if ($score >= self::CHALLENGE_AT || self::recentLoginFailures(self::ip()) >= 5) {
                    $bits = self::POW_BITS;
                }
            }
        } catch (\Throwable $e) {
            $bits = 0;
        }
        $payload = implode('|', [$form, (string) (int) (microtime(true) * 1000), (string) $bits, bin2hex(random_bytes(8))]);
        $token = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=') . '.' . substr(hash_hmac('sha256', $payload, self::secret()), 0, 32);
        $h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        return '<input type="hidden" name="atl_ft" value="' . $h($token) . '" data-pow="' . $bits . '">'
            . '<input type="hidden" name="atl_env" value="">'
            . '<input type="hidden" name="atl_pow" value="">'
            // The trap: off screen, out of the tab order, not announced, not
            // autofilled. A person never fills it; a form-filling bot does.
            . '<div class="atl-hp" aria-hidden="true" style="position:absolute;left:-10000px;top:auto;width:1px;height:1px;overflow:hidden">'
            . '<label>Website<input type="text" name="website" value="" tabindex="-1" autocomplete="off"></label></div>';
    }

    /**
     * Checks a posted sign-in form. block: refuse the sign-in (enforce only).
     *
     * @return array{block: bool, score: int, reasons: list<string>, outcome: string}
     */
    public static function checkForm(string $form): array
    {
        $none = ['block' => false, 'score' => 0, 'reasons' => [], 'outcome' => 'logged'];
        try {
            $mode = SecuritySettings::mode('threat_guard');
            $ip = self::ip();
            if ($mode === 'off' || self::isTrusted($ip)) {
                return $none;
            }
            $server = self::$requestScore;
            $reasons = self::$requestReasons;
            $client = 0;

            if (trim((string) ($_POST['website'] ?? '')) !== '') {
                $server += 100;
                $reasons[] = 'hidden_field_filled';
            }
            $tok = self::readToken((string) ($_POST['atl_ft'] ?? ''), $form);
            if ($tok === null) {
                $server += 30;
                $reasons[] = 'form_token_missing';
            } else {
                $ms = (int) (microtime(true) * 1000) - $tok['ms'];
                if ($ms < 1500) {
                    $server += 40;
                    $reasons[] = 'submitted_in_' . max(0, $ms) . 'ms';
                } elseif ($ms > 6 * 3600 * 1000) {
                    // A page left open overnight, or one token reused by a script.
                    $server += 20;
                    $reasons[] = 'form_token_stale';
                }
                // Asked only after failures or a suspicious request; the
                // sign-in page needs JavaScript anyway, and with it every
                // browser solves it in about a second. Skipping it blocks.
                if ($tok['bits'] > 0 && !self::powValid((string) ($_POST['atl_ft'] ?? ''), (string) ($_POST['atl_pow'] ?? ''), $tok['bits'])) {
                    $server += self::BLOCK_AT;
                    $reasons[] = 'proof_of_work_missing';
                }
            }

            [$c, $cr] = self::clientScore((string) ($_POST['atl_env'] ?? ''));
            $client = min(self::CLIENT_CAP, $c);
            $reasons = array_merge($reasons, $cr);

            $total = $server + $client;
            // Browser signals never block alone: the server's own part has to be real.
            $wouldBlock = $server >= self::BLOCK_AT || ($server >= 35 && $total >= self::BLOCK_AT);
            $enforce = $mode === 'enforce';
            $outcome = $wouldBlock ? ($enforce ? 'blocked' : 'would_block') : 'logged';
            if ($total >= self::LOG_AT) {
                $type = in_array('hidden_field_filled', $reasons, true) ? 'honeypot_field'
                    : (in_array('proof_of_work_missing', $reasons, true) ? 'pow_failed' : 'bot_signals');
                SecurityEvent::record($type, $wouldBlock ? 'high' : 'medium', ['form' => $form, 'reasons' => $reasons, 'server' => $server, 'client' => $client], $outcome, $total, trim((string) ($_POST['username'] ?? '')) ?: null);
            }
            if (in_array('hidden_field_filled', $reasons, true) && $enforce) {
                self::ban($ip, 'Filled the hidden sign-in field (bot)', 100);
            }
            return ['block' => $wouldBlock && $enforce, 'score' => $total, 'reasons' => $reasons, 'outcome' => $outcome];
        } catch (\Throwable $e) {
            error_log('ThreatGuard::checkForm - ' . $e->getMessage());
            return $none;
        }
    }

    /**
     * The compact signal js/env-check.js sends: "wd=1;cdc=0;ph=0;pl=0;ch=1;lg=2;ow=1;ev=7".
     *
     * @return array{0: int, 1: list<string>}
     */
    public static function clientScore(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [15, ['browser_signals_missing']];
        }
        $s = [];
        foreach (explode(';', mb_substr($raw, 0, 200)) as $pair) {
            [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
            if (preg_match('/^[a-z]{1,4}$/', $k) && preg_match('/^\d{1,6}$/', $v)) {
                $s[$k] = (int) $v;
            }
        }
        $score = 0;
        $why = [];
        if (($s['wd'] ?? 0) === 1) { $score += 40; $why[] = 'navigator_webdriver'; }
        if (($s['cdc'] ?? 0) === 1) { $score += 45; $why[] = 'webdriver_artifacts'; }
        if (($s['ph'] ?? 0) === 1) { $score += 45; $why[] = 'phantom_artifacts'; }
        if (($s['hl'] ?? 0) === 1) { $score += 20; $why[] = 'headless_hints'; }
        if (($s['lg'] ?? 1) === 0) { $score += 10; $why[] = 'no_languages'; }
        if (($s['ow'] ?? 1) === 0) { $score += 10; $why[] = 'zero_window'; }
        if (array_key_exists('ev', $s) && $s['ev'] === 0) { $score += 15; $why[] = 'no_mouse_or_keys'; }
        return [$score, $why];
    }

    /**
     * The consoles' periodic beacon (/api/security/beacon): the same signals,
     * kept on the session for the next sign-in form, logged when they add up.
     */
    public static function beacon(string $raw): void
    {
        [$c, $why] = self::clientScore($raw);
        $c = min(self::CLIENT_CAP, $c);
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['bot_score'] = $c;
        }
        if ($c >= self::LOG_AT && SecuritySettings::mode('threat_guard') !== 'off') {
            SecurityEvent::record('bot_signals', 'medium', ['source' => 'beacon', 'reasons' => $why], 'logged', $c);
        }
    }

    /** @return array{ms: int, bits: int}|null */
    private static function readToken(string $token, string $form): ?array
    {
        if (!preg_match('/^([A-Za-z0-9_-]{10,200})\.([a-f0-9]{32})$/', $token, $m)) {
            return null;
        }
        $payload = (string) base64_decode(strtr($m[1], '-_', '+/'), true);
        if ($payload === '' || !hash_equals(substr(hash_hmac('sha256', $payload, self::secret()), 0, 32), $m[2])) {
            return null;
        }
        $p = explode('|', $payload);
        if (count($p) !== 4 || $p[0] !== $form) {
            return null;
        }
        return ['ms' => (int) $p[1], 'bits' => (int) $p[2]];
    }

    /** sha256(token ":" nonce) starts with $bits zero bits. */
    public static function powValid(string $token, string $nonce, int $bits): bool
    {
        if (!preg_match('/^\d{1,12}$/', $nonce)) {
            return false;
        }
        $hash = hash('sha256', $token . ':' . $nonce, true);
        $full = intdiv($bits, 8);
        for ($i = 0; $i < $full; $i++) {
            if ($hash[$i] !== "\0") {
                return false;
            }
        }
        $rest = $bits % 8;
        return $rest === 0 || (ord($hash[$full]) >> (8 - $rest)) === 0;
    }

    private static function secret(): string
    {
        $k = (string) Env::get('APP_ENC_KEY', '');
        if ($k !== '') {
            return hash_hmac('sha256', 'atl-form-token-v1', $k);
        }
        // No APP_ENC_KEY: made from the database password and this folder,
        // which only the server knows - no key file in storage/cache any more
        // (2026-12-07). Set APP_ENC_KEY in core/.env for a key of its own.
        return hash_hmac('sha256', 'atl-form-token-v1|' . __DIR__ . '|' . (string) Env::get('DB_USER', ''),
            'atl|' . (string) Env::get('DB_PASS', '') . '|' . (string) Env::get('DB_NAME', ''));
    }

    private static function recentLoginFailures(string $ip): int
    {
        try {
            $stmt = Database::connection()->pdo->prepare(
                'SELECT COUNT(*) FROM `5_login_attempt` WHERE `ip` = :ip AND `attempted_at` >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)'
            );
            $stmt->execute(['ip' => $ip]);
            return (int) $stmt->fetchColumn();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    // ---- bans and trusted addresses --------------------------------------

    public static function ensureTables(): void
    {
        $pdo = Database::connection()->pdo;
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS `' . self::BANS . '` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `ip` VARCHAR(45) NOT NULL,
                `reason` VARCHAR(255) NOT NULL DEFAULT \'\',
                `score` SMALLINT NOT NULL DEFAULT 0,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `expires_at` DATETIME NULL COMMENT \'NULL = until lifted\',
                `created_by` VARCHAR(100) NOT NULL DEFAULT \'system\',
                `hits` INT UNSIGNED NOT NULL DEFAULT 0,
                `lifted_at` DATETIME NULL,
                `lifted_by` VARCHAR(100) NULL,
                KEY `ip_expires` (`ip`, `expires_at`),
                KEY `created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS `' . self::TRUSTED . '` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                `ip` VARCHAR(64) NOT NULL COMMENT \'an address or a CIDR range\',
                `note` VARCHAR(120) NOT NULL DEFAULT \'\',
                `created_by` VARCHAR(100) NOT NULL DEFAULT \'\',
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `uq_ip` (`ip`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS `' . self::HITS . '` (
                `k` CHAR(40) NOT NULL,
                `bucket` INT UNSIGNED NOT NULL,
                `n` INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (`k`, `bucket`)
            ) ENGINE=InnoDB DEFAULT CHARSET=ascii'
        );
    }

    /**
     * Bans and trusted addresses, read from the database once per request
     * (no cache file since 2026-12-07).
     *
     * @return array{bans: array<string, int>, trusted: list<string>}
     */
    private static function lists(): array
    {
        if (self::$ipCache !== null) {
            return self::$ipCache;
        }
        $out = ['bans' => [], 'trusted' => []];
        try {
            self::ensureTables();
            $pdo = Database::connection()->pdo;
            // Seconds left as the database counts them: MySQL's clock and
            // PHP's time zone need not agree (they don't on this PC).
            foreach ($pdo->query('SELECT `ip`, TIMESTAMPDIFF(SECOND, NOW(), `expires_at`) AS `left` FROM `' . self::BANS . '` WHERE `lifted_at` IS NULL AND (`expires_at` IS NULL OR `expires_at` > NOW())') as $r) {
                $until = $r['left'] === null ? PHP_INT_MAX : time() + (int) $r['left'];
                $out['bans'][(string) $r['ip']] = max($out['bans'][(string) $r['ip']] ?? 0, $until);
            }
            foreach ($pdo->query('SELECT `ip` FROM `' . self::TRUSTED . '`') as $r) {
                $out['trusted'][] = (string) $r['ip'];
            }
        } catch (\Throwable $e) {
            error_log('ThreatGuard::lists - ' . $e->getMessage());
        }
        return self::$ipCache = $out;
    }

    public static function forgetCache(): void
    {
        self::$ipCache = null;
    }

    public static function isTrusted(string $ip): bool
    {
        if ($ip === '') {
            return false;
        }
        $env = array_filter(array_map('trim', explode(',', (string) Env::get('SECURITY_TRUSTED_IPS', ''))));
        foreach (array_merge($env, self::lists()['trusted']) as $entry) {
            if (self::ipMatches($ip, $entry)) {
                return true;
            }
        }
        return false;
    }

    /** Unix time the ban ends, or null when not banned. */
    public static function bannedUntil(string $ip): ?int
    {
        $until = self::lists()['bans'][$ip] ?? null;
        return $until !== null && $until > time() ? $until : null;
    }

    /**
     * Bans $ip. A repeat offender's ban doubles for each ban in the last 30
     * days, up to 30 days. Trusted addresses are never banned.
     */
    public static function ban(string $ip, string $reason, int $score = 100, string $by = 'system', ?int $hours = null): bool
    {
        if ($ip === '' || @inet_pton($ip) === false || self::isTrusted($ip)) {
            return false;
        }
        try {
            self::ensureTables();
            $pdo = Database::connection()->pdo;
            if ($by === 'system' && self::bannedUntil($ip) !== null) {
                return false; // already banned
            }
            if ($hours === null) {
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM `' . self::BANS . '` WHERE `ip` = :ip AND `created_at` >= DATE_SUB(NOW(), INTERVAL 30 DAY)');
                $stmt->execute(['ip' => $ip]);
                $prior = (int) $stmt->fetchColumn();
                $hours = (int) min(720, max(1, SecuritySettings::int('ban_hours')) * (2 ** min(6, $prior)));
            }
            $stmt = $pdo->prepare(
                'INSERT INTO `' . self::BANS . '` (`ip`, `reason`, `score`, `expires_at`, `created_by`)
                 VALUES (:ip, :reason, :score, ' . ($hours > 0 ? 'DATE_ADD(NOW(), INTERVAL ' . (int) $hours . ' HOUR)' : 'NULL') . ', :by)'
            );
            $stmt->execute(['ip' => $ip, 'reason' => mb_substr($reason, 0, 255), 'score' => $score, 'by' => mb_substr($by, 0, 100)]);
            self::forgetCache();
            SecurityEvent::record('ip_banned', $by === 'system' ? 'high' : 'medium', ['banned_ip' => $ip, 'reason' => $reason, 'hours' => $hours, 'by' => $by], 'blocked', $score, null, $ip);
            return true;
        } catch (\Throwable $e) {
            error_log('ThreatGuard::ban - ' . $e->getMessage());
            return false;
        }
    }

    public static function unban(string $ip, string $by): int
    {
        self::ensureTables();
        $stmt = Database::connection()->pdo->prepare(
            'UPDATE `' . self::BANS . '` SET `lifted_at` = NOW(), `lifted_by` = :by
              WHERE `ip` = :ip AND `lifted_at` IS NULL AND (`expires_at` IS NULL OR `expires_at` > NOW())'
        );
        $stmt->execute(['ip' => $ip, 'by' => mb_substr($by, 0, 100)]);
        self::forgetCache();
        $n = $stmt->rowCount();
        if ($n > 0) {
            SecurityEvent::record('ip_unbanned', 'low', ['unbanned_ip' => $ip, 'by' => $by], 'logged', 0, null, $ip);
        }
        return $n;
    }

    public static function trust(string $entry, string $note, string $by): void
    {
        if (!self::validEntry($entry)) {
            throw new InvalidArgumentException('Not an IP address or CIDR range.');
        }
        self::ensureTables();
        $stmt = Database::connection()->pdo->prepare(
            'INSERT INTO `' . self::TRUSTED . '` (`ip`, `note`, `created_by`) VALUES (:ip, :note, :by)
             ON DUPLICATE KEY UPDATE `note` = VALUES(`note`)'
        );
        $stmt->execute(['ip' => $entry, 'note' => mb_substr($note, 0, 120), 'by' => mb_substr($by, 0, 100)]);
        self::forgetCache();
    }

    public static function untrust(string $entry): int
    {
        self::ensureTables();
        $stmt = Database::connection()->pdo->prepare('DELETE FROM `' . self::TRUSTED . '` WHERE `ip` = :ip');
        $stmt->execute(['ip' => $entry]);
        self::forgetCache();
        return $stmt->rowCount();
    }

    public static function validEntry(string $entry): bool
    {
        $ip = $entry;
        $bits = null;
        if (str_contains($entry, '/')) {
            [$ip, $bits] = explode('/', $entry, 2);
            if (!ctype_digit($bits)) {
                return false;
            }
        }
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        return $bits === null || ((int) $bits >= 8 && (int) $bits <= strlen($bin) * 8);
    }

    public static function ipMatches(string $ip, string $entry): bool
    {
        $bits = null;
        if (str_contains($entry, '/')) {
            [$entry, $mask] = explode('/', $entry, 2);
            if (!ctype_digit($mask)) {
                return false;
            }
            $bits = (int) $mask;
        }
        $a = @inet_pton($ip);
        $b = @inet_pton($entry);
        if ($a === false || $b === false || strlen($a) !== strlen($b)) {
            return false;
        }
        $bits = $bits ?? strlen($a) * 8;
        $full = intdiv($bits, 8);
        if (substr($a, 0, $full) !== substr($b, 0, $full)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($a[$full]) & $mask) === (ord($b[$full]) & $mask);
    }

    private static function bumpBanHits(string $ip): void
    {
        if (random_int(1, 10) !== 1) {
            return; // counted one request in ten: a flood must not become a write per request
        }
        try {
            Database::connection()->pdo->prepare(
                'UPDATE `' . self::BANS . '` SET `hits` = `hits` + 10 WHERE `ip` = :ip AND `lifted_at` IS NULL AND (`expires_at` IS NULL OR `expires_at` > NOW())'
            )->execute(['ip' => $ip]);
        } catch (\Throwable $e) {
        }
    }

    // ---- counting --------------------------------------------------------

    /**
     * Counts one hit on $key and returns the hits within the last $window
     * seconds (one-minute buckets), in the database. (The server's APCu
     * memory cache is no longer used, 2026-12-07.)
     */
    public static function hit(string $key, int $window): int
    {
        $bucket = intdiv(time(), 60);
        $buckets = max(1, intdiv($window, 60));
        $k = sha1($key);
        self::ensureTablesOnce();
        $pdo = Database::connection()->pdo;
        $pdo->prepare('INSERT INTO `' . self::HITS . '` (`k`, `bucket`, `n`) VALUES (:k, :b, 1) ON DUPLICATE KEY UPDATE `n` = `n` + 1')
            ->execute(['k' => $k, 'b' => $bucket]);
        $stmt = $pdo->prepare('SELECT COALESCE(SUM(`n`), 0) FROM `' . self::HITS . '` WHERE `k` = :k AND `bucket` > :from');
        $stmt->execute(['k' => $k, 'from' => $bucket - $buckets]);
        if (random_int(1, 500) === 1) {
            $pdo->exec('DELETE FROM `' . self::HITS . '` WHERE `bucket` < ' . ($bucket - 60));
        }
        return (int) $stmt->fetchColumn();
    }

    private static bool $tablesEnsured = false;

    private static function ensureTablesOnce(): void
    {
        // Once per request (no marker file since 2026-12-07).
        if (!self::$tablesEnsured) {
            self::ensureTables();
            self::$tablesEnsured = true;
        }
    }

    // ---- helpers ---------------------------------------------------------

    /** The visitor's address - see clientIp(). */
    public static function ip(): string
    {
        return self::clientIp();
    }

    /**
     * The visitor's real address (2026-12-07). REMOTE_ADDR, the address the
     * connection came from - the only one a client cannot fake. Behind
     * Cloudflare that is a Cloudflare server, and the visitor's address is in
     * CF-Connecting-IP; that header is believed only when BEHIND_CLOUDFLARE=1
     * in .env (default off) AND the connection really comes from one of
     * Cloudflare's published ranges. Anyone can send the header to a site
     * not behind Cloudflare, so it is never read otherwise.
     */
    public static function clientIp(): string
    {
        if (self::$clientIp !== null) {
            return self::$clientIp;
        }
        $remote = (string) ($_SERVER['ATL_PROXY_ADDR'] ?? $_SERVER['REMOTE_ADDR'] ?? '');
        $ip = $remote;
        if (self::behindCloudflare() && self::isCloudflare($remote)) {
            $cf = trim((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
            if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP) !== false) {
                $ip = $cf;
            }
        }
        return self::$clientIp = $ip;
    }
    private static ?string $clientIp = null;

    /**
     * index.php, first thing: behind Cloudflare (as clientIp() decides),
     * REMOTE_ADDR is set to the visitor's address - so the session records,
     * activity log, alerts and every other reader see the visitor, not
     * Cloudflare - and HTTPS to what the visitor used (Cloudflare may reach
     * the server over plain HTTP), so the session cookie stays Secure. The
     * Cloudflare address is kept in ATL_PROXY_ADDR. Does nothing otherwise.
     */
    public static function applyClientIp(): void
    {
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if (isset($_SERVER['ATL_PROXY_ADDR']) || !self::behindCloudflare() || !self::isCloudflare($remote)) {
            return;
        }
        $ip = self::clientIp();
        $_SERVER['ATL_PROXY_ADDR'] = $remote;
        $_SERVER['REMOTE_ADDR'] = $ip;
        $visitor = strtolower((string) ($_SERVER['HTTP_CF_VISITOR'] ?? ''));
        $proto = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
        if (str_contains($visitor, '"https"') || $proto === 'https') {
            $_SERVER['HTTPS'] = 'on';
        }
    }

    /** BEHIND_CLOUDFLARE=1 in .env. */
    public static function behindCloudflare(): bool
    {
        return in_array(strtolower(trim((string) Env::get('BEHIND_CLOUDFLARE', '0'))), ['1', 'true', 'on', 'yes'], true);
    }

    /**
     * Cloudflare's published ranges (https://www.cloudflare.com/ips/). They
     * change rarely; CLOUDFLARE_IPS in .env (comma-separated) replaces them.
     */
    private const CLOUDFLARE_RANGES = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    public static function isCloudflare(string $ip): bool
    {
        if ($ip === '') {
            return false;
        }
        $own = array_filter(array_map('trim', explode(',', (string) Env::get('CLOUDFLARE_IPS', ''))));
        foreach ($own ?: self::CLOUDFLARE_RANGES as $range) {
            if (self::ipMatches($ip, $range)) {
                return true;
            }
        }
        return false;
    }

    public static function isHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    }

    private static function refuse(int $status, string $message, bool $json = true): never
    {
        http_response_code($status);
        header('Cache-Control: no-store');
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if ($json && str_contains($path, '/api/')) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => $message]);
        } else {
            header('Content-Type: text/html; charset=utf-8');
            echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . $status . '</title></head>'
                . '<body style="font-family:sans-serif;padding:40px;text-align:center;"><h2>' . $status . '</h2><p>'
                . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p></body></html>';
        }
        exit;
    }
}
