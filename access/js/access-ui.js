/* Shared pieces of the redesigned admin console, used by every screen:
 *
 *   AccessKit.pageHead({icon, title, raw, desc, actions})   page header HTML
 *   AccessKit.stat({icon, label, value, sub, tone, tip})     glass stat card HTML
 *   AccessKit.countUp(root)                                  animate [data-count] numbers once
 *   AccessKit.empty(tip)                                     muted "—" with a tooltip
 *   AccessKit.fmtDate(v) / relTime(v) / fmtNum(v) / fmtBytes(n)
 *   AccessKit.menu(anchor, items)                            glass popover menu (keyboard friendly)
 *   AccessKit.seg(el)                                        wire a segmented control's sliding thumb
 *   AccessKit.switchHtml(attrs, checked, label)              accessible toggle switch
 *   AccessKit.skeleton(rows, cols)                           skeleton rows
 *   AccessKit.searchBox(id, placeholder) / wireSearch(root)  search input with icon + clear
 *
 * Tooltips: any element with data-tip (and icon buttons with a title, which
 * are converted on hover) gets a glass tooltip; data-tip-raw adds a second,
 * monospace line (the raw table / column name).
 *
 * The end of the file keeps AccessUI's loader / setBtnLoading / esc for the
 * modules that call those (they are defined here only if access-modal.js has
 * not already defined them).
 */
