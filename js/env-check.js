/* Browser signals for the bot check (2026-12-07, core/ThreatGuard.php).
 *
 * Loaded on both sign-in pages and in both consoles. It reads a few things an
 * automated browser tends to give away - navigator.webdriver, ChromeDriver's
 * and PhantomJS's leftovers, headless hints, whether a mouse, touch or key was
 * ever used - and sends them as one short line of numbers:
 *
 *   wd=0;cdc=0;ph=0;hl=0;lg=2;ow=1;ev=7
 *
 * with a sign-in (the hidden atl_env box) and, in the consoles, every five
 * minutes (/api/security/beacon). The server only adds them to a risk score;
 * they never block on their own, because anyone who knows they are read can
 * fake them. No fingerprint is made and nothing leaves this site.
 *
 * When the server asks for it (data-pow on the form's token), the sign-in
 * also solves a small proof-of-work before posting: well under a second for
 * one person, slow for a script posting thousands.
 */
(function () {
  'use strict';

  var events = 0;
  function seen() { events++; }
  ['mousemove', 'mousedown', 'keydown', 'touchstart', 'pointerdown', 'wheel'].forEach(function (t) {
    window.addEventListener(t, seen, { passive: true, capture: true });
  });

  function has(obj, re) {
    try {
      for (var k in obj) { if (re.test(k)) return true; }
      return Object.getOwnPropertyNames(obj).some(function (k) { return re.test(k); });
    } catch (e) { return false; }
  }

  function signals() {
    var n = window.navigator || {};
    var ua = String(n.userAgent || '');
    var chromeUa = /Chrome\/\d+/.test(ua) && !/Edg\//.test(ua) || /Edg\//.test(ua);
    var desktop = !/Mobi|Android|iPhone|iPad/i.test(ua);
    var wd = n.webdriver === true ? 1 : 0;
    var cdc = (has(document, /^\$?cdc_|^\$wdc_|^__(selenium|webdriver|driver|fxdriver)/)
      || has(window, /^__(selenium|webdriver|nightmare)|^domAutomation|^_Selenium_IDE_Recorder|^callSelenium/)) ? 1 : 0;
    var ph = (window.callPhantom || window._phantom || window.__phantomas || window.Buffer && window.emit) ? 1 : 0;
    var hl = 0;
    if (/HeadlessChrome/.test(ua)) hl = 1;
    if (chromeUa && desktop && n.plugins && n.plugins.length === 0) hl = 1;
    if (chromeUa && !window.chrome) hl = 1;
    var lg = n.languages && n.languages.length ? n.languages.length : 0;
    var ow = (window.outerWidth === 0 && window.outerHeight === 0) ? 0 : 1;
    return 'wd=' + wd + ';cdc=' + cdc + ';ph=' + ph + ';hl=' + hl + ';lg=' + Math.min(lg, 99) + ';ow=' + ow + ';ev=' + Math.min(events, 99999);
  }

  function hex(buf) {
    var b = new Uint8Array(buf), s = '';
    for (var i = 0; i < b.length; i++) s += (b[i] < 16 ? '0' : '') + b[i].toString(16);
    return s;
  }
  function zeroBits(buf, bits) {
    var b = new Uint8Array(buf), full = Math.floor(bits / 8), rest = bits % 8;
    for (var i = 0; i < full; i++) if (b[i] !== 0) return false;
    return rest === 0 || (b[full] >> (8 - rest)) === 0;
  }

  // sha256(token + ":" + nonce) with `bits` leading zero bits.
  function solve(token, bits) {
    if (!bits || !window.crypto || !crypto.subtle || !window.TextEncoder) return Promise.resolve('');
    var enc = new TextEncoder(), nonce = 0;
    function batch() {
      var tries = [];
      for (var i = 0; i < 256; i++, nonce++) {
        (function (n) {
          tries.push(crypto.subtle.digest('SHA-256', enc.encode(token + ':' + n)).then(function (h) { return zeroBits(h, bits) ? n : -1; }));
        })(nonce);
      }
      return Promise.all(tries).then(function (r) {
        for (var j = 0; j < r.length; j++) if (r[j] >= 0) return String(r[j]);
        return nonce > 5000000 ? '' : batch();
      });
    }
    return batch();
  }

  /* Fills the form's hidden boxes; resolves when it may be posted. */
  function prepare(form) {
    if (!form) return Promise.resolve();
    var env = form.querySelector('input[name="atl_env"]');
    if (env) env.value = signals();
    var tok = form.querySelector('input[name="atl_ft"]');
    var pow = form.querySelector('input[name="atl_pow"]');
    var bits = tok ? parseInt(tok.getAttribute('data-pow') || '0', 10) : 0;
    if (!tok || !pow || !bits) return Promise.resolve();
    return solve(tok.value, bits).then(function (n) { pow.value = n; }, function () {});
  }

  window.AtlEnv = { signals: signals, prepare: prepare };

  // The consoles: the same signals every five minutes (first after a minute).
  function beacon() {
    var token = window.CSRF_TOKEN || window.ACCESS_CSRF_TOKEN;
    if (!token || typeof fetch !== 'function') return;
    var base = typeof window.APP_BASE_PATH === 'string' ? window.APP_BASE_PATH : '';
    fetch(base + '/api/security/beacon', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': token },
      // Numbers only, so the request passes the input rules untouched.
      body: JSON.stringify(signals().split(';').reduce(function (o, p) { var kv = p.split('='); o[kv[0]] = parseInt(kv[1], 10) || 0; return o; }, {}))
    }).catch(function () {});
  }
  if (!document.querySelector('input[name="atl_ft"]')) {
    setTimeout(function () { beacon(); setInterval(beacon, 5 * 60 * 1000); }, 60 * 1000);
  }
})();
