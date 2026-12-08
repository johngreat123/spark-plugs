<?php
/**
 * The second sign-in step for an account with two-factor authentication on
 * (AuthController::verifySecondFactor()), for both doors.
 *
 * @var string|null $error
 * @var string $csrfToken
 * @var string $cancelPath
 */
$base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
$cssVer = @filemtime(__DIR__ . '/../css/login.css') ?: time();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>ATL Console — Verify Sign-In</title>
<link rel="icon" type="image/webp" sizes="256x256" href="<?php echo htmlspecialchars($base . '/images/fav.webp', ENT_QUOTES, 'UTF-8'); ?>">
<link rel="stylesheet" href="<?php echo htmlspecialchars($base . '/css/login.css?v=' . $cssVer, ENT_QUOTES, 'UTF-8'); ?>">
<?php $scaleVer = @filemtime(__DIR__ . '/../js/ui-scale.js') ?: time(); ?>
<script src="<?php echo htmlspecialchars($base . '/js/ui-scale.js?v=' . $scaleVer, ENT_QUOTES, 'UTF-8'); ?>"></script>
<?php require __DIR__ . '/partials/network-status.php'; ?>
</head>
<body>

  <div class="login-shell">
    <div class="glass-card">

      <div class="brand-mark"><span>ATL</span></div>

      <h1 class="login-title">Two-step verification</h1>
      <p class="login-sub">Enter the 6-digit code from your authenticator app.</p>

      <?php if ($error !== null): ?>
        <div class="login-alert" role="alert">
          <?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?>
        </div>
      <?php endif; ?>

      <form id="verify-form" action="<?php echo htmlspecialchars($base . '/login/verify', ENT_QUOTES, 'UTF-8'); ?>" method="post" autocomplete="off" class="login-form">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">

        <div>
          <label for="code" class="field-label">Authentication code</label>
          <?php /* one-time-code lets phones offer the code from an SMS/app
                   autofill; the pattern is loose on purpose — a recovery code
                   (XXXXX-XXXXX) goes in the same box. */ ?>
          <input type="text" id="code" name="code" required autofocus
                 inputmode="text" autocomplete="one-time-code" maxlength="16"
                 class="field-input" placeholder="123456">
        </div>

        <button type="submit" class="btn-signin">
          <span>Verify</span>
        </button>
      </form>

      <p class="login-foot">
        Lost your phone? Enter one of your recovery codes instead.<br>
        <a href="<?php echo htmlspecialchars($base . $cancelPath, ENT_QUOTES, 'UTF-8'); ?>">Start over</a>
      </p>
    </div>
  </div>

</body>
</html>
