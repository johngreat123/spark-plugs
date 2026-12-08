<?php
/**
 * Shown once a sign-in has gone through — straight after the password, or
 * after the 2FA code — for a moment before the browser moves on to the
 * console (AuthController::showSignedIn()). The session is already signed in
 * by the time this renders; the page only says so.
 *
 * @var string $next  where the sign-in lands (SignIn::complete())
 * @var string $name  who signed in
 */
$base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
$cssVer = @filemtime(__DIR__ . '/../css/login.css') ?: time();
$nextUrl = $base . $next;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>ATL Console — Signed In</title>
<link rel="icon" type="image/webp" sizes="256x256" href="<?php echo htmlspecialchars($base . '/images/fav.webp', ENT_QUOTES, 'UTF-8'); ?>">
<link rel="stylesheet" href="<?php echo htmlspecialchars($base . '/css/login.css?v=' . $cssVer, ENT_QUOTES, 'UTF-8'); ?>">
<?php $scaleVer = @filemtime(__DIR__ . '/../js/ui-scale.js') ?: time(); ?>
<script src="<?php echo htmlspecialchars($base . '/js/ui-scale.js?v=' . $scaleVer, ENT_QUOTES, 'UTF-8'); ?>"></script>
<noscript><meta http-equiv="refresh" content="2;url=<?php echo htmlspecialchars($nextUrl, ENT_QUOTES, 'UTF-8'); ?>"></noscript>
</head>
<body>

  <div class="login-shell">
    <div class="glass-card signed-in-card" role="status" aria-live="polite">

      <div class="signed-in-check" aria-hidden="true">
        <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>
      </div>

      <h1 class="login-title">Signed in successfully</h1>
      <p class="login-sub">Welcome, <?php echo htmlspecialchars($name, ENT_QUOTES, 'UTF-8'); ?>.</p>

      <div class="signed-in-next">
        <span class="btn-spinner" aria-hidden="true"></span>
        <span>Opening your console&hellip;</span>
      </div>

      <p class="login-foot">
        Not moving? <a href="<?php echo htmlspecialchars($nextUrl, ENT_QUOTES, 'UTF-8'); ?>">Continue</a>
      </p>
    </div>
  </div>

<?php $signedJsVer = @filemtime(__DIR__ . '/../js/signed-in.js') ?: time(); ?>
<script src="<?php echo htmlspecialchars($base . '/js/signed-in.js?v=' . $signedJsVer, ENT_QUOTES, 'UTF-8'); ?>" data-next="<?php echo htmlspecialchars($nextUrl, ENT_QUOTES, 'UTF-8'); ?>"></script>

</body>
</html>
