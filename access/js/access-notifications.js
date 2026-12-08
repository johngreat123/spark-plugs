/* Notifications page of the admin console (user, 2026-12-03): send a
 * notification to everyone or to one user, and see every message sent —
 * from here or from the workflow console's bell — filtered by who it went
 * to: everyone, or one user. Shown to whoever has "Send notifications" in
 * Permissions & Roles (app_feature:notify_send); the server checks the same.
 * Recipients see it under the bell in the workflow console at once.
 */
(function () {
  'use strict';

  var TITLE_MAX = 120, BODY_MAX = 1000;
  var root = null;
  var state = { to: 'all', audience: '', mine: false, usersLoaded: false };

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function toast(kind, title, msg) { if (window.AccessToast && window.AccessToast[kind]) window.AccessToast[kind](title, msg); }
  function when(s) {
    var d = new Date(String(s || '').replace(' ', 'T'));
    if (isNaN(d.getTime())) return String(s || '');
    return d.toLocaleString(undefined, { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
  }
  function seg(id, items, value) {
    return '<div class="acc-seg acc-nt-seg" id="' + id + '" role="group">' + items.map(function (it) {
      return '<button type="button" data-v="' + esc(it[0]) + '" aria-pressed="' + (it[0] === value) + '">' + esc(it[1]) + '</button>';
    }).join('') + '</div>';
  }
  function press(el, v) {
    Array.prototype.forEach.call(el.querySelectorAll('button'), function (b) { b.setAttribute('aria-pressed', String(b.getAttribute('data-v') === v)); });
  }

  function render(container) {
    root = container;
    state = { to: 'all', audience: '', mine: false, usersLoaded: false };
    container.innerHTML =
      '<div class="acc-nt-grid">' +
        '<div class="access-card acc-nt-send">' +
          '<div class="access-card-title">Send a notification</div>' +
          '<div class="access-card-sub">It appears under the bell in the workflow console straight away.</div>' +
          '<div class="acc-nt-field"><span class="acc-nt-label">To</span>' +
            seg('acc-nt-to', [['all', 'Everyone'], ['user', 'One user']], 'all') + '</div>' +
          '<div class="acc-nt-field" id="acc-nt-user-wrap" hidden><label class="acc-nt-label" for="acc-nt-user">User</label>' +
            '<select class="access-input" id="acc-nt-user" name="recipient_id"><option value="">Loading users…</option></select></div>' +
          '<div class="acc-nt-field"><label class="acc-nt-label" for="acc-nt-title">Title</label>' +
            '<input type="text" class="access-input" id="acc-nt-title" name="title" maxlength="' + TITLE_MAX + '" autocomplete="off" placeholder="What it is about"></div>' +
          '<div class="acc-nt-field"><label class="acc-nt-label" for="acc-nt-body">Message</label>' +
            '<textarea class="access-input acc-nt-body" id="acc-nt-body" name="body" maxlength="' + BODY_MAX + '" placeholder="The information to send"></textarea>' +
            '<div class="acc-nt-count" id="acc-nt-count">0 / ' + BODY_MAX + '</div></div>' +
          '<p class="acc-nt-err" id="acc-nt-err" role="alert" hidden></p>' +
          '<div class="acc-nt-actions"><button type="button" class="access-btn primary" id="acc-nt-send">Send</button></div>' +
        '</div>' +
        '<div class="access-card acc-nt-sent">' +
          '<div class="access-card-title">Sent</div>' +
          '<div class="access-card-sub">Every message sent, newest first, with how many of its readers have read it.</div>' +
          '<div class="access-toolbar">' +
            seg('acc-nt-aud', [['', 'All'], ['all', 'To everyone'], ['user', 'To one user']], '') +
            '<label class="acc-nt-mine"><input type="checkbox" id="acc-nt-mine"> Only mine</label>' +
            '<button type="button" class="access-btn" id="acc-nt-refresh">Refresh</button>' +
          '</div>' +
          '<div class="access-table-wrap" id="acc-nt-list"><div class="access-empty-state">Loading…</div></div>' +
        '</div>' +
      '</div>';

    var q = function (s) { return container.querySelector(s); };
    var toSeg = q('#acc-nt-to'), audSeg = q('#acc-nt-aud');
    var userWrap = q('#acc-nt-user-wrap'), userSel = q('#acc-nt-user');
    var titleIn = q('#acc-nt-title'), bodyIn = q('#acc-nt-body'), countEl = q('#acc-nt-count');
    var errEl = q('#acc-nt-err'), sendBtn = q('#acc-nt-send');

    toSeg.addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b) return;
      state.to = b.getAttribute('data-v'); press(toSeg, state.to);
      userWrap.hidden = state.to !== 'user';
      if (state.to === 'user') loadUsers(userSel);
    });
    audSeg.addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b) return;
      state.audience = b.getAttribute('data-v'); press(audSeg, state.audience); load();
    });
    q('#acc-nt-mine').addEventListener('change', function (e) { state.mine = e.target.checked; load(); });
    q('#acc-nt-refresh').addEventListener('click', load);
    bodyIn.addEventListener('input', function () { countEl.textContent = bodyIn.value.length + ' / ' + BODY_MAX; });

    function fail(msg) { errEl.textContent = msg; errEl.hidden = false; }

    sendBtn.addEventListener('click', function () {
      errEl.hidden = true;
      var title = titleIn.value.trim(), body = bodyIn.value.trim();
      if (state.to === 'user' && !userSel.value) { fail('Choose the user to send it to.'); return; }
      if (!title || !body) { fail('Enter a title and a message.'); return; }
      var payload = { to: state.to, title: title, body: body };
      if (state.to === 'user') payload.recipient_id = Number(userSel.value);
      var go = function () {
        sendBtn.disabled = true; sendBtn.classList.add('is-loading');
        window.AccessAPI.post('/api/access/notifications/send', payload).then(function (data) {
          if (data && data.success) {
            toast('success', 'Notification sent', data.message || 'Sent.');
            titleIn.value = ''; bodyIn.value = ''; countEl.textContent = '0 / ' + BODY_MAX;
            load();
          } else {
            fail((data && data.message) || 'Could not send it.');
          }
        }).catch(function () { fail('Could not reach the server.'); })
          .then(function () { sendBtn.disabled = false; sendBtn.classList.remove('is-loading'); });
      };
      // A message to everyone reaches every account: asked once first.
      if (state.to === 'all' && window.AccessModal && window.AccessModal.confirm) {
        window.AccessModal.confirm({ title: 'Send to everyone?', message: '“' + esc(title) + '” will go to every active account.', confirmLabel: 'Send to everyone' }).then(function (ok) { if (ok) go(); });
      } else {
        go();
      }
    });

    load();
  }

  function loadUsers(sel) {
    if (state.usersLoaded) return;
    state.usersLoaded = true;
    window.AccessAPI.get('/api/access/notifications/recipients').then(function (data) {
      var users = (data && data.users) || [];
      sel.innerHTML = '<option value="">Choose a user</option>' + users.map(function (u) {
        return '<option value="' + Number(u.id) + '">' + esc(u.username + (u.fullname ? ' — ' + u.fullname : '')) + '</option>';
      }).join('');
    }).catch(function () {
      state.usersLoaded = false;
      sel.innerHTML = '<option value="">Could not load users</option>';
    });
  }

  function load() {
    if (!root) return;
    var box = root.querySelector('#acc-nt-list');
    if (!box) return;
    var params = {};
    if (state.audience) params.audience = state.audience;
    if (state.mine) params.mine = '1';
    window.AccessAPI.get('/api/access/notifications/list', params).then(function (data) {
      if (!data || !data.success) { box.innerHTML = '<div class="access-empty-state">' + esc((data && data.message) || 'Could not load what was sent.') + '</div>'; return; }
      var items = data.items || [];
      if (!items.length) {
        box.innerHTML = '<div class="access-empty-state">' + (state.audience || state.mine ? 'Nothing sent matches this filter.' : 'No notifications have been sent yet.') + '</div>';
        return;
      }
      box.innerHTML = '<table class="access-table acc-nt-table"><thead><tr><th>Sent</th><th>From</th><th>To</th><th>Message</th><th>Read</th></tr></thead><tbody>' +
        items.map(function (n) {
          var everyone = n.audience === 'all';
          var all = n.of > 0 && n.reads >= n.of;
          return '<tr>' +
            '<td class="acc-nt-when">' + esc(when(n.created_at)) + '</td>' +
            '<td>' + esc(n.from || '—') + '</td>' +
            '<td><span class="acc-pill ' + (everyone ? 'is-brand' : 'is-info') + '">' + esc(everyone ? 'Everyone' : n.to) + '</span></td>' +
            '<td class="acc-nt-msg"><div class="acc-nt-title-cell">' + esc(n.title) + '</div><div class="acc-nt-text">' + esc(n.body) + '</div></td>' +
            '<td><span class="acc-pill plain ' + (all ? 'is-success' : '') + '" title="' + esc(n.reads + ' of ' + n.of + ' have read it') + '">' +
              esc(everyone ? n.reads + ' / ' + n.of : (n.reads ? 'Read' : 'Unread')) + '</span></td>' +
          '</tr>';
        }).join('') + '</tbody></table>';
    }).catch(function () { box.innerHTML = '<div class="access-empty-state">Could not reach the server.</div>'; });
  }

  window.AccessNotifications = { render: render, refresh: load };
})();
