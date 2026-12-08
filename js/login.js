/* Workflow console sign-in page (views/login.php). */

/* Signing in when the server cannot be reached.
 *
 * Signing in is a round trip to the server. Left alone, pressing the button
 * with the server out of reach navigates the browser to its own error page
 * and the user loses whatever they had typed, though the credentials were fine.
 *
 * "Offline" is not the test: on a local XAMPP machine the server is this
 * computer and signing in works with no internet at all, so the button is
 * never held just because the browser reports no connection (the banner from
 * network-status.js says that). Instead every press asks the server first,
 * during the spinner, and only an unanswered question keeps the form as it is
 * with a note above it.
 */
(function () {
  var form    = document.getElementById('login-form');
  var btn     = document.getElementById('signin-btn');
  var label   = document.getElementById('signin-label');
  var spinner = document.getElementById('signin-spinner');
  var banner  = document.getElementById('net-banner');
  var text    = document.getElementById('net-banner-text');
  if (!form || !btn || !banner) return;

  var IDLE_LABEL = 'Sign in';
  var SPIN_MS = 3000;
  var CHECK_TIMEOUT_MS = 8000;
  // A static file of this app (css/login.css, beside this script's js/): the
  // check never touches the session.
  var me = document.currentScript && document.currentScript.src;
  var CHECK_URL = me ? new URL('../css/login.css', me).pathname : 'css/login.css';

  function serverAnswers() {
    if (typeof fetch !== 'function') return Promise.resolve(true);
    var ctrl = typeof AbortController === 'function' ? new AbortController() : null;
    var timer = setTimeout(function () { if (ctrl) ctrl.abort(); }, CHECK_TIMEOUT_MS);
    return fetch(CHECK_URL + '?net=' + Date.now(), { method: 'HEAD', cache: 'no-store', signal: ctrl ? ctrl.signal : undefined })
      .then(function () { return true; }, function () { return false; })
      .then(function (ok) { clearTimeout(timer); return ok; });
  }

  function unreachable() {
    btn.disabled = false;
    if (spinner) spinner.hidden = true;
    label.textContent = IDLE_LABEL;
    text.innerHTML = '<strong>The server cannot be reached.</strong> Signing in needs it. '
      + 'What you have typed is kept — press Sign in again once you are back online.';
    banner.hidden = false;
  }

  window.addEventListener('online', function () { banner.hidden = true; });

  // The POST is held behind a short spin, so signing in reads as something
  // happening; the server check runs inside it. form.submit() bypasses the
  // 'submit' event entirely, so this handler only ever runs once per click.
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    if (btn.disabled) return;
    btn.disabled = true;
    banner.hidden = true;
    if (spinner) spinner.hidden = false;
    label.textContent = 'Signing in…';
    var spun = new Promise(function (resolve) { setTimeout(resolve, SPIN_MS); });
    // The bot check's boxes (and its proof-of-work when asked), js/env-check.js.
    var checked = window.AtlEnv ? window.AtlEnv.prepare(form) : null;
    Promise.all([serverAnswers(), spun, checked]).then(function (r) {
      if (r[0]) form.submit();
      else unreachable();
    });
  });
})();

// Show/hide the typed password — toggles the field between password/text
// and swaps the icon so it's obvious which state it's in.
(function () {
  var input = document.getElementById('password');
  var btn = document.getElementById('password-eye-btn');
  if (!input || !btn) return;
  var EYE = btn.innerHTML;
  var EYE_OFF = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.94 10.94 0 0 1 12 20c-7 0-11-8-11-8a20.3 20.3 0 0 1 4.22-5.94M9.9 4.24A10.4 10.4 0 0 1 12 4c7 0 11 8 11 8a20.3 20.3 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><path d="M1 1l22 22"/></svg>';
  btn.addEventListener('click', function () {
    var showing = input.type === 'text';
    input.type = showing ? 'password' : 'text';
    btn.innerHTML = showing ? EYE : EYE_OFF;
    btn.title = showing ? 'Show password' : 'Hide password';
    btn.setAttribute('aria-label', btn.title);
  });
})();