(function () {
  'use strict';

  var I = function (n, s, l) { return window.AccessIcons ? window.AccessIcons.svg(n, s, l) : ''; };
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
  }
  function reduced() {
    return document.documentElement.classList.contains('fx-reduced') ||
      (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  }

  // ---- formatting -----------------------------------------------------
  var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  function parseDate(v) {
    var s = String(v == null ? '' : v).trim();
    var m = s.match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?$/);
    if (!m) return null;
    var d = new Date(+m[1], +m[2] - 1, +m[3], +(m[4] || 0), +(m[5] || 0), +(m[6] || 0));
    return isNaN(d.getTime()) || +m[1] < 1900 ? null : { d: d, time: !!m[4] };
  }
  function two(n) { return (n < 10 ? '0' : '') + n; }
  function fmtDate(v) {
    var p = parseDate(v);
    if (!p) return null;
    var d = p.d;
    return d.getDate() + ' ' + MONTHS[d.getMonth()] + ' ' + d.getFullYear() + (p.time ? ', ' + two(d.getHours()) + ':' + two(d.getMinutes()) : '');
  }
  function relTime(v) {
    var p = parseDate(v);
    if (!p) return '';
    var s = Math.round((Date.now() - p.d.getTime()) / 1000);
    var fut = s < 0; s = Math.abs(s);
    var t = s < 60 ? 'just now'
      : s < 3600 ? Math.round(s / 60) + ' min'
      : s < 86400 ? Math.round(s / 3600) + ' h'
      : s < 86400 * 45 ? Math.round(s / 86400) + ' days'
      : s < 86400 * 400 ? Math.round(s / (86400 * 30)) + ' months'
      : Math.round(s / (86400 * 365)) + ' years';
    return t === 'just now' ? t : (fut ? 'in ' + t : t + ' ago');
  }
  function fmtNum(v) { var n = Number(v); return isFinite(n) ? n.toLocaleString() : String(v); }
  function fmtBytes(n) {
    n = Number(n) || 0;
    if (n < 1024) return n + ' B';
    if (n < 1048576) return (n / 1024).toFixed(1) + ' KB';
    if (n < 1073741824) return (n / 1048576).toFixed(1) + ' MB';
    return (n / 1073741824).toFixed(2) + ' GB';
  }
  function empty(tip) { return '<span class="acc-empty" data-tip="' + esc(tip || 'Not recorded') + '">—</span>'; }

  // ---- building blocks ------------------------------------------------
  function pageHead(o) {
    return '<div class="acc-page-head">' +
      '<div class="acc-page-title">' +
        '<div class="acc-page-icon">' + I(o.icon || 'table', 22) + '</div>' +
        '<div><h1>' + esc(o.title) + (o.raw ? '<span class="acc-raw">' + esc(o.raw) + '</span>' : '') + '</h1>' +
        (o.desc ? '<p>' + esc(o.desc) + '</p>' : '') + '</div>' +
      '</div>' +
      (o.actions ? '<div class="acc-page-actions">' + o.actions + '</div>' : '') +
    '</div>';
  }
  function stat(o) {
    var val = o.value == null || o.value === '' ? empty(o.emptyTip || 'Not recorded')
      : (typeof o.value === 'number' ? '<span data-count="' + o.value + '">' + fmtNum(o.value) + '</span>' : esc(o.value));
    return '<div class="acc-stat' + (o.tone ? ' tone-' + o.tone : '') + '"' + (o.tip ? ' data-tip="' + esc(o.tip) + '"' : '') + '>' +
      '<div class="acc-stat-icon">' + I(o.icon || 'info', 20) + '</div>' +
      '<div style="min-width:0"><div class="acc-stat-label">' + esc(o.label) + '</div>' +
      '<div class="acc-stat-value">' + val + '</div>' +
      (o.sub ? '<div class="acc-stat-sub">' + o.sub + '</div>' : '') + '</div></div>';
  }
  function countUp(root) {
    if (reduced()) return;
    Array.prototype.forEach.call((root || document).querySelectorAll('[data-count]'), function (el) {
      if (el.dataset.counted) return;
      el.dataset.counted = '1';
      var to = Number(el.dataset.count);
      if (!isFinite(to) || to <= 0) return;
      var t0 = performance.now();
      (function frame(now) {
        var k = Math.min(1, (now - t0) / 600);
        var e = 1 - Math.pow(1 - k, 3);
        el.textContent = fmtNum(Math.round(to * e));
        if (k < 1) requestAnimationFrame(frame);
      })(t0);
    });
  }
  function switchHtml(attrs, checked, label) {
    return '<label class="acc-switch"><input type="checkbox" role="switch" ' + (attrs || '') + (checked ? ' checked' : '') +
      (label ? ' aria-label="' + esc(label) + '"' : '') + '><span class="track"></span><span class="thumb"></span></label>';
  }
  function skeleton(rows, cols) {
    var r = '', c = '';
    for (var j = 0; j < (cols || 5); j++) c += '<span></span>';
    for (var i = 0; i < (rows || 8); i++) r += '<div class="acc-skel-row">' + c + '</div>';
    return '<div class="acc-skel" aria-busy="true" aria-label="Loading">' + r + '</div>';
  }
  function searchBox(id, placeholder, value) {
    return '<div class="acc-searchbox">' + I('search', 18) +
      '<input type="search" class="acc-input" id="' + esc(id) + '" placeholder="' + esc(placeholder || 'Search…') + '" value="' + esc(value || '') + '" autocomplete="off">' +
      '<button type="button" class="acc-clear" data-clear="' + esc(id) + '" aria-label="Clear search" data-tip="Clear"' + (value ? '' : ' hidden') + '>' + I('x', 16) + '</button></div>';
  }
  // Wires the clear buttons of searchBox()es under root; onChange runs after a clear.
  function wireSearch(root, onChange) {
    Array.prototype.forEach.call(root.querySelectorAll('.acc-searchbox'), function (box) {
      var input = box.querySelector('input'), clear = box.querySelector('.acc-clear');
      if (!input || !clear) return;
      input.addEventListener('input', function () { clear.hidden = !input.value; });
      clear.addEventListener('click', function () { input.value = ''; clear.hidden = true; input.focus(); if (onChange) onChange(input); });
    });
  }

  // ---- segmented control ------------------------------------------------
  function seg(el) {
    if (!el) return;
    var thumb = el.querySelector('.acc-seg-thumb');
    if (!thumb) { thumb = document.createElement('span'); thumb.className = 'acc-seg-thumb'; el.insertBefore(thumb, el.firstChild); }
    function place() {
      var on = el.querySelector('button[aria-pressed="true"]');
      if (!on) { thumb.style.opacity = '0'; return; }
      thumb.style.opacity = '1';
      thumb.style.width = on.offsetWidth + 'px';
      thumb.style.transform = 'translateX(' + (on.offsetLeft) + 'px)';
    }
    place();
    requestAnimationFrame(place);
    el._place = place;
  }

  // ---- popover menu ------------------------------------------------------
  // items: [{label, icon, onSelect, danger, disabled, checked, sep, header:{title,sub}, group, tip}]
  var openMenu = null;
  function closeMenu() {
    if (!openMenu) return;
    var m = openMenu; openMenu = null;
    m.anchor.setAttribute('aria-expanded', 'false');
    m.el.classList.remove('in');
    document.removeEventListener('mousedown', m.outside, true);
    document.removeEventListener('keydown', m.key, true);
    setTimeout(function () { if (m.el.parentNode) m.el.parentNode.removeChild(m.el); }, 160);
    if (m.restore) m.anchor.focus();
  }
  function menu(anchor, items, opts) {
    opts = opts || {};
    if (openMenu && openMenu.anchor === anchor) { closeMenu(); return; }
    closeMenu();
    var el = document.createElement('div');
    el.className = 'acc-menu';
    el.setAttribute('role', 'menu');
    el.innerHTML = items.map(function (it, i) {
      if (it.sep) return '<div class="acc-menu-sep" role="separator"></div>';
      if (it.header) return '<div class="acc-menu-head"><b>' + esc(it.header.title) + '</b><span>' + esc(it.header.sub || '') + '</span></div>';
      if (it.label && it.group) return '<div class="acc-menu-label">' + esc(it.label) + '</div>';
      return '<button type="button" class="acc-menu-item' + (it.danger ? ' is-danger' : '') + '" role="' + (it.checked != null ? 'menuitemradio' : 'menuitem') + '"' +
        (it.checked != null ? ' aria-checked="' + (it.checked ? 'true' : 'false') + '"' : '') +
        (it.disabled ? ' disabled' : '') + (it.tip ? ' data-tip="' + esc(it.tip) + '"' : '') + ' data-i="' + i + '">' +
        (it.icon ? I(it.icon, 18) : '') + '<span>' + esc(it.label) + '</span></button>';
    }).join('');
    document.body.appendChild(el);
    var r = anchor.getBoundingClientRect();
    var w = el.offsetWidth, h = el.offsetHeight;
    var left = opts.align === 'left' ? r.left : r.right - w;
    left = Math.max(8, Math.min(left, window.innerWidth - w - 8));
    var top = r.bottom + 6;
    if (top + h > window.innerHeight - 8) top = Math.max(8, r.top - h - 6);
    el.style.left = left + 'px'; el.style.top = top + 'px';
    anchor.setAttribute('aria-haspopup', 'menu');
    anchor.setAttribute('aria-expanded', 'true');
    requestAnimationFrame(function () { el.classList.add('in'); });

    var buttons = Array.prototype.slice.call(el.querySelectorAll('.acc-menu-item:not([disabled])'));
    el.addEventListener('click', function (e) {
      var b = e.target.closest('.acc-menu-item');
      if (!b || b.disabled) return;
      var it = items[Number(b.dataset.i)];
      if (openMenu) openMenu.restore = false;
      closeMenu();
      if (it && it.onSelect) it.onSelect();
    });
    var m = {
      el: el, anchor: anchor, restore: true,
      outside: function (e) { if (!el.contains(e.target) && !anchor.contains(e.target)) { m.restore = false; closeMenu(); } },
      key: function (e) {
        var i = buttons.indexOf(document.activeElement);
        if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); closeMenu(); }
        else if (e.key === 'ArrowDown') { e.preventDefault(); (buttons[i + 1] || buttons[0]).focus(); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); (buttons[i - 1] || buttons[buttons.length - 1]).focus(); }
        else if (e.key === 'Tab') { m.restore = false; closeMenu(); }
      }
    };
    openMenu = m;
    document.addEventListener('mousedown', m.outside, true);
    document.addEventListener('keydown', m.key, true);
    if (buttons[0]) buttons[0].focus({ preventScroll: true });
  }

  // ---- tooltips ----------------------------------------------------------
  var tip = null, tipFor = null, tipTimer = null;
  function showTip(el) {
    var text = el.getAttribute('data-tip');
    if (!text) return;
    if (!tip) { tip = document.createElement('div'); tip.className = 'acc-tip'; tip.setAttribute('role', 'tooltip'); document.body.appendChild(tip); }
    var raw = el.getAttribute('data-tip-raw');
    tip.innerHTML = esc(text) + (raw ? '<span class="mono">' + esc(raw) + '</span>' : '');
    tip.classList.remove('in');
    tip.style.left = '0px'; tip.style.top = '0px';
    var r = el.getBoundingClientRect(), w = tip.offsetWidth, h = tip.offsetHeight;
    var side = el.getAttribute('data-tip-side');
    var left, top;
    if (side === 'right') { left = r.right + 10; top = r.top + r.height / 2 - h / 2; }
    else { left = r.left + r.width / 2 - w / 2; top = r.bottom + 8; if (top + h > window.innerHeight - 6) top = r.top - h - 8; }
    tip.style.left = Math.max(6, Math.min(left, window.innerWidth - w - 6)) + 'px';
    tip.style.top = Math.max(6, top) + 'px';
    tipFor = el;
    requestAnimationFrame(function () { if (tip) tip.classList.add('in'); });
  }
  function hideTip() { clearTimeout(tipTimer); tipFor = null; if (tip) tip.classList.remove('in'); }
  function tipTarget(e) {
    var el = e.target.closest ? e.target.closest('[data-tip], .access-icon-btn[title], .acc-icon-btn[title], .acc-iconbtn[title]') : null;
    if (el && el.hasAttribute('title') && !el.hasAttribute('data-tip')) {
      // A plain title becomes the glass tooltip, and the button's name.
      el.setAttribute('data-tip', el.getAttribute('title'));
      if (!el.getAttribute('aria-label')) el.setAttribute('aria-label', el.getAttribute('title'));
      el.removeAttribute('title');
    }
    return el;
  }
  document.addEventListener('mouseover', function (e) {
    var el = tipTarget(e);
    if (el === tipFor) return;
    hideTip();
    if (el) tipTimer = setTimeout(function () { showTip(el); }, 350);
  });
  document.addEventListener('focusin', function (e) {
    var el = tipTarget(e);
    if (el && e.target.matches && e.target.matches(':focus-visible')) { hideTip(); showTip(el); }
  });
  document.addEventListener('focusout', hideTip);
  document.addEventListener('mousedown', hideTip, true);
  window.addEventListener('scroll', hideTip, true);

  // A password box with an eye that shows or hides what is typed (2026-12-09).
  function pwInput(id, autocomplete) {
    return '<span class="pw-wrap"><input type="password" class="access-input" id="' + esc(id) + '" autocomplete="' + esc(autocomplete || 'off') + '">' +
      '<button type="button" class="pw-eye" data-pw-eye="' + esc(id) + '" aria-label="Show password" title="Show password">' + I('eye', 16) + '</button></span>';
  }
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('.pw-eye[data-pw-eye]');
    if (!b) return;
    e.preventDefault();
    var box = document.getElementById(b.getAttribute('data-pw-eye'));
    if (!box) return;
    var show = box.type === 'password';
    box.type = show ? 'text' : 'password';
    b.innerHTML = I(show ? 'eye-off' : 'eye', 16);
    b.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    b.title = show ? 'Hide password' : 'Show password';
    b.classList.toggle('is-on', show);
    box.focus();
  });

  window.AccessKit = {
    esc: esc, I: I, reduced: reduced, pageHead: pageHead, stat: stat, countUp: countUp, empty: empty,
    fmtDate: fmtDate, relTime: relTime, parseDate: parseDate, fmtNum: fmtNum, fmtBytes: fmtBytes,
    menu: menu, closeMenu: closeMenu, seg: seg, switchHtml: switchHtml, skeleton: skeleton,
    searchBox: searchBox, wireSearch: wireSearch, pwInput: pwInput
  };

  // ---- AccessUI fallbacks (access-modal.js defines the real ones) ------------
  window.AccessUI = window.AccessUI || {};
  if (!window.AccessUI.loader) {
    window.AccessUI.loader = function (label) {
      return '<div class="access-loader" aria-busy="true">' + I('refresh', 22) + '<div>' + esc(label || 'Loading…') + '</div></div>';
    };
  }
  if (!window.AccessUI.setBtnLoading) {
    window.AccessUI.setBtnLoading = function (btn, loading) {
      if (!btn) return;
      btn.disabled = !!loading;
      btn.classList.toggle('is-loading', !!loading);
    };
  }
  if (!window.AccessUI.esc) window.AccessUI.esc = esc;
})();
