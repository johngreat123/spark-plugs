/* Admin console toast system — a deliberate copy of window.Toast from
 * workflow-console.js (same markup/classes, same CSS), not a shared include:
 * that file is huge and wired to specific dashboard DOM ids. New here on top
 * of the original: dedup/stacking — a repeat of the same type+title+message
 * within the dismiss window bumps a x N badge and resets the timer instead
 * of stacking a duplicate card.
 */
(function () {
  'use strict';

  // Toast text is always text. Realtime toasts carry usernames, table names
  // and VINs other people typed, straight off the SSE stream.
  function esc(v) {
    return (v === null || v === undefined) ? '' : String(v)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }

  var AccessToast = {
    container: null,
    active: new Map(), // key -> { el, count, dismissTimer, badgeEl }

    init: function () {
      if (!this.container) {
        this.container = document.getElementById('access-toast-container');
        if (!this.container) {
          this.container = document.createElement('div');
          this.container.id = 'access-toast-container';
          document.body.appendChild(this.container);
        }
      }
    },

    key: function (type, title, message) {
      return type + '|' + title + '|' + message;
    },

    show: function (options) {
      this.init();

      var opts = typeof options === 'string' ? { message: options } : (options || {});
      var type = opts.type || 'success';
      var title = opts.title || (type === 'success' ? 'Success' : (type === 'error' ? 'Error' : 'Notice'));
      var message = opts.message || '';
      var duration = typeof opts.duration === 'number' ? opts.duration : 4500;
      var isRealtime = Boolean(opts.isRealtime || type === 'realtime');
      var dedupeKey = this.key(isRealtime ? 'realtime' : type, title, message);

      var existing = this.active.get(dedupeKey);
      if (existing) {
        existing.count += 1;
        if (existing.badgeEl) {
          existing.badgeEl.textContent = '×' + existing.count;
          existing.badgeEl.hidden = false;
        }
        clearTimeout(existing.dismissTimer);
        if (duration > 0) {
          existing.dismissTimer = setTimeout(function () { AccessToast._dismiss(dedupeKey); }, duration);
          var bar = existing.el.querySelector('.adv-toast-progress');
          if (bar) {
            bar.style.animation = 'none';
            void bar.offsetWidth;
            bar.style.animation = '';
            bar.style.animationDuration = duration + 'ms';
          }
        }
        return existing.el;
      }

      var toastEl = document.createElement('div');
      toastEl.className = 'adv-toast type-' + (isRealtime ? 'realtime' : type);

      var iconMap = { success: '✓', info: 'ℹ', warning: '⚠', error: '✕', realtime: '⚡' };
      var icon = iconMap[isRealtime ? 'realtime' : type] || '✓';

      var badgeHtml = isRealtime
        ? '<span class="adv-toast-badge live-pulse">Realtime SSE</span>'
        : (opts.badge ? '<span class="adv-toast-badge">' + esc(opts.badge) + '</span>' : '');

      var timeFmt = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });

      toastEl.innerHTML =
        '<div class="adv-toast-icon">' + icon + '</div>' +
        '<div class="adv-toast-content">' +
          '<div class="adv-toast-header">' +
            '<div class="adv-toast-title">' + esc(title) + '</div>' +
            '<div style="display:flex; align-items:center; gap:6px;">' +
              badgeHtml +
              '<span class="adv-toast-badge acc-dupe-badge" hidden></span>' +
              '<button type="button" class="adv-toast-close" title="Dismiss">✕</button>' +
            '</div>' +
          '</div>' +
          '<div class="adv-toast-msg">' + esc(message) + '</div>' +
          '<div class="adv-toast-meta"><span>' + timeFmt + '</span></div>' +
        '</div>' +
        (duration > 0 ? '<div class="adv-toast-progress" style="animation-duration:' + duration + 'ms;"></div>' : '');

      var entry = { el: toastEl, count: 1, dismissTimer: null, badgeEl: toastEl.querySelector('.acc-dupe-badge') };
      this.active.set(dedupeKey, entry);

      var self = this;
      var dismiss = function () { self._dismiss(dedupeKey); };

      var closeBtn = toastEl.querySelector('.adv-toast-close');
      if (closeBtn) {
        closeBtn.addEventListener('click', function (e) { e.stopPropagation(); dismiss(); });
      }

      toastEl.addEventListener('mouseenter', function () { clearTimeout(entry.dismissTimer); });
      toastEl.addEventListener('mouseleave', function () {
        if (duration > 0) entry.dismissTimer = setTimeout(dismiss, duration);
      });

      if (duration > 0) {
        entry.dismissTimer = setTimeout(dismiss, duration);
      }

      this.container.appendChild(toastEl);
      return toastEl;
    },

    _dismiss: function (dedupeKey) {
      var entry = this.active.get(dedupeKey);
      if (!entry || entry.el.classList.contains('leaving')) return;
      entry.el.classList.add('leaving');
      clearTimeout(entry.dismissTimer);
      this.active.delete(dedupeKey);
      setTimeout(function () {
        if (entry.el.parentNode) entry.el.parentNode.removeChild(entry.el);
      }, 300);
    },

    success: function (title, message, duration) {
      return this.show({ type: 'success', title: title || 'Success', message: message || '', duration: duration || 4500 });
    },
    info: function (title, message, duration) {
      return this.show({ type: 'info', title: title || 'Information', message: message || '', duration: duration || 4500 });
    },
    warning: function (title, message, duration) {
      return this.show({ type: 'warning', title: title || 'Warning', message: message || '', duration: duration || 5000 });
    },
    error: function (title, message, duration) {
      return this.show({ type: 'error', title: title || 'Error', message: message || '', duration: duration || 6000 });
    },
    realtime: function (title, message, duration) {
      return this.show({ type: 'realtime', title: title || 'Live Event', message: message || '', isRealtime: true, duration: duration || 5500 });
    }
  };

  window.AccessToast = AccessToast;
})();
