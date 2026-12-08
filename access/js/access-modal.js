/* Shared modal + loader components for the admin console — one place so
 * Add User, Edit Row, Delete Row and the password-reset result all read and
 * behave the same way instead of each tab inventing its own dialog.
 */
(function () {
  'use strict';

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function open(opts) {
    opts = opts || {};

    // opts.drawer: the same window, as a panel sliding in from the right
    // (long editors: a row's fields, one user's permissions).
    const opener = document.activeElement;
    const backdrop = document.createElement('div');
    backdrop.className = 'access-modal-backdrop' + (opts.drawer ? ' is-drawer' : '');
    const titleId = 'acc-dlg-' + Math.random().toString(36).slice(2, 9);
    backdrop.innerHTML =
      '<div class="access-modal' + (opts.drawer ? ' acc-drawer' : '') + (opts.wide ? ' wide' : '') + (opts.cls ? ' ' + opts.cls : '') + '" role="dialog" aria-modal="true" aria-labelledby="' + titleId + '">' +
        '<div class="access-modal-head">' +
          '<div>' +
            '<div class="access-modal-title" id="' + titleId + '">' + (opts.title || '') + '</div>' +
            (opts.sub ? '<div class="access-modal-sub">' + opts.sub + '</div>' : '') +
          '</div>' +
          '<button type="button" class="access-modal-close" aria-label="Close" data-tip="Close (Esc)">' + (window.AccessIcons ? window.AccessIcons.svg('x', 18) : '&#10005;') + '</button>' +
        '</div>' +
        '<div class="access-modal-body' + (opts.bodyClass ? ' ' + opts.bodyClass : '') + '">' + (opts.bodyHtml || '') + '</div>' +
        (opts.actionsHtml ? '<div class="access-modal-actions">' + opts.actionsHtml + '</div>' : '') +
      '</div>';

    document.body.appendChild(backdrop);
    requestAnimationFrame(function () { backdrop.classList.add('in'); });

    let closed = false;
    function close() {
      if (closed) return;
      closed = true;
      backdrop.classList.remove('in');
      document.removeEventListener('keydown', onKey);
      setTimeout(function () {
        if (backdrop.parentNode) backdrop.parentNode.removeChild(backdrop);
      }, 200);
      if (typeof opts.onClose === 'function') opts.onClose();
      // Back to whatever opened it.
      if (opener && opener.focus && document.contains(opener)) { try { opener.focus({ preventScroll: true }); } catch (e) { /* gone */ } }
    }

    // opts.sticky: only its own buttons close it. A click outside or Escape
    // shakes it instead, so it is plain that it stayed on purpose.
    // opts.locked: while it answers true, only the window's own code closes it.
    function dismiss() { if (!(opts.locked && opts.locked())) close(); }
    function nudge() {
      const card = backdrop.querySelector('.access-modal');
      card.classList.remove('is-nudged');
      void card.offsetWidth;      // so a second press shakes it again
      card.classList.add('is-nudged');
    }
    function outside() { if (opts.sticky) nudge(); else dismiss(); }

    function onKey(e) {
      // Only the window on top answers.
      const open = document.querySelectorAll('.access-modal-backdrop');
      if (open[open.length - 1] !== backdrop) return;
      if (e.key === 'Escape') { if (document.querySelector('.acc-menu')) return; outside(); return; }
      // Tab stays inside the window.
      if (e.key === 'Tab') {
        const f = Array.prototype.filter.call(backdrop.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'),
          function (x) { return x.offsetParent !== null; });
        if (!f.length) return;
        const first = f[0], last = f[f.length - 1];
        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
        else if (!backdrop.contains(document.activeElement)) { e.preventDefault(); first.focus(); }
      }
    }
    document.addEventListener('keydown', onKey);

    backdrop.addEventListener('click', function (e) { if (e.target === backdrop) outside(); });
    const closeBtn = backdrop.querySelector('.access-modal-close');
    if (closeBtn) closeBtn.addEventListener('click', dismiss);

    const modalEl = backdrop.querySelector('.access-modal');
    if (typeof opts.onMount === 'function') opts.onMount(modalEl, close);
    // First field, else the first button, takes focus (not the close ✕).
    requestAnimationFrame(function () {
      if (backdrop.contains(document.activeElement)) return;
      const first = modalEl.querySelector('.access-modal-body input:not([type=hidden]):not([disabled]), .access-modal-body select, .access-modal-body textarea, .access-modal-actions button:not([disabled])');
      if (first) { try { first.focus({ preventScroll: true }); } catch (e) { /* ignore */ } }
    });

    return { el: modalEl, backdrop: backdrop, close: close };
  }

  function confirm(opts) {
    opts = opts || {};
    return new Promise(function (resolve) {
      let settled = false;
      function settle(v) { if (!settled) { settled = true; resolve(v); } }

      open({
        title: opts.title || 'Are you sure?',
        sub: opts.sub || '',
        sticky: !!opts.sticky,
        cls: opts.cls || '',
        bodyHtml: '<div class="access-modal-danger-text">' + (opts.message || '') + '</div>',
        actionsHtml:
          '<button type="button" class="access-btn" data-act="cancel">' + esc(opts.cancelLabel || 'Cancel') + '</button>' +
          '<button type="button" class="access-btn ' + (opts.danger ? 'danger' : 'primary') + '" data-act="confirm">' +
            esc(opts.confirmLabel || 'Confirm') +
          '</button>',
        onClose: function () { settle(false); },
        onMount: function (el, close) {
          el.querySelector('[data-act="cancel"]').addEventListener('click', function () { settle(false); close(); });
          el.querySelector('[data-act="confirm"]').addEventListener('click', function () { settle(true); close(); });
        }
      });
    });
  }

  window.AccessModal = { open: open, confirm: confirm, esc: esc };

  window.AccessUI = {
    loader: function (label) {
      return '<div class="access-loader"><div class="access-loader-spinner"></div><div>' + esc(label || 'Loading…') + '</div></div>';
    },
    skeletonRows: function (n) {
      n = n || 5;
      const widths = [92, 78, 85, 65, 90, 72, 80];
      let rows = '';
      for (let i = 0; i < n; i++) {
        rows += '<div class="access-skel-row" style="width:' + widths[i % widths.length] + '%"></div>';
      }
      return '<div class="access-skel-wrap">' + rows + '</div>';
    },
    setBtnLoading: function (btn, loading) {
      if (!btn) return;
      btn.disabled = loading;
      btn.classList.toggle('is-loading', loading);
    }
  };
})();
