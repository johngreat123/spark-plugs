/* Online / offline banner, on every page.
 *
 * Losing the connection shows a red banner that stays until it comes back:
 * "You are currently offline. Some online features may be unavailable."
 * Getting it back swaps it for a green "You are back online." that hides
 * itself after a few seconds. Nothing shows while the connection is fine.
 *
 * How the connection is told:
 *
 *   - navigator.onLine and the browser's own `online` / `offline` events,
 *     which fire the moment Wi-Fi drops or a cable is pulled — no refresh,
 *     no polling;
 *   - on a live server only, a small request back to the server now and
 *     then (every 30 s, every 5 s while offline, and whenever the tab comes
 *     back into view). That catches what the events cannot: Wi-Fi still
 *     connected but the internet behind it gone, where navigator.onLine
 *     stays true. Any answer at all, even an error page, counts as online.
 *
 * On a local machine (XAMPP: localhost, 127.0.0.1, a LAN address) the server
 * is on this computer or this network, so reaching it says nothing about the
 * internet and is not tried; the browser's events alone decide. The app
 * itself keeps working there offline — everything it loads is served from
 * this folder (fonts included, see fonts/fonts.css) and the data is in the
 * local MySQL.
 */
(function () {
  'use strict';

  var ONLINE_HIDE_MS = 4000;
  var CHECK_ONLINE_MS = 30000;
  var CHECK_OFFLINE_MS = 5000;
  var CHECK_TIMEOUT_MS = 8000;

  // This file's own address doubles as the server check: a static file, so
  // the check never starts a PHP session or touches the database.
  var script = document.currentScript;
  var checkUrl = script && script.src ? script.src.split('?')[0] : '';

  var online = navigator.onLine !== false;
  var banner = null;
  var hideTimer = null;
  var checkTimer = null;
  var checking = false;

  function isLocalHost(host) {
    host = String(host || '').replace(/^\[|\]$/g, '').toLowerCase();
    return host === '' || host === 'localhost' || host === '::1'
      || /\.(localhost|local|test)$/.test(host)
      || /^127\./.test(host) || /^10\./.test(host) || /^192\.168\./.test(host)
      || /^172\.(1[6-9]|2\d|3[01])\./.test(host);
  }
  var checksServer = !!checkUrl && typeof fetch === 'function' && !isLocalHost(location.hostname);

  var ICON_OFFLINE = '<svg class="net-status__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
    + '<path d="M2 2l20 20"/><path d="M8.5 16.5a5 5 0 0 1 7 0"/><path d="M2 8.82a15 15 0 0 1 4.17-2.65"/>'
    + '<path d="M10.66 5c4.01-.36 8.14.9 11.34 3.76"/><path d="M16.85 11.25a10 10 0 0 1 2.22 1.68"/>'
    + '<path d="M5 13a10 10 0 0 1 5.24-2.76"/><path d="M12 20h.01"/></svg>';
  var ICON_ONLINE = '<svg class="net-status__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
    + '<path d="M5 12.55a11 11 0 0 1 14.08 0"/><path d="M1.42 9a16 16 0 0 1 21.16 0"/>'
    + '<path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><path d="M12 20h.01"/></svg>';

  function ensureBanner() {
    if (banner) return banner;
    banner = document.createElement('div');
    banner.className = 'net-status';
    banner.setAttribute('role', 'status');
    banner.setAttribute('aria-live', 'polite');
    document.body.appendChild(banner);
    banner.addEventListener('click', function (e) {
      if (e.target.closest && e.target.closest('.net-status__close')) hide();
    });
    return banner;
  }

  function show(isOnline) {
    var el = ensureBanner();
    clearTimeout(hideTimer);
    el.className = 'net-status is-shown ' + (isOnline ? 'net-status--online' : 'net-status--offline');
    el.innerHTML = (isOnline ? ICON_ONLINE : ICON_OFFLINE)
      + '<span class="net-status__text">'
      + (isOnline
        ? '<span class="net-status__title">You are back online.</span>'
        : '<span class="net-status__title">You are currently offline.</span>'
          + '<span class="net-status__detail">Some online features may be unavailable.</span>')
      + '</span>'
      + '<button type="button" class="net-status__close" aria-label="Dismiss">&times;</button>';
    if (isOnline) hideTimer = setTimeout(hide, ONLINE_HIDE_MS);
  }

  function hide() {
    clearTimeout(hideTimer);
    if (banner) banner.classList.remove('is-shown');
  }

  // Only a change shows anything: offline -> online is "back online", never
  // a page that simply loaded with the connection fine.
  function setOnline(next) {
    if (next === online) return;
    online = next;
    show(online);
    scheduleCheck();
  }

  function check() {
    if (!checksServer || checking || document.hidden) return;
    if (!navigator.onLine) { setOnline(false); return; }
    checking = true;
    var ctrl = typeof AbortController === 'function' ? new AbortController() : null;
    var timeout = setTimeout(function () { if (ctrl) ctrl.abort(); }, CHECK_TIMEOUT_MS);
    fetch(checkUrl + '?net=' + Date.now(), {
      method: 'HEAD', cache: 'no-store', credentials: 'omit', signal: ctrl ? ctrl.signal : undefined
    }).then(function () { setOnline(true); }, function () { setOnline(false); })
      .then(function () {
        clearTimeout(timeout);
        checking = false;
        scheduleCheck();
      });
  }

  function scheduleCheck() {
    if (!checksServer) return;
    clearTimeout(checkTimer);
    checkTimer = setTimeout(check, online ? CHECK_ONLINE_MS : CHECK_OFFLINE_MS);
  }

  window.addEventListener('offline', function () { setOnline(false); });
  window.addEventListener('online', function () {
    setOnline(true);
    check();
  });
  document.addEventListener('visibilitychange', function () {
    if (!document.hidden) check();
  });

  function start() {
    if (!online) show(false);
    if (checksServer) check();
  }
  if (document.body) start();
  else document.addEventListener('DOMContentLoaded', start);
})();
