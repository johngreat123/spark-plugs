/**
 * The signed-in user's own account, from the admin console's account menu
 * (top right: name · role) - user, 2026-11-20: "a user logged in to the
 * dashboard can change profile and change password".
 *
 *  - Edit profile: full name and username (/api/account/profile). The same
 *    rules as Add users; a new username is a new sign-in name, so it asks for
 *    the current password. The top bar takes the new name at once.
 *  - Change password: current, new and again (/api/account/change-password -
 *    the workflow console's own: the password policy and history apply, and
 *    every other session on the account is signed out; this one stays).
 */
(function () {
  'use strict';

  const esc = function (s) { return window.AccessModal.esc(s); };
  const me = function () { return window.ACCESS_USER || {}; };
  const icon = function (name) { return window.AccessIcons ? window.AccessIcons.svg(name, 16) : ''; };

  function say(el, text, ok) {
    const box = el.querySelector('.acx-msg');
    box.textContent = text || '';
    box.hidden = !text;
    box.classList.toggle('is-ok', !!ok);
  }
  function busy(btn, on, label) {
    btn.disabled = on;
    if (label) btn.textContent = label;
  }
  // An eye on a password box: shows what is typed while held on.
  function eyeHtml(id) {
    return '<button type="button" class="acx-eye" data-eye="' + id + '" aria-label="Show password" title="Show password">' + icon('eye') + '</button>';
  }
  function wireEyes(el) {
    el.querySelectorAll('.acx-eye').forEach(function (b) {
      b.addEventListener('click', function () {
        const box = el.querySelector('#' + b.getAttribute('data-eye'));
        const show = box.type === 'password';
        box.type = show ? 'text' : 'password';
        b.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        b.title = show ? 'Hide password' : 'Show password';
        b.classList.toggle('is-on', show);
        box.focus();
      });
    });
  }
  // The top bar after a profile change: name, initials, the menu's header reads ACCESS_USER.
  function paintTopbar(u) {
    const name = document.getElementById('access-user-display');
    if (name) name.textContent = u.fullname || u.username;
    const av = document.querySelector('#access-user-btn .acc-avatar');
    if (av) {
      const parts = String(u.fullname || u.username || '').trim().split(/\s+/).filter(Boolean);
      av.textContent = ((parts[0] || '').charAt(0) + (parts.length > 1 ? parts[parts.length - 1].charAt(0) : '')).toUpperCase() || '?';
    }
  }

  function editProfile() {
    const u = me();
    window.AccessModal.open({
      title: 'Edit profile',
      sub: 'Your name as the consoles show it, and the username you sign in with.',
      cls: 'acx-modal',
      bodyHtml:
        '<div class="access-modal-field"><label for="acx-fullname">Full name</label>'
        + '<input type="text" id="acx-fullname" maxlength="100" autocomplete="name" value="' + esc(u.fullname || '') + '"></div>'
        + '<div class="access-modal-field"><label for="acx-username">Username</label>'
        + '<input type="text" id="acx-username" maxlength="50" autocomplete="username" spellcheck="false" value="' + esc(u.username || '') + '">'
        + '<div class="acx-hint">No spaces. Changing it changes how you sign in, on both consoles.</div></div>'
        + '<div class="access-modal-field acx-pw-field" hidden><label for="acx-current">Current password</label>'
        + '<div class="acx-pw"><input type="password" id="acx-current" autocomplete="current-password">' + eyeHtml('acx-current') + '</div>'
        + '<div class="acx-hint">Needed to change your username.</div></div>'
        + '<div class="acx-msg" role="alert" hidden></div>',
      actionsHtml: '<button type="button" class="access-btn" data-acx="cancel">Cancel</button>'
        + '<button type="button" class="access-btn primary" data-acx="save" disabled>Save profile</button>',
      onMount: function (el, close) {
        const full = el.querySelector('#acx-fullname');
        const user = el.querySelector('#acx-username');
        const pwField = el.querySelector('.acx-pw-field');
        const pw = el.querySelector('#acx-current');
        const save = el.querySelector('[data-acx="save"]');
        wireEyes(el);
        function sync() {
          const renamed = user.value.trim() !== String(u.username || '');
          pwField.hidden = !renamed;
          save.disabled = (full.value.trim() === String(u.fullname || '') && !renamed) || !full.value.trim() || !user.value.trim();
        }
        [full, user, pw].forEach(function (x) { x.addEventListener('input', function () { say(el, ''); sync(); }); });
        el.querySelector('[data-acx="cancel"]').addEventListener('click', close);
        function submit() {
          if (save.disabled) return;
          const body = { fullname: full.value.trim(), username: user.value.trim() };
          if (/\s/.test(body.username)) { say(el, 'A username cannot have spaces.'); user.focus(); return; }
          if (!pwField.hidden) {
            if (!pw.value) { say(el, 'Enter your current password to change your username.'); pw.focus(); return; }
            body.current_password = pw.value;
          }
          busy(save, true, 'Saving…');
          window.AccessAPI.post('/api/account/profile', body).then(function (res) {
            busy(save, false, 'Save profile');
            if (!res || !res.success) {
              say(el, (res && res.message) || 'Your profile could not be saved.');
              if (res && res.need_password) { pwField.hidden = false; pw.value = ''; pw.focus(); }
              sync();
              return;
            }
            const fresh = res.user || body;
            Object.assign(window.ACCESS_USER || {}, { fullname: fresh.fullname, username: fresh.username });
            paintTopbar(fresh);
            window.AccessToast.success('Profile Saved', res.message || 'Profile saved.');
            close();
          }).catch(function () {
            busy(save, false, 'Save profile');
            say(el, 'Could not reach the server.');
          });
        }
        save.addEventListener('click', submit);
        el.addEventListener('keydown', function (e) { if (e.key === 'Enter' && e.target.matches('input')) { e.preventDefault(); submit(); } });
        sync();
      }
    });
  }

  function changePassword() {
    const hint = window.ACCESS_PASSWORD_HINT || '';
    window.AccessModal.open({
      title: 'Change password',
      sub: 'Your other signed-in devices are signed out once it is changed; this one stays signed in.',
      cls: 'acx-modal',
      bodyHtml:
        '<div class="access-modal-field"><label for="acx-cur">Current password</label>'
        + '<div class="acx-pw"><input type="password" id="acx-cur" autocomplete="current-password">' + eyeHtml('acx-cur') + '</div></div>'
        + '<div class="access-modal-field"><label for="acx-new">New password</label>'
        + '<div class="acx-pw"><input type="password" id="acx-new" autocomplete="new-password">' + eyeHtml('acx-new') + '</div>'
        + (hint ? '<div class="acx-hint">' + esc(hint) + '</div>' : '') + '</div>'
        + '<div class="access-modal-field"><label for="acx-again">New password again</label>'
        + '<div class="acx-pw"><input type="password" id="acx-again" autocomplete="new-password">' + eyeHtml('acx-again') + '</div>'
        + '<div class="acx-match" aria-live="polite"></div></div>'
        + '<div class="acx-msg" role="alert" hidden></div>',
      actionsHtml: '<button type="button" class="access-btn" data-acx="cancel">Cancel</button>'
        + '<button type="button" class="access-btn primary" data-acx="save" disabled>Change password</button>',
      onMount: function (el, close) {
        const cur = el.querySelector('#acx-cur');
        const nw = el.querySelector('#acx-new');
        const again = el.querySelector('#acx-again');
        const match = el.querySelector('.acx-match');
        const save = el.querySelector('[data-acx="save"]');
        wireEyes(el);
        function sync() {
          const both = nw.value && again.value;
          match.textContent = !both ? '' : nw.value === again.value ? 'The two match.' : 'The two do not match yet.';
          match.className = 'acx-match' + (both ? (nw.value === again.value ? ' is-ok' : ' is-bad') : '');
          save.disabled = !cur.value || !nw.value || nw.value !== again.value;
        }
        [cur, nw, again].forEach(function (x) { x.addEventListener('input', function () { say(el, ''); sync(); }); });
        el.querySelector('[data-acx="cancel"]').addEventListener('click', close);
        function submit() {
          if (save.disabled) return;
          if (nw.value === cur.value) { say(el, 'The new password must be different from the current one.'); nw.focus(); return; }
          busy(save, true, 'Changing…');
          window.AccessAPI.post('/api/account/change-password', { current_password: cur.value, new_password: nw.value }).then(function (res) {
            busy(save, false, 'Change password');
            if (!res || !res.success) {
              say(el, (res && res.message) || 'Your password could not be changed.');
              sync();
              return;
            }
            window.AccessToast.success('Password Changed', res.message || 'Your password has been updated.');
            close();
          }).catch(function () {
            busy(save, false, 'Change password');
            say(el, 'Could not reach the server.');
          });
        }
        save.addEventListener('click', submit);
        el.addEventListener('keydown', function (e) { if (e.key === 'Enter' && e.target.matches('input')) { e.preventDefault(); submit(); } });
        sync();
      }
    });
  }

  window.AccessAccount = { editProfile: editProfile, changePassword: changePassword };
})();
