<?php
/**
 * /access/config.js: the admin console's settings for this session, loaded by
 * access/views/console.php with <script src> before its scripts
 * (AccessController::consoleConfigScript(), core/PageScript.php).
 *
 * @var array $user
 * @var string $base
 * @var string $csrfToken
 */
$v = [PageScript::class, 'value'];
?>
// The admin console's settings for this session (/access/config.js). Never
// kept by the browser: it is read again on every load of the console.
window.APP_BASE_PATH = <?php echo $v($base); ?>;
window.ACCESS_CSRF_TOKEN = <?php echo $v($csrfToken); ?>;
window.ACCESS_USER = <?php echo $v($user); ?>;
// The server's own rule (access/models/PasswordPolicy.php), shown under Add User's password field.
window.ACCESS_PASSWORD_HINT = <?php echo $v(PasswordPolicy::hint()); ?>;
// The input rules every request is checked against on the server
// (core/InputPolicy.php); js/input-policy.js applies them before sending.
window.INPUT_POLICY = <?php require_once __DIR__ . '/../../core/InputPolicy.php'; echo $v(InputPolicy::clientRules()); ?>;
