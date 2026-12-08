/* Input validation in the browser (2026-12-03) — the same rules the server
 * applies (core/InputPolicy.php), sent with the page as window.INPUT_POLICY,
 * so a value the server would refuse is refused here first, before the
 * request leaves the page. The server still checks everything: this is the
 * early answer, not the guard.
 *
 *   InputPolicy.checkRequest(url, body) -> null | { field, reason }
 *   InputPolicy.checkField(name, value, route) -> null | reason
 *   InputPolicy.report(problem, url)   — tells the server (it is logged)
 *
 * Used by the workflow console's fetch wrapper and the admin console's
 * AccessAPI, and by the live check on every box (watchFields()).
 */
(function () {
  'use strict';
  const P = window.INPUT_POLICY;
  if (!P || !P.kinds) return;

  const cache = {};
  function re(src, flags) {
    const k = flags + '\u0000' + src;
    if (!cache[k]) {
      try { cache[k] = new RegExp(src, 'u' + (flags || '')); } catch (e) { cache[k] = null; }
    }
    return cache[k];
  }
  function test(src, flags, value) {
    const r = re(src, flags);
    return r ? r.test(value) : false;
  }

  function startsWith(s, p) { return String(s).indexOf(p) === 0; }

  function kindOf(route, key) {
    const rk = P.routeKinds || {};
    for (const prefix in rk) {
      if (startsWith(route, prefix) && Object.prototype.hasOwnProperty.call(rk[prefix], key)) return rk[prefix][key];
    }
    return (P.fields || {})[key] || 'text';
  }

  // Why value is not allowed in field name (on route), or null.
  function checkField(name, value, route) {
    const key = String(name || '').toLowerCase();
    route = route || '';
    if ((P.secret || []).indexOf(key) !== -1) return null;
    const ff = P.fileFields || {};
    if (ff[route] && ff[route].indexOf(key) !== -1) return null;
    value = String(value);
    if (value === '') return null;
    for (let i = 0; i < P.threats.length; i++) {
      const t = P.threats[i];
      if (test(t.src, t.flags, value)) return t.reason;
    }
    const lists = P.lists || {};
    for (const prefix in lists) {
      if (startsWith(route, prefix) && Object.prototype.hasOwnProperty.call(lists[prefix], key)) {
        return lists[prefix][key].indexOf(value) !== -1 ? null : 'Not one of the listed values';
      }
    }
    const kind = P.kinds[kindOf(route, key)] || P.kinds.text;
    if (Array.from(value).length > kind.max) return 'Too long (at most ' + kind.max + ' characters)';
    if (!test(kind.src, kind.flags, value)) return 'Characters not allowed for this field (' + kind.what + ')';
    if (kindOf(route, key) === 'date') {
      const p = value.split('-').map(Number);
      const d = new Date(p[0], p[1] - 1, p[2]);
      if (d.getFullYear() !== p[0] || d.getMonth() !== p[1] - 1 || d.getDate() !== p[2]) return 'Not a valid date';
    }
    return null;
  }

  // Walks objects and lists as the server does: a list's items take its name.
  function checkData(route, data, parent) {
    if (data === null || typeof data !== 'object') return null;
    const keys = Object.keys(data);
    for (let i = 0; i < keys.length; i++) {
      const k = keys[i];
      const isIndex = Array.isArray(data);
      const name = isIndex ? parent : k;
      if (!isIndex && !test(P.key, '', k)) return { field: '(field name)', reason: 'Invalid field name' };
      const v = data[k];
      if (v !== null && typeof v === 'object') {
        if (typeof File !== 'undefined' && v instanceof File) continue;
        const bad = checkData(route, v, name);
        if (bad) return bad;
        continue;
      }
      if (typeof v !== 'string') continue;
      const reason = checkField(name, v, route);
      if (reason) return { field: name, reason: reason };
    }
    return null;
  }

  function routeOf(url) {
    let u;
    try { u = new URL(url, window.location.href); } catch (e) { return null; }
    if (u.origin !== window.location.origin) return null;
    const base = window.APP_BASE_PATH || '';
    let path = u.pathname;
    if (base && startsWith(path, base)) path = path.slice(base.length);
    if (startsWith(path, '/index.php')) path = path.slice('/index.php'.length);
    path = '/' + path.replace(/^\/+|\/+$/g, '');
    return { route: path, query: u.searchParams };
  }

  // The request a fetch is about to send: its query string and its body
  // (JSON text, FormData or URLSearchParams).
  function checkRequest(url, body) {
    const r = routeOf(url);
    if (!r || !startsWith(r.route, '/api/') || (P.skip || []).indexOf(r.route) !== -1) return null;
    const q = {};
    r.query.forEach(function (v, k) { q[k] = v; });
    let bad = checkData(r.route, q, '');
    if (bad) return Object.assign({ route: r.route }, bad);
    if (body == null) return null;
    let data = null;
    if (typeof body === 'string') {
      try { data = JSON.parse(body); } catch (e) { data = null; }
    } else if ((typeof FormData !== 'undefined' && body instanceof FormData) || (typeof URLSearchParams !== 'undefined' && body instanceof URLSearchParams)) {
      data = {};
      body.forEach(function (v, k) { if (typeof v === 'string') data[k] = v; });
    }
    if (data && typeof data === 'object') {
      bad = checkData(r.route, data, '');
      if (bad) return Object.assign({ route: r.route }, bad);
    }
    return null;
  }

  // Logged on the server (user, time, field, reason — never the value).
  let reported = 0;
  function report(problem) {
    if (!problem || reported >= 20) return;
    reported++;
    const nativeFetch = window.__atlNativeFetch || window.fetch;
    try {
      nativeFetch.call(window, (window.APP_BASE_PATH || '') + '/api/account/input-rejected', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.CSRF_TOKEN || window.ACCESS_CSRF_TOKEN || '' },
        body: JSON.stringify({
          field: String(problem.field || '').slice(0, 64).replace(/[^A-Za-z0-9_ :.\-()]/g, ''),
          reason: String(problem.reason || '').slice(0, 120),
          where: String(problem.route || '').slice(0, 120),
          csrf_token: window.CSRF_TOKEN || window.ACCESS_CSRF_TOKEN || ''
        })
      }).catch(function () {});
    } catch (e) { /* the server-side check still stands */ }
  }

  // A readable name for a field: its label, else the name itself.
  function labelOf(field) {
    const el = findField(field);
    if (el) {
      const lab = (el.id && document.querySelector('label[for="' + cssEscape(el.id) + '"]')) || el.closest('label');
      const t = lab ? lab.textContent.trim().replace(/\s*\*$/, '') : (el.getAttribute('aria-label') || el.placeholder || '');
      if (t) return t;
    }
    return String(field || '');
  }
  function cssEscape(s) {
    return window.CSS && CSS.escape ? CSS.escape(s) : String(s).replace(/["\\\]\[]/g, '\\$&');
  }
  function findField(field) {
    if (!field || field.charAt(0) === '(') return null;
    const f = cssEscape(field);
    return document.querySelector('[name="' + f + '"], [data-field="' + f + '"], [data-key="' + f + '"], #' + f);
  }
  function mark(el, reason) {
    if (!el) return;
    el.classList.add('ip-invalid');
    el.setAttribute('aria-invalid', 'true');
    el.title = P.message + (reason ? ' (' + reason + ')' : '');
  }
  function unmark(el) {
    if (!el || !el.classList.contains('ip-invalid')) return;
    el.classList.remove('ip-invalid');
    el.removeAttribute('aria-invalid');
    el.removeAttribute('title');
  }

  // Every box, checked as soon as it is left (change), marked until fixed.
  // The request is what is blocked; this says which box early.
  function watchFields(notify) {
    document.addEventListener('change', function (e) {
      const el = e.target;
      if (!el || !(el.tagName === 'INPUT' || el.tagName === 'TEXTAREA')) return;
      const type = (el.type || '').toLowerCase();
      if (type === 'password' || type === 'file' || type === 'hidden' || type === 'checkbox' || type === 'radio') return;
      const name = el.getAttribute('name') || el.getAttribute('data-field') || el.getAttribute('data-key') || el.id || '';
      // Only a box named exactly as a field gets that field's format here;
      // any other is held to the plain-text rules (its request is checked
      // field by field when sent).
      const key = Object.prototype.hasOwnProperty.call(P.fields || {}, name.toLowerCase()) ? name : (el.tagName === 'TEXTAREA' ? 'note' : 'text');
      const reason = checkField(key, el.value, '');
      if (reason) {
        mark(el, reason);
        if (notify) notify(labelOf(name) || 'This box', reason);
      } else {
        unmark(el);
      }
    }, true);
  }

  window.InputPolicy = {
    message: P.message,
    checkField: checkField,
    checkRequest: checkRequest,
    report: report,
    labelOf: labelOf,
    mark: function (field, reason) { mark(findField(field), reason); },
    watchFields: watchFields
  };
})();
