<?php
/**
 * /app-config.js: the workflow console's settings for this session, loaded by
 * views/dashboard.php with <script src> before workflow-console.js
 * (AuthController::consoleConfigScript(), core/PageScript.php).
 *
 * @var array $user
 * @var string $base
 * @var bool $freshLogin
 * @var array $permittedAppTabs
 * @var string $csrfToken
 * @var bool $mustChangePassword
 * @var bool $mustEnrollTotp
 * @var string $passwordHint
 * @var int $passwordMinLength
 * @var string $appBuild
 * @var array $accountFeatures
 */
$v = [PageScript::class, 'value'];
?>
// The workflow console's settings for this session (/app-config.js). Never
// kept by the browser: it is read again on every load of the console.
window.CURRENT_USERNAME = <?php echo $v((string) ($user['username'] ?? '')); ?>;
// True only on the first console load after signing in: workflow-console.js
// opens on the home screen instead of restoring whatever screen this
// username's sessionStorage has saved from before.
window.FRESH_LOGIN = <?php echo $freshLogin ? 'true' : 'false'; ?>;
// Server-computed base path (index.php derives this from SCRIPT_NAME, so
// it is correct whatever folder/URL the app is actually served from) -
// workflow-console.js reads it instead of guessing from the URL.
window.APP_BASE_PATH = <?php echo $v($base); ?>;
// Which modules (app_section:* - Supplementary, Plug Master, Prefixes,
// Trim) and which of each module's own tabs (app_tab:<module>:<tab>) this
// session's role may see - computed server-side (Permission::permittedTabs(),
// same model the admin console uses for its own tabs) so a restricted tab is
// simply absent from this list rather than hidden after the fact.
window.PERMITTED_APP_TABS = <?php echo $v($permittedAppTabs); ?>;
// Same session CSRF token every state-changing call uses (AccessCsrf
// reads/writes the one $_SESSION['csrf_token'] both login doors share).
window.CSRF_TOKEN = <?php echo $v($csrfToken); ?>;
// True while this account holds a password an admin chose (a reset or a
// brand new account). workflow-console.js opens nothing but the "set a new
// password" dialog until it is replaced; the server refuses every other
// API call in the meantime regardless (AppGuard).
window.MUST_CHANGE_PASSWORD = <?php echo $mustChangePassword ? 'true' : 'false'; ?>;
// True while the role requires two-factor authentication (admin,
// developer) and none is set up. Settled after the password, before
// anything else - same lock, same server-side refusal (AppGuard).
window.MUST_ENROLL_TOTP = <?php echo $mustEnrollTotp ? 'true' : 'false'; ?>;
// The server's own password rule (access/models/PasswordPolicy.php), so the
// form states the rule it will be checked against rather than a copy of it.
window.PASSWORD_POLICY = <?php echo $v(['hint' => $passwordHint, 'minLength' => $passwordMinLength]); ?>;
// The account tools this user has (AccountSecurity::features()): the Account
// Security icon, Reset Password (kept, due, or seconds left of a window an
// admin opened), and sending notifications. The server refuses the same.
window.ACCOUNT_FEATURES = <?php echo $v($accountFeatures); ?>;
// The input rules every request is checked against on the server
// (core/InputPolicy.php) — js/input-policy.js applies the same ones before a
// request is sent.
window.INPUT_POLICY = <?php require_once __DIR__ . '/../core/InputPolicy.php'; echo $v(InputPolicy::clientRules()); ?>;
// The console files this page was loaded from (core/AppBuild.php). The
// event stream sends the server's current one, and a difference means new
// files were uploaded since - workflow-console.js offers to update.
window.APP_BUILD = <?php echo $v($appBuild); ?>;
