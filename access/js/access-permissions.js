/* Permissions & Roles tab — developer always has it, admin has it by
 * default (editable like any other role), customer never does. Grant/revoke
 * tab access per role, add a user, change a user's role, and admin-console
 * password resets.
 */
(function () {
  'use strict';

  let containerRef = null;

  // Permission Matrix scope — 'role' (the original, unchanged behavior: one
  // column per role) or 'user' (one column for a single picked account,
  // showing its effective permissions — override where one exists, else the
  // role default — with a way to grant/revoke or clear back to inherited).
  // Reset on every fresh render() (a new tab open), not persisted beyond that.
  let matrixScope = 'role';
  let matrixUsersFilter = '';
  // Separate search box over the Users table at the bottom — independent of
  // the matrix scope picker above, since narrowing one list has nothing to
  // do with narrowing the other.
  let usersTableFilter = '';
  // Password Policy card: the general rules ('all') or one user's own
  // ('user', policyUserId). Kept across reloads of the tab's data.
  let policyScope = 'all';
  let policyUserId = 0;

  function render(container) {
    containerRef = container;
    matrixScope = 'role';
    matrixUsersFilter = '';
    usersTableFilter = '';
    policyScope = 'all';
    policyUserId = 0;
    container.innerHTML = window.AccessUI.loader('Loading permissions…');
    load();
  }

  function load() {
    if (!containerRef) return;
    Promise.all([
      window.AccessAPI.get('/api/access/permissions/list'),
      window.AccessAPI.get('/api/access/permissions/users'),
      window.AccessAPI.get('/api/access/settings/get')
    ]).then(function (results) {
      const permData = results[0];
      const userData = results[1];
      const settingsData = results[2];

      if (!permData || !permData.success || !userData || !userData.success) {
        // Say which request failed and what the server said ("Server error."
        // unless APP_DEBUG is on, which adds the PHP error) — a bare "could
        // not load" left nothing to go on when it happened only online.
        const failed = (!permData || !permData.success) ? ['permissions list', permData] : ['users list', userData];
        // With APP_DEBUG=1 the server sends the real error(s) as `debug`.
        const details = failed[1] && Array.isArray(failed[1].debug)
          ? failed[1].debug.map(function (d) { return d.error; }).join(' | ') : '';
        const reason = failed[1] ? (failed[1].message || '') + (failed[1].error ? ' — ' + failed[1].error : '') + (details ? ' — ' + details : '') : 'No response.';
        console.error('Permissions & Roles: the ' + failed[0] + ' failed to load.', failed[1]);
        containerRef.innerHTML = '<div class="access-empty-state">Could not load permissions (' + escapeHtml(failed[0]) + '): ' + escapeHtml(reason) + '</div>';
        return;
      }

      // Loaded, but the server worked round a schema problem (e.g. a column
      // access/migration.sql adds) — say so in the console, once.
      [permData, userData].forEach(function (d) {
        if (d && Array.isArray(d.debug) && d.debug.length) console.warn('Permissions & Roles — database notes:', d.debug);
      });
      renderAll(containerRef, permData, userData, settingsData);
    }).catch(function () {
      containerRef.innerHTML = '<div class="access-empty-state">Could not reach the server.</div>';
    });
  }

  // The Permission Matrix's scope switcher — "By role" (default, unchanged
  // matrix) or "By specific user", which needs a way to find that one user
  // first. Reuses the same users list the Users table below already has
  // (userData.users), just filtered by whatever's typed into the search box.
  function buildMatrixScopeBar(userData) {
    let html = '<div class="access-scope-bar" style="display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin:0 0 10px;">' +
      '<div class="acc-seg" id="acc-perm-scope-seg" role="group" aria-label="Permission scope">' +
        '<span class="acc-seg-thumb"></span>' +
        '<button type="button" data-scope="role" aria-pressed="' + (matrixScope === 'role') + '">By role</button>' +
        '<button type="button" data-scope="user" aria-pressed="' + (matrixScope === 'user') + '">By specific user</button>' +
      '</div>';

    if (matrixScope === 'user') {
      html += '<input type="text" id="acc-matrix-user-search" class="access-input" style="max-width:260px;" placeholder="Search username or full name…" value="' + escapeHtml(matrixUsersFilter) + '" autocomplete="off">';
    }
    html += '</div>';

    if (matrixScope === 'user') {
      const q = matrixUsersFilter.trim().toLowerCase();
      const matches = (userData.users || []).filter(function (u) {
        if (u.role === 'developer') return false;
        if (!q) return true;
        return u.username.toLowerCase().indexOf(q) !== -1 || u.fullname.toLowerCase().indexOf(q) !== -1;
      }).slice(0, 12);

      if (matches.length) {
        html += '<div class="access-scope-results" style="display:flex; flex-direction:column; gap:2px; margin-bottom:8px; max-width:420px;">' +
          matches.map(function (u) {
            return '<button type="button" class="acc-matrix-user-pick" data-user-id="' + u.id + '" style="text-align:left; padding:7px 10px; border:1px solid var(--border); border-radius:8px; background:var(--panel); cursor:pointer; font-size:12.5px;">' +
              '<strong>' + escapeHtml(u.username) + '</strong> — ' + escapeHtml(u.fullname) + ' <span style="color:var(--text-2);">(' + escapeHtml(u.role) + ')</span>' +
              '<span style="float:right; color:var(--text-2);">Edit permissions &rsaquo;</span>' +
              '</button>';
          }).join('') + '</div>';
      } else {
        html += '<div class="access-card-sub" style="margin-bottom:8px;">No matching users.</div>';
      }
    }

    return html;
  }

  // The main workflow console, one table per module in the console's own
  // order: the module's row (app_section:<module> — on the Main Page) with
  // that module's own tabs under it (app_tab:<module>:<tab>). A module shows
  // when its row is ticked; inside it, a tab shows when its row is ticked
  // too — and the server refuses what a hidden tab would write
  // (models/AppGuard.php).
  const APP_MODULE_NAMES = { supplementary: 'Supplementary', plugmaster: 'Plug Master', prefix: 'Prefixes', mayt: 'MAYT', trim: 'Trim', incomplete: 'Incomplete VINs', famline: 'plugdetails', apref: 'Apref' };
  const APP_TAB_NAMES = {
    create: 'Create', edit: 'Edit', duplicate: 'Duplicate', report: 'Report', input: 'Input', lookup: 'Plug Lookup'
  };
  const TRIM_TAB_NAMES = {
    create: 'Create Trim', edit: 'Edit Trim', rows: 'Add Trim', msrp: 'Add MSRP', report: 'Reports'
  };
  const APP_GROUP_PREFIX = 'Main Workflow Console — ';
  // The console's account tools and notifications (app_feature:*, 2026-12-03).
  const FEATURE_GROUP = 'Account & notifications';
  const FEATURE_NAMES = {
    security: ['Account Security', 'The shield icon: two-factor authentication and signed-in devices'],
    password: ['Reset Password (always)', 'Keeps the lock icon. Without it, it shows only for a new password due, or while a Password window is open'],
    notify_send: ['Send notifications', 'Send information to one user or to everyone from the bell and the admin console’s Notifications page'],
    security_monitor: ['Security page', 'The admin console’s Security page: the security log, IP bans, the guards’ modes and the file check'],
    interface_manager: ['Interface Manager', 'The admin console’s Interface Manager: interface mappings, encrypted backups, cleanups (deleting admin tables) and restore']
  };
  function featureOf(key) {
    return key.indexOf('app_feature:') === 0 ? key.slice('app_feature:'.length) : null;
  }
  // app_section:trim / app_tab:trim:msrp -> 'trim'; anything else -> null.
  function appModuleOf(key) {
    const parts = key.split(':');
    if (parts[0] === 'app_section' && parts.length === 2) return parts[1];
    if (parts[0] === 'app_tab' && parts.length === 3) return parts[1];
    return null;
  }
  function groupLabel(key) {
    if (key.indexOf('db_table:') === 0) return 'Admin Console — Database Tables';
    if (featureOf(key)) return APP_GROUP_PREFIX + FEATURE_GROUP;
    const module = appModuleOf(key);
    if (module) return APP_GROUP_PREFIX + (APP_MODULE_NAMES[module] || module);
    return 'Admin Console — Other';
  }
  function groupNote(group) {
    if (group.indexOf(APP_GROUP_PREFIX) !== 0) return '';
    if (group === APP_GROUP_PREFIX + FEATURE_GROUP) {
      return 'The icons at the top of the workflow console. Reset Password always shows for a new account’s first password and after a reset; '
        + 'to let someone change theirs for a while, use Password window on their row under Users. The server refuses what is switched off.';
    }
    if (group === APP_GROUP_PREFIX + APP_MODULE_NAMES.famline || group === APP_GROUP_PREFIX + APP_MODULE_NAMES.apref) {
      return 'First row: the module shows on the console’s Main Page. Rows under it: its tabs, each shown inside the module when ticked. '
        + 'Create adds rows to the table; Edit shows every row, finds them (' + (group.indexOf('plugdetails') !== -1 ? 'by VIN, VFAM or OEM No' : 'by Cross Ref No or AF Part No')
        + '), changes and deletes them. A write whose tab is off is refused.';
    }
    if (group === APP_GROUP_PREFIX + APP_MODULE_NAMES.incomplete) {
      return 'First row: the module shows on the console’s Main Page. Rows under it: its tabs, each shown inside the module when ticked. '
        + 'Input adds VINs; Report fetches them and changes their Plug / Duty ticks. A write whose tab is off is refused.';
    }
    return 'First row: the module shows on the console’s Main Page. Rows under it: its tabs, each shown inside the module when ticked. '
      + 'Report only reads; the other tabs write, and a write whose tab is off is refused.';
  }

  // Each main-console key as the console names it; the stored key under it.
  function keyCellHtml(key) {
    const parts = key.split(':');
    const module = appModuleOf(key);
    const keyLine = '<div style="color:var(--text-2); font-size:10.5px; font-family:monospace;">' + escapeHtml(key) + '</div>';
    const feature = featureOf(key);
    if (feature) {
      const fn = FEATURE_NAMES[feature] || [feature, ''];
      return '<strong>' + escapeHtml(fn[0]) + '</strong>'
        + (fn[1] ? ' <span style="color:var(--text-2); font-size:11.5px;">— ' + escapeHtml(fn[1]) + '</span>' : '') + keyLine;
    }
    if (!module) return escapeHtml(key);
    if (parts[0] === 'app_section') {
      return '<strong>' + escapeHtml(APP_MODULE_NAMES[module] || module) + '</strong>'
        + ' <span style="color:var(--text-2); font-size:11.5px;">— module on the Main Page</span>' + keyLine;
    }
    const names = module === 'trim' ? TRIM_TAB_NAMES : APP_TAB_NAMES;
    const extra = parts[2] === 'edit' ? ' <span style="color:var(--text-2); font-size:11.5px;">— also Report’s edit pencils</span>' : '';
    return '<div style="padding-left:18px;"><span style="color:var(--text-2);">↳</span> <strong>' + escapeHtml(names[parts[2]] || parts[2]) + '</strong>'
      + extra + keyLine + '</div>';
  }
  function groupHeadHtml(group) {
    const note = groupNote(group);
    return '<div style="font-size:11.5px; font-weight:700; color:var(--text-2); text-transform:uppercase; letter-spacing:.03em; margin:14px 0 ' + (note ? '2px' : '8px') + ';">' + escapeHtml(group) + '</div>'
      + (note ? '<div class="access-card-sub" style="margin:0 0 8px;">' + escapeHtml(note) + '</div>' : '');
  }

  // The admin console's groups A-Z, then the main console's modules in the
  // console's own order (the first key of each in Permission::APP_TAB_KEYS).
  function sortGroups(groups, order) {
    const rank = function (g) {
      const at = order.findIndex(function (k) { return groupLabel(k) === g; });
      return at === -1 ? -1 : at;
    };
    return groups.sort(function (a, b) {
      const ra = rank(a), rb = rank(b);
      if (ra !== rb) return ra - rb;
      return a < b ? -1 : (a > b ? 1 : 0);
    });
  }

  // Main-console keys follow the console's own order (Permission::APP_TAB_KEYS
  // — each module, then its tabs); everything else stays A-Z.
  function sortGroupKeys(keys, order) {
    return keys.sort(function (a, b) {
      const ia = order.indexOf(a);
      const ib = order.indexOf(b);
      if (ia !== -1 && ib !== -1) return ia - ib;
      if (ia !== -1) return -1;
      if (ib !== -1) return 1;
      return a < b ? -1 : (a > b ? 1 : 0);
    });
  }

  // ---- One user's permissions, in a window ------------------------------
  //
  // Every permission the matrix lists, in one table (columns line up from
  // group to group): its readable name, what the role gives, the switch for
  // this user, and who sets it. A switch put back to the role's value follows
  // the role again (no override is kept); one that differs applies to this
  // user only. Search, a view (all / allowed / blocked / set for this user),
  // and per-group Allow all / Block all / Use role. Nothing is saved until
  // Save changes, which sends every change at once (/permissions/save-user).
  // (Redesigned 2026-11-18, user: the old window was hard to read.)
  const ADMIN_PAGE_NAMES = { activity_log: 'Activity Log', permissions: 'Permissions & Roles', backup: 'Backups (Interface Manager: Backup Manager, Scheduler Manager, Monitoring)' };
  function upLabel(key) {
    const parts = key.split(':');
    const module = appModuleOf(key);
    const feature = featureOf(key);
    if (feature) {
      const fn = FEATURE_NAMES[feature] || [feature, ''];
      return { name: fn[0], sub: fn[1], mono: false, child: false };
    }
    if (module) {
      if (parts[0] === 'app_section') return { name: APP_MODULE_NAMES[module] || module, sub: 'Module on the Main Page', mono: false, child: false };
      const names = module === 'trim' ? TRIM_TAB_NAMES : APP_TAB_NAMES;
      return { name: names[parts[2]] || parts[2], sub: parts[2] === 'edit' ? 'Also Report’s edit pencils' : '', mono: false, child: true };
    }
    const nav = window.AccessNav;
    const n = nav && nav.NAV ? nav.NAV[nav.keyOf(key)] : null;
    if (key.indexOf('db_table:') === 0) return { name: n ? n.label : key.slice(9), sub: key.slice(9), mono: true, child: false };
    return { name: n ? n.label : (ADMIN_PAGE_NAMES[key] || key), sub: 'Page', mono: false, child: false };
  }
  // [where, what]: ['Admin console', 'Database tables'], ['Workflow console', 'Plug Master'].
  function upGroupName(g) {
    if (g === 'Admin Console — Database Tables') return ['Admin console', 'Database tables'];
    if (g === 'Admin Console — Other') return ['Admin console', 'Pages'];
    if (g.indexOf(APP_GROUP_PREFIX) === 0) return ['Workflow console', g.slice(APP_GROUP_PREFIX.length)];
    return ['', g];
  }
  function initialsOf(user) {
    const words = String(user.fullname || user.username || '?').trim().split(/\s+/);
    return ((words[0] || '?').charAt(0) + (words.length > 1 ? words[words.length - 1].charAt(0) : '')).toUpperCase();
  }

  function openUserPermissions(user, permData) {
    const appKeyOrder = permData.app_key_order || [];
    const roleGives = {};
    const byGroup = {};
    (permData.matrix || []).forEach(function (row) {
      if (String(row.role).toLowerCase() === String(user.role).toLowerCase()) {
        roleGives[String(row.tab_key).toLowerCase()] = !!Number(row.allowed);
      }
      const g = groupLabel(row.tab_key);
      if (!byGroup[g]) byGroup[g] = {};
      byGroup[g][row.tab_key] = true;
    });
    const groups = sortGroups(Object.keys(byGroup), appKeyOrder).map(function (g) {
      return { name: g, keys: sortGroupKeys(Object.keys(byGroup[g]), appKeyOrder) };
    });

    // key (lower case) -> { key, role, start: 'inherit'|'allow'|'deny', mode }
    const state = {};
    let view = 'all';
    let query = '';
    function roleOf(k) { return !!roleGives[k.toLowerCase()]; }
    function effective(st) { return st.mode === 'inherit' ? st.role : st.mode === 'allow'; }
    function stOf(k) { return state[k.toLowerCase()]; }
    function changes() {
      return Object.keys(state).filter(function (k) { return state[k].mode !== state[k].start; })
        .map(function (k) { return { tab_key: state[k].key, mode: state[k].mode }; });
    }
    // Switched on or off for this user: the role's value follows the role.
    function setOn(st, on) { st.mode = on === st.role ? 'inherit' : (on ? 'allow' : 'deny'); }

    function sourceHtml(st) {
      const own = st.mode !== 'inherit';
      return '<span class="acc-up-src' + (own ? ' is-own' : '') + '">' + (own ? 'This user' : 'Role') + '</span>'
        + (st.mode !== st.start ? '<span class="acc-up-dot" title="Not saved yet">Unsaved</span>' : '')
        + (own ? '<button type="button" class="acc-up-revert" title="Follow the role again">Use role</button>' : '');
    }
    function rowHtml(k) {
      const st = stOf(k);
      const on = effective(st);
      const l = upLabel(k);
      return '<tr class="acc-up-row' + (l.child ? ' is-child' : '') + (st.mode !== 'inherit' ? ' is-own' : '') + '" data-key="' + escapeHtml(k) + '">'
        + '<td class="acc-up-name"><div class="acc-up-label">' + escapeHtml(l.name) + '</div>'
        + (l.sub ? '<div class="acc-up-sub' + (l.mono ? ' is-mono' : '') + '">' + escapeHtml(l.sub) + '</div>' : '') + '</td>'
        + '<td class="acc-up-role"><span class="acc-up-rolepill' + (st.role ? ' is-on' : '') + '">' + (st.role ? 'On' : 'Off') + '</span></td>'
        + '<td class="acc-up-access"><label class="acc-switch"><input type="checkbox" role="switch" class="acc-up-toggle"' + (on ? ' checked' : '')
        + ' aria-label="' + escapeHtml(l.name) + ' for ' + escapeHtml(user.username) + '"><span class="track"></span><span class="thumb"></span></label>'
        + '<span class="acc-up-onoff' + (on ? ' is-on' : '') + '">' + (on ? 'Allowed' : 'Blocked') + '</span></td>'
        + '<td class="acc-up-source">' + sourceHtml(st) + '</td></tr>';
    }
    function groupCountText(g) {
      let on = 0, own = 0;
      g.keys.forEach(function (k) { const st = stOf(k); if (effective(st)) on++; if (st.mode !== 'inherit') own++; });
      return on + ' of ' + g.keys.length + ' allowed' + (own ? ' · ' + own + ' set for this user' : '');
    }
    function tableHtml() {
      return '<table class="acc-up-table"><colgroup><col><col class="c-role"><col class="c-access"><col class="c-src"></colgroup>'
        + '<thead><tr><th>Permission</th><th>Role <span class="acc-up-th-sub">' + escapeHtml(user.role) + '</span></th>'
        + '<th>' + escapeHtml(user.username) + '</th><th>Set by</th></tr></thead>'
        + groups.map(function (g, i) {
          const n = upGroupName(g.name);
          return '<tbody class="acc-up-group" data-gi="' + i + '"><tr class="acc-up-ghead"><th colspan="4"><div class="acc-up-ghead-in">'
            + '<div class="acc-up-gname">' + (n[0] ? '<span class="acc-up-gwhere">' + escapeHtml(n[0]) + '</span>' : '')
            + '<strong>' + escapeHtml(n[1]) + '</strong><span class="acc-up-gcount">' + escapeHtml(groupCountText(g)) + '</span></div>'
            + '<div class="acc-up-gacts" role="group" aria-label="' + escapeHtml(n[1]) + ': all at once">'
            + '<button type="button" data-g="on">Allow all</button><button type="button" data-g="off">Block all</button><button type="button" data-g="role">Use role</button>'
            + '</div></div></th></tr>' + g.keys.map(rowHtml).join('') + '</tbody>';
        }).join('')
        + '</table><div class="acc-up-none" hidden>No permission matches your search.</div>';
    }
    function skeletonHtml() {
      let rows = '';
      for (let i = 0; i < 9; i++) rows += '<div class="acc-up-skel-row"><span style="width:' + (34 + (i * 17) % 30) + '%"></span><span></span><span></span><span></span></div>';
      return '<div class="acc-up-skel" aria-busy="true" aria-label="Loading ' + escapeHtml(user.username) + '’s permissions">' + rows + '</div>';
    }

    const modal = window.AccessModal.open({
      title: '<span class="acc-up-title"><span class="acc-up-av" aria-hidden="true">' + escapeHtml(initialsOf(user)) + '</span>'
        + '<span>Permissions · ' + escapeHtml(user.username) + '</span><span class="acc-up-rolechip">' + escapeHtml(user.role) + '</span></span>',
      sub: (user.fullname ? escapeHtml(user.fullname) + ' · ' : '') + 'Changes apply to this user only. A switch put back to the role’s value follows the role again.',
      cls: 'acc-up-modal',
      wide: true,
      sticky: true,
      bodyHtml: skeletonHtml(),
      actionsHtml: '<span class="acc-up-count">No changes</span>'
        + '<button type="button" class="access-btn" data-act="role-all" title="Every switch back to the role’s value">Reset all to role</button>'
        + '<button type="button" class="access-btn" data-act="cancel">Cancel</button>'
        + '<button type="button" class="access-btn primary" data-act="submit" disabled>Save changes</button>'
    });
    const el = modal.el;
    const body = el.querySelector('.access-modal-body');
    const submitBtn = el.querySelector('[data-act="submit"]');
    const resetBtn = el.querySelector('[data-act="role-all"]');
    const countEl = el.querySelector('.acc-up-count');

    // Search and view sit between the head and the scrolling table.
    const tools = document.createElement('div');
    tools.className = 'acc-up-tools';
    tools.innerHTML = '<div class="acc-searchbox acc-up-search">' + (window.AccessIcons ? window.AccessIcons.svg('search', 16) : '')
      + '<input type="text" class="acc-input" placeholder="Search permissions… (plug master, create, supplementary)" aria-label="Search permissions" autocomplete="off" disabled>'
      + '<button type="button" class="acc-clear" aria-label="Clear search" hidden>' + (window.AccessIcons ? window.AccessIcons.svg('x', 14) : '&#10005;') + '</button></div>'
      + '<div class="acc-up-views" role="group" aria-label="Show">'
      + [['all', 'All'], ['on', 'Allowed'], ['off', 'Blocked'], ['own', 'Set for this user']].map(function (v) {
        return '<button type="button" data-view="' + v[0] + '" aria-pressed="' + (v[0] === view) + '" disabled>' + v[1] + ' <b>–</b></button>';
      }).join('') + '</div>';
    el.insertBefore(tools, body);
    const search = tools.querySelector('input');
    const clearBtn = tools.querySelector('.acc-clear');

    function refreshCount() {
      const n = changes().length;
      countEl.innerHTML = n ? '<span class="acc-up-dot" aria-hidden="true"></span>' + n + ' unsaved change' + (n === 1 ? '' : 's') : 'No changes';
      countEl.classList.toggle('is-dirty', n > 0);
      submitBtn.disabled = n === 0;
      resetBtn.disabled = !Object.keys(state).some(function (k) { return state[k].mode !== 'inherit'; });
      const tally = { all: 0, on: 0, off: 0, own: 0 };
      Object.keys(state).forEach(function (k) {
        const st = state[k];
        tally.all++;
        tally[effective(st) ? 'on' : 'off']++;
        if (st.mode !== 'inherit') tally.own++;
      });
      Array.prototype.forEach.call(tools.querySelectorAll('[data-view]'), function (b) { b.querySelector('b').textContent = tally[b.getAttribute('data-view')]; });
    }
    function repaintRow(tr) {
      const fresh = document.createElement('tbody');
      fresh.innerHTML = rowHtml(tr.getAttribute('data-key'));
      fresh.firstChild.hidden = tr.hidden;
      tr.replaceWith(fresh.firstChild);
    }
    function repaintGroup(tbody) {
      const g = groups[Number(tbody.getAttribute('data-gi'))];
      tbody.querySelector('.acc-up-gcount').textContent = groupCountText(g);
    }
    function matches(k, groupText) {
      const st = stOf(k);
      if (view === 'on' && !effective(st)) return false;
      if (view === 'off' && effective(st)) return false;
      if (view === 'own' && st.mode === 'inherit') return false;
      if (!query) return true;
      const l = upLabel(k);
      return (l.name + ' ' + l.sub + ' ' + k + ' ' + groupText).toLowerCase().indexOf(query) !== -1;
    }
    function applyFilter() {
      let any = false;
      Array.prototype.forEach.call(body.querySelectorAll('.acc-up-group'), function (tbody) {
        const g = groups[Number(tbody.getAttribute('data-gi'))];
        const groupText = upGroupName(g.name).join(' ');
        let shown = 0;
        Array.prototype.forEach.call(tbody.querySelectorAll('tr[data-key]'), function (tr) {
          const hit = matches(tr.getAttribute('data-key'), groupText);
          tr.hidden = !hit;
          if (hit) shown++;
        });
        tbody.hidden = shown === 0;
        if (shown) any = true;
      });
      const none = body.querySelector('.acc-up-none');
      if (none) {
        none.hidden = any;
        none.textContent = query ? 'No permission matches “' + search.value.trim() + '”.' : 'Nothing to show in this view.';
      }
    }

    function cancel() {
      if (!changes().length) { modal.close(); return; }
      window.AccessModal.confirm({
        title: 'Discard changes?',
        message: changes().length + ' change(s) to ' + escapeHtml(user.username) + ' are not saved.',
        confirmLabel: 'Discard', danger: true
      }).then(function (yes) { if (yes) modal.close(); });
    }
    el.querySelector('[data-act="cancel"]').addEventListener('click', cancel);
    const closeBtn = el.querySelector('.access-modal-close');
    if (closeBtn) {
      // Closing with changes asks first, as Cancel does.
      const plain = closeBtn.cloneNode(true);
      closeBtn.replaceWith(plain);
      plain.addEventListener('click', cancel);
    }
    resetBtn.disabled = true;

    window.AccessAPI.get('/api/access/permissions/list', { user_id: user.id }).then(function (res) {
      if (!res || !res.success) {
        body.innerHTML = '<div class="access-empty-state">Could not load this user’s permissions: ' + escapeHtml((res && res.message) || 'no answer') + '</div>';
        return;
      }
      const own = {};
      (res.user_overrides || []).forEach(function (r) { own[String(r.tab_key).toLowerCase()] = !!Number(r.allowed); });
      groups.forEach(function (g) {
        g.keys.forEach(function (k) {
          const lk = k.toLowerCase();
          const start = Object.prototype.hasOwnProperty.call(own, lk) ? (own[lk] ? 'allow' : 'deny') : 'inherit';
          state[lk] = { key: k, role: roleOf(k), start: start, mode: start };
        });
      });
      body.innerHTML = tableHtml();
      Array.prototype.forEach.call(tools.querySelectorAll('input, button'), function (x) { x.disabled = false; });
      refreshCount();

      body.addEventListener('change', function (e) {
        if (!e.target.classList.contains('acc-up-toggle')) return;
        const tr = e.target.closest('tr');
        setOn(stOf(tr.getAttribute('data-key')), e.target.checked);
        const tbody = tr.closest('tbody');
        repaintRow(tr);
        repaintGroup(tbody);
        refreshCount();
        const again = tbody.querySelector('tr[data-key="' + (window.CSS && CSS.escape ? CSS.escape(tr.getAttribute('data-key')) : tr.getAttribute('data-key')) + '"] .acc-up-toggle');
        if (again) again.focus();
      });
      body.addEventListener('click', function (e) {
        const revert = e.target.closest && e.target.closest('.acc-up-revert');
        if (revert) {
          const tr = revert.closest('tr');
          const tbody = tr.closest('tbody');
          stOf(tr.getAttribute('data-key')).mode = 'inherit';
          repaintRow(tr);
          repaintGroup(tbody);
          refreshCount();
          return;
        }
        const bulk = e.target.closest && e.target.closest('.acc-up-gacts button');
        if (!bulk) return;
        const tbody = bulk.closest('tbody');
        const what = bulk.getAttribute('data-g');
        // Only the rows on show: a search narrows what "all" means.
        Array.prototype.forEach.call(tbody.querySelectorAll('tr[data-key]'), function (tr) {
          if (tr.hidden) return;
          const st = stOf(tr.getAttribute('data-key'));
          if (what === 'role') st.mode = 'inherit'; else setOn(st, what === 'on');
          repaintRow(tr);
        });
        repaintGroup(tbody);
        refreshCount();
      });
      search.addEventListener('input', function () {
        query = search.value.trim().toLowerCase();
        clearBtn.hidden = !query;
        applyFilter();
      });
      clearBtn.addEventListener('click', function () { search.value = ''; query = ''; clearBtn.hidden = true; applyFilter(); search.focus(); });
      Array.prototype.forEach.call(tools.querySelectorAll('[data-view]'), function (b) {
        b.addEventListener('click', function () {
          view = b.getAttribute('data-view');
          Array.prototype.forEach.call(tools.querySelectorAll('[data-view]'), function (x) { x.setAttribute('aria-pressed', String(x === b)); });
          applyFilter();
        });
      });
      search.focus();
    }).catch(function () {
      body.innerHTML = '<div class="access-empty-state">Could not reach the server.</div>';
    });

    resetBtn.addEventListener('click', function () {
      Object.keys(state).forEach(function (k) { state[k].mode = 'inherit'; });
      Array.prototype.forEach.call(body.querySelectorAll('tr[data-key]'), repaintRow);
      Array.prototype.forEach.call(body.querySelectorAll('.acc-up-group'), repaintGroup);
      refreshCount();
    });

    submitBtn.addEventListener('click', function () {
      const list = changes();
      if (!list.length) return;
      window.AccessUI.setBtnLoading(submitBtn, true);
      window.AccessAPI.post('/api/access/permissions/save-user', { user_id: user.id, changes: list }).then(function (res) {
        window.AccessUI.setBtnLoading(submitBtn, false);
        if (res && res.success) {
          window.AccessToast.success('Permissions Saved', list.length + ' change' + (list.length === 1 ? '' : 's') + ' saved for ' + user.username + '.');
          modal.close();
          load();
        } else {
          refreshCount();
          window.AccessToast.error('Not Saved', (res && res.message) || 'The server refused the changes. Nothing was saved.');
        }
      }).catch(function () {
        window.AccessUI.setBtnLoading(submitBtn, false);
        refreshCount();
        window.AccessToast.error('Not Saved', 'Could not reach the server. Nothing was saved.');
      });
    });
  }

  function renderAll(container, permData, userData, settingsData) {
    const appKeyOrder = permData.app_key_order || [];
    const editableRoles = (permData.roles || []).map(function (r) { return r.name; }).filter(function (r) { return r !== 'developer'; });

    const allowedSet = {};
    (permData.matrix || []).forEach(function (row) {
      allowedSet[row.role + '|' + row.tab_key] = !!Number(row.allowed);
    });

    // Grouped by namespace (db_table:*, app_tab:*, app_section:*, everything
    // else) so the matrix reads as sections rather than one long flat list —
    // the main workflow console's own tab/section gating lives in the exact
    // same table under its own key namespace (see Permission::APP_TAB_KEYS),
    // so it shows up here automatically with no separate UI needed.
    const byGroup = {};
    (permData.matrix || []).forEach(function (row) {
      const g = groupLabel(row.tab_key);
      if (!byGroup[g]) byGroup[g] = {};
      byGroup[g][row.tab_key] = true;
    });


    var Ipm = function(n){return window.AccessIcons?window.AccessIcons.svg(n,18):'';};
    let matrixHtml = '<div class="access-card"><div class="acc-page-head" style="margin-bottom:8px;"><div class="acc-page-title"><div class="acc-page-icon">' + Ipm('shield') + '</div><div><h1>Permission Matrix</h1><p>Developer always has full access (code-level bypass) and is not shown here.</p></div></div></div>' +
      '<div class="acc-filterbar" style="margin:10px 0 12px;"><div class="acc-searchbox">' + (window.AccessIcons?window.AccessIcons.svg('search',18):'') + '<input type="search" class="acc-input" id="acc-perm-search" placeholder="Search permissions…" autocomplete="off"><button type="button" class="acc-clear" data-clear="acc-perm-search" aria-label="Clear search" hidden>' + (window.AccessIcons?window.AccessIcons.svg('x',16):'') + '</button></div><div class="acc-spacer"></div></div>' +
      buildMatrixScopeBar(userData);

    if (matrixScope === 'role') {
      sortGroups(Object.keys(byGroup), appKeyOrder).forEach(function (group) {
        const keys = sortGroupKeys(Object.keys(byGroup[group]), appKeyOrder);
        matrixHtml += '<div class="acc-perm-group" data-group="' + escapeHtml(group) + '">' + groupHeadHtml(group) +
          '<div class="access-table-wrap"><table class="access-table" style="table-layout:fixed;"><colgroup><col style="width:46%;">' + editableRoles.map(function(){return '<col style="width:' + Math.max(10, Math.floor(54/editableRoles.length)) + '%;">';}).join('') + '</colgroup><thead><tr><th>' + (groupNote(group) ? 'Module / tab' : 'Tab') + '</th>' +
          editableRoles.map(function (r) { return '<th>' + escapeHtml(r) + '</th>'; }).join('') +
          '</tr></thead><tbody>';
        keys.forEach(function (key) {
          var _pl = (window.AccessNav&&window.AccessNav.permissionLabel?window.AccessNav.permissionLabel(key):key);
          matrixHtml += '<tr data-perm-key="' + escapeHtml(key) + '" data-perm-label="' + escapeHtml(_pl) + '"><td>' + keyCellHtml(key) + '</td>';
          editableRoles.forEach(function (role) {
            const checked = allowedSet[role + '|' + key] ? 'checked' : '';
            matrixHtml += '<td><label class="acc-switch"><input type="checkbox" role="switch" class="acc-perm-toggle" data-role="' + escapeHtml(role) + '" data-tab="' + escapeHtml(key) + '" ' + checked + ' aria-label="' + escapeHtml(role) + ' access to ' + escapeHtml(key) + '"><span class="track"></span><span class="thumb"></span></label></td>';
          });
          matrixHtml += '</tr>';
        });
        matrixHtml += '</tbody></table></div></div>';
      });
    } else {
      matrixHtml += '<div class="access-card-sub" style="margin-top:4px;">Search, then click a user: their permissions open in a window to tick or untick, and Submit saves them.</div>';
    }
    matrixHtml += '</div>';

    let settingsHtml = '<div class="access-card">' +
      '<div class="access-card-title">Maintenance Mode</div>' +
      '<div class="access-card-sub">When on, only developer can sign in anywhere in the system — everyone else sees the message below at login.</div>' +
      '<div style="display:flex; align-items:center; gap:12px; margin-bottom:14px; font-size:14px; font-weight:600;">' +
        '<label class="acc-switch"><input type="checkbox" role="switch" id="acc-maint-toggle" ' + (settingsData && settingsData.maintenance_mode ? 'checked' : '') + ' aria-label="Enable maintenance mode"><span class="track"></span><span class="thumb"></span></label>' +
        '<span>Enable maintenance mode</span></div>' +
      '<div class="access-modal-field"><label>Message shown to blocked-out users</label>' +
        '<input type="text" id="acc-maint-message" value="' + escapeHtml((settingsData && settingsData.maintenance_message) || '') + '"></div>' +
      '<div class="access-toolbar" style="margin-top:12px;"><button type="button" class="access-btn primary" id="acc-maint-save">Save</button></div>' +
    '</div>';

    // Password Policy (user, 2026-11-18): the admin decides what a new
    // password must meet - none of it by default, so any password is taken -
    // for everyone, or for one specific user (rules of their own, which
    // replace the general ones for that user only); and can require a new
    // password of one user (their row) or of everyone. The card is painted by
    // paintPolicy() below, so switching Everyone / Specific user redraws only it.
    const lim = (settingsData && settingsData.password_limits) || { length_min: 1, length_max: 64, history_max: 10 };
    if (settingsData && !settingsData.password_policy_users) settingsData.password_policy_users = {};
    const ownPolicies = function () { return (settingsData && settingsData.password_policy_users) || {}; };
    const usersCount = (userData.users || []).filter(function (u) { return !(window.ACCESS_USER && Number(window.ACCESS_USER.id) === Number(u.id)); }).length;
    const policyHtml = '<div class="access-card" id="acc-pw-policy"></div>';

    let usersHtml = '<div class="access-card">' +
      '<div class="access-toolbar" style="justify-content:space-between; margin-bottom:6px;">' +
        '<div>' +
          '<div class="access-card-title">Users</div>' +
          '<div class="access-card-sub" style="margin-bottom:0;">Change a role, reset a password, block/unblock, add new users, or use Edit all to change several in one sheet. You cannot change your own role or block yourself.</div>' +
        '</div>' +
        '<div class="access-toolbar">' +
          // Tick users, give them new temporary passwords, send each a PDF (access-pdf.js; user, 2026-11-20).
          (window.AccessCredentials ? '<button type="button" class="access-btn" id="acc-signin-pdfs-btn" title="Tick users and send each their sign-in details as a PDF">Sign-in PDFs</button>' : '') +
          '<button type="button" class="access-btn" id="acc-edit-users-btn">Edit all</button>' +
          '<button type="button" class="access-btn" id="acc-upload-users-btn">Upload Users</button>' +
          '<button type="button" class="access-btn primary" id="acc-add-user-btn">' + (window.AccessIcons?window.AccessIcons.svg('user-plus',16):'') + ' Add user</button>' +
        '</div>' +
      '</div>' +
      '<input type="text" id="acc-users-search" class="access-input" style="max-width:280px; margin-bottom:10px;" placeholder="Search username or full name…" value="' + escapeHtml(usersTableFilter) + '" autocomplete="off">' +
      '<div class="access-table-wrap"><table class="access-table"><thead><tr><th>Username</th><th>Full name</th><th>Role</th><th>Status</th><th>2FA</th><th>Actions</th></tr></thead><tbody>';

    const usersQuery = usersTableFilter.trim().toLowerCase();
    const visibleUsers = (userData.users || []).filter(function (u) {
      if (!usersQuery) return true;
      return u.username.toLowerCase().indexOf(usersQuery) !== -1 || u.fullname.toLowerCase().indexOf(usersQuery) !== -1;
    });

    if (!visibleUsers.length) {
      usersHtml += '<tr><td colspan="6"><div class="access-empty-state" style="padding:14px 4px;">No users match "' + escapeHtml(usersTableFilter) + '".</div></td></tr>';
    }

    visibleUsers.forEach(function (u) {
      const isSelf = window.ACCESS_USER && Number(window.ACCESS_USER.id) === Number(u.id);
      const blocked = u.status === 'blocked';
      usersHtml += '<tr>' +
        '<td>' + escapeHtml(u.username) + '</td>' +
        '<td>' + escapeHtml(u.fullname) + '</td>' +
        '<td>' +
          '<select class="access-input acc-role-select" data-user-id="' + u.id + '" ' + (isSelf ? 'disabled title="You cannot change your own role"' : '') + '>' +
          (userData.roles || []).map(function (r) {
            return '<option value="' + escapeHtml(r) + '" ' + (r === u.role ? 'selected' : '') + '>' + escapeHtml(r) + '</option>';
          }).join('') +
          '</select>' +
        '</td>' +
        '<td>' + (blocked ? '<span class="access-role-badge" style="background:rgba(217,72,63,0.14); color:#A5352C;">blocked</span>' : '<span class="access-role-badge" style="background:rgba(46,143,128,0.14); color:var(--teal);">active</span>') +
          (u.must_change ? ' <span class="access-role-badge" style="background:rgba(201,121,61,0.14); color:#9A5A22;" title="Must choose a new password at their next page or sign-in">new password due</span>' : '') +
          (Number(u.password_window) > 0 ? ' <span class="access-role-badge" style="background:rgba(46,143,128,0.14); color:var(--teal);" title="They can change their password from the lock icon until the time is up">password change open · ' + Math.ceil(Number(u.password_window) / 60) + ' min left</span>' : '') +
          (ownPolicies()[String(u.id)] ? ' <button type="button" class="access-role-badge acc-pol-badge" data-user-id="' + u.id + '" title="Own password rules: ' + escapeHtml(ownPolicies()[String(u.id)].hint) + ' Click to see or change them.">own password rules</button>' : '') + '</td>' +
        '<td>' + twoFactorSwitchHtml(u, isSelf) + '</td>' +
        '<td><div class="access-row-actions">' +
          '<button type="button" class="access-icon-btn acc-edit-user-btn" data-user-id="' + u.id + '" data-fullname="' + escapeHtml(u.fullname) + '" data-username="' + escapeHtml(u.username) + '" title="Edit user">' + (window.AccessIcons?window.AccessIcons.svg('edit',16):'Edit') + '</button>' +
          '<button type="button" class="access-btn acc-reset-pw" data-user-id="' + u.id + '" data-username="' + escapeHtml(u.username) + '" data-fullname="' + escapeHtml(u.fullname || '') + '" data-role="' + escapeHtml(u.role || '') + '">Reset password</button>' +
          '<button type="button" class="access-btn acc-require-pw" data-user-id="' + u.id + '" data-username="' + escapeHtml(u.username) + '" ' +
            (isSelf ? 'disabled title="Change your own password from Account security in the workflow console"'
              : u.must_change ? 'disabled title="Already has to choose a new password"'
              : 'title="Ask for a new password at their next page or sign-in"') + '>Require change</button>' +
          '<button type="button" class="access-btn acc-pw-window" data-user-id="' + u.id + '" data-username="' + escapeHtml(u.username) + '" data-left="' + (Number(u.password_window) || 0) + '" ' +
            (isSelf ? 'disabled title="Change your own password from your account menu"' : 'title="Let them change their password themselves for a set time"') + '>Password window</button>' +
          '<button type="button" class="access-btn acc-sessions-btn" data-user-id="' + u.id + '" data-username="' + escapeHtml(u.username) + '" ' +
            (isSelf ? 'disabled title="Manage your own sessions and 2FA from Account security in the workflow console"' : 'title="Where this user is signed in"') + '>Sessions</button>' +
          '<button type="button" class="access-icon-btn ' + (blocked ? '' : 'danger') + ' acc-block-btn" data-user-id="' + u.id + '" data-username="' + escapeHtml(u.username) + '" data-blocked="' + (blocked ? '1' : '0') + '" ' +
            (isSelf ? 'disabled title="You cannot block your own account"' : ('title="' + (blocked ? 'Unblock user' : 'Block user') + '"')) + '>' +
            (blocked ? '' + (window.AccessIcons?window.AccessIcons.svg('unlock',16):'Unblock') + '' : '' + (window.AccessIcons?window.AccessIcons.svg('ban',16):'Block') + '') +
          '</button>' +
        '</div></td>' +
      '</tr>';
    });
    usersHtml += '</tbody></table></div></div>';

    container.innerHTML = matrixHtml + settingsHtml + policyHtml + usersHtml;

    container.querySelector('#acc-add-user-btn').addEventListener('click', function () {
      const btn = this;
      window.AccessUI.setBtnLoading(btn, true);
      window.AccessUserSheet.add({ onChanged: load }).then(function () {
        window.AccessUI.setBtnLoading(btn, false);
      });
    });
    container.querySelector('#acc-edit-users-btn').addEventListener('click', function () {
      const btn = this;
      window.AccessUI.setBtnLoading(btn, true);
      window.AccessUserSheet.open({ find: usersTableFilter, onChanged: load }).then(function () {
        window.AccessUI.setBtnLoading(btn, false);
      });
    });
    const signinBtn = container.querySelector('#acc-signin-pdfs-btn');
    if (signinBtn) signinBtn.addEventListener('click', function () {
      window.AccessCredentials.pick(userData.users || [], load);
    });
    container.querySelector('#acc-upload-users-btn').addEventListener('click', function () {
      window.AccessUserUpload.open(load);
    });

    // ---- Matrix scope switcher + per-user override wiring ----

    if (window.AccessKit && window.AccessKit.seg) window.AccessKit.seg(container.querySelector('#acc-perm-scope-seg'));
    Array.prototype.forEach.call(container.querySelectorAll('[data-scope]'), function (btn) {
      btn.addEventListener('click', function () {
        var scope = btn.getAttribute('data-scope');
        if (scope === matrixScope) return;
        matrixScope = scope;
        renderAll(container, permData, userData, settingsData);
        var el = container.querySelector('#acc-matrix-user-search');
        if (el) el.focus();
      });
    });
    var permSearch = container.querySelector('#acc-perm-search');
    if (permSearch && window.AccessKit && window.AccessKit.wireSearch) window.AccessKit.wireSearch(container);
    if (permSearch) permSearch.addEventListener('input', function () {
      var q = permSearch.value.trim().toLowerCase();
      var clear = container.querySelector('[data-clear="acc-perm-search"]'); if (clear) clear.hidden = !q;
      Array.prototype.forEach.call(container.querySelectorAll('tr[data-perm-key]'), function (tr) {
        var hay = (tr.dataset.permKey + ' ' + (tr.dataset.permLabel || '')).toLowerCase();
        tr.style.display = !q || hay.indexOf(q) !== -1 ? '' : 'none';
      });
      Array.prototype.forEach.call(container.querySelectorAll('.acc-perm-group'), function (g) {
        var any = false; Array.prototype.forEach.call(g.querySelectorAll('tr[data-perm-key]'), function (tr) { if (tr.style.display !== 'none') any = true; });
        g.style.display = any ? '' : 'none';
      });
    });

    const matrixUserSearch = container.querySelector('#acc-matrix-user-search');
    if (matrixUserSearch) {
      matrixUserSearch.addEventListener('input', function () {
        matrixUsersFilter = matrixUserSearch.value;
        const pos = matrixUserSearch.selectionStart;
        renderAll(container, permData, userData, settingsData);
        const el = container.querySelector('#acc-matrix-user-search');
        if (el) { el.focus(); el.setSelectionRange(pos, pos); }
      });
    }

    Array.prototype.forEach.call(container.querySelectorAll('.acc-matrix-user-pick'), function (btn) {
      btn.addEventListener('click', function () {
        const user = (userData.users || []).find(function (u) { return Number(u.id) === Number(btn.dataset.userId); });
        if (user) openUserPermissions(user, permData);
      });
    });

    const usersSearch = container.querySelector('#acc-users-search');
    if (usersSearch) {
      usersSearch.addEventListener('input', function () {
        usersTableFilter = usersSearch.value;
        const pos = usersSearch.selectionStart;
        renderAll(container, permData, userData, settingsData);
        const el = container.querySelector('#acc-users-search');
        if (el) { el.focus(); el.setSelectionRange(pos, pos); }
      });
    }

    const maintSaveBtn = container.querySelector('#acc-maint-save');
    maintSaveBtn.addEventListener('click', function () {
      const enabled = container.querySelector('#acc-maint-toggle').checked;
      const message = container.querySelector('#acc-maint-message').value.trim();
      window.AccessUI.setBtnLoading(maintSaveBtn, true);
      window.AccessAPI.post('/api/access/settings/update', { maintenance_mode: enabled, maintenance_message: message }).then(function (res) {
        window.AccessUI.setBtnLoading(maintSaveBtn, false);
        if (res && res.success) {
          window.AccessToast.success('Settings Saved', res.message || 'Maintenance mode updated.');
        } else {
          window.AccessToast.error('Save Failed', (res && res.message) || 'Could not update settings.');
        }
      }).catch(function () {
        window.AccessUI.setBtnLoading(maintSaveBtn, false);
        window.AccessToast.error('Save Failed', 'Could not reach the server.');
      });
    });

    // ---- Password Policy ----
    const polCard = container.querySelector('#acc-pw-policy');
    const userById = function (id) { return (userData.users || []).find(function (u) { return Number(u.id) === Number(id); }) || null; };
    const isSelfId = function (id) { return !!(window.ACCESS_USER && Number(window.ACCESS_USER.id) === Number(id)); };
    const polVal = function (id) { const el = container.querySelector('#' + id); return el ? el : { value: '', checked: false }; };
    const readPolicy = function () {
      return {
        min_length: parseInt(polVal('acc-pol-len').value, 10) || 1,
        history: parseInt(polVal('acc-pol-hist').value, 10) || 0,
        lower: polVal('acc-pol-lower').checked, upper: polVal('acc-pol-upper').checked,
        digit: polVal('acc-pol-digit').checked, symbol: polVal('acc-pol-symbol').checked,
        no_username: polVal('acc-pol-user').checked, no_common: polVal('acc-pol-common').checked
      };
    };
    const polSwitch = function (id, on, label) {
      return '<div class="acc-pol-switch"><label class="acc-switch"><input type="checkbox" role="switch" id="' + id + '"' + (on ? ' checked' : '')
        + ' aria-label="' + escapeHtml(label) + '"><span class="track"></span><span class="thumb"></span></label>'
        + '<label for="' + id + '">' + escapeHtml(label) + '</label></div>';
    };
    const polNum = function (id, label, min, max, value, unit) {
      return '<div class="access-modal-field acc-pol-num"><label for="' + id + '">' + label + '</label>'
        + '<div><input type="number" id="' + id + '" min="' + min + '" max="' + max + '" step="1" value="' + value + '"><span>' + unit + '</span></div></div>';
    };
    const formHtml = function (p) {
      return '<div class="acc-pol-nums">'
        + polNum('acc-pol-len', 'Minimum length', lim.length_min, lim.length_max, Number(p.min_length || 1), 'characters (' + lim.length_min + '–' + lim.length_max + ')')
        + polNum('acc-pol-hist', 'Cannot reuse the last', 0, lim.history_max, Number(p.history || 0), 'passwords (0 = may reuse)')
        + '</div>'
        + '<div class="acc-pol-h">Must contain</div><div class="acc-pol-row">'
        + polSwitch('acc-pol-lower', p.lower, 'A lowercase letter') + polSwitch('acc-pol-upper', p.upper, 'An uppercase letter')
        + polSwitch('acc-pol-digit', p.digit, 'A number') + polSwitch('acc-pol-symbol', p.symbol, 'A symbol')
        + '</div><div class="acc-pol-h">Also</div><div class="acc-pol-row">'
        + polSwitch('acc-pol-user', p.no_username, 'Must not contain the username') + polSwitch('acc-pol-common', p.no_common, 'Refuse common passwords')
        + '</div>';
    };

    function paintPolicy() {
      if (!polCard) return;
      const own = ownPolicies();
      const ownIds = Object.keys(own).filter(function (id) { return userById(id); });
      const picked = policyScope === 'user' ? userById(policyUserId) : null;
      const pickedOwn = picked ? own[String(picked.id)] : null;
      const general = (settingsData && settingsData.password_policy) || {};

      let html = '<div class="acc-pol-top"><div class="acc-pol-titles"><div class="access-card-title">Password Policy</div>'
        + '<div class="access-card-sub">' + (policyScope === 'all'
          ? 'What a new password must meet: when a user changes theirs (also as a new user or after a reset), and when you add or edit users. '
            + 'Passwords already set stay as they are until changed. With nothing ticked and a length of 1, any password is accepted.'
          : 'Rules for one user only. They replace the general policy for that user; everyone else keeps the general one.')
        + '</div></div>'
        + '<div class="acc-seg" id="acc-pol-scope" role="group" aria-label="Who the rules are for"><span class="acc-seg-thumb"></span>'
        + '<button type="button" data-pol-scope="all" aria-pressed="' + (policyScope === 'all') + '">Everyone</button>'
        + '<button type="button" data-pol-scope="user" aria-pressed="' + (policyScope === 'user') + '">Specific user</button></div></div>';

      if (policyScope === 'all') {
        if (ownIds.length) {
          html += '<div class="acc-pol-own"><span>' + ownIds.length + ' user' + (ownIds.length === 1 ? ' has' : 's have') + ' rules of their own instead:</span>'
            + ownIds.map(function (id) {
              const u = userById(id);
              return '<button type="button" class="acc-pol-chip" data-user-id="' + escapeHtml(id) + '" title="' + escapeHtml(own[id].hint) + '">' + escapeHtml(u.username) + '</button>';
            }).join('') + '</div>';
        }
        html += formHtml(general)
          + '<div class="acc-pol-see">Users see: <strong id="acc-pol-hint">' + escapeHtml((settingsData && settingsData.password_hint) || 'Any password.') + '</strong></div>'
          + '<div class="acc-pol-acts"><button type="button" class="access-btn primary" id="acc-pol-save">Save policy</button></div>'
          + '<div class="acc-pol-req"><div><div class="access-card-title">Require a password change</div>'
          + '<div class="access-card-sub">The user keeps their password until their next page or sign-in, then must choose a new one (under their policy) before going on. '
          + 'For one user, use <b>Require change</b> on their row below, or under Specific user here; or ask everyone at once (your own account aside).</div></div>'
          + '<button type="button" class="access-btn" id="acc-pol-all"' + (usersCount ? '' : ' disabled') + '>Require from everyone (' + usersCount + ')</button></div>';
      } else {
        html += '<div class="acc-pol-pick"><div class="access-modal-field"><label for="acc-pol-who">User</label>'
          + '<select id="acc-pol-who" class="access-input"><option value="">Choose a user…</option>'
          + (userData.users || []).map(function (u) {
            return '<option value="' + u.id + '"' + (picked && Number(picked.id) === Number(u.id) ? ' selected' : '') + '>'
              + escapeHtml(u.username + (u.fullname ? ' — ' + u.fullname : '') + ' · ' + u.role + (own[String(u.id)] ? ' · own rules' : '') + (isSelfId(u.id) ? ' (you)' : ''))
              + '</option>';
          }).join('') + '</select></div>';
        if (picked) {
          html += '<div class="acc-pol-state' + (pickedOwn ? ' is-own' : '') + '">' + (pickedOwn
            ? '<b>' + escapeHtml(picked.username) + '</b> has rules of their own. The general policy does not apply to them.'
            : '<b>' + escapeHtml(picked.username) + '</b> follows the general policy (shown below). Save to give them rules of their own.')
            + '</div>';
        }
        html += '</div>';
        if (!picked) {
          html += '<div class="acc-pol-empty">Choose a user to give them password rules of their own'
            + (ownIds.length ? ', or pick one who has some: ' + ownIds.map(function (id) {
              return '<button type="button" class="acc-pol-chip" data-user-id="' + escapeHtml(id) + '">' + escapeHtml(userById(id).username) + '</button>';
            }).join('') : '.') + '</div>';
        } else {
          const canRequire = !isSelfId(picked.id) && !picked.must_change;
          html += formHtml(pickedOwn ? pickedOwn.rules : general)
            + '<div class="acc-pol-see">' + escapeHtml(picked.username) + ' sees: <strong id="acc-pol-hint">'
            + escapeHtml(policyHint(pickedOwn ? pickedOwn.rules : general, lim)) + '</strong></div>'
            + '<div class="acc-pol-acts"><button type="button" class="access-btn primary" id="acc-pol-save-user">Save for ' + escapeHtml(picked.username) + '</button>'
            + (pickedOwn ? '<button type="button" class="access-btn" id="acc-pol-clear-user">Use the general policy</button>' : '')
            + '<span class="acc-pol-gap"></span>'
            + '<button type="button" class="access-btn" id="acc-pol-require-user"' + (canRequire ? '' : ' disabled')
            + ' title="' + (isSelfId(picked.id) ? 'Change your own password from Account security in the workflow console'
              : picked.must_change ? 'Already has to choose a new password' : 'Ask for a new password, under these rules, at their next page or sign-in') + '">'
            + (picked.must_change ? 'New password already due' : 'Require a new password') + '</button></div>';
        }
      }
      polCard.innerHTML = html;
      wirePolicy();
    }

    function showPolicyHint() {
      const el = container.querySelector('#acc-pol-hint');
      if (el) el.textContent = policyHint(readPolicy(), lim);
    }
    if (polCard) {
      polCard.addEventListener('input', function (e) { if (e.target.id !== 'acc-pol-who') showPolicyHint(); });
      polCard.addEventListener('change', function (e) { if (e.target.id !== 'acc-pol-who') showPolicyHint(); });
    }
    function showUserPolicy(id) {
      policyScope = 'user';
      policyUserId = Number(id) || 0;
      paintPolicy();
      if (polCard && polCard.scrollIntoView) polCard.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    function wirePolicy() {
      const seg = polCard.querySelector('#acc-pol-scope');
      if (seg && window.AccessKit && window.AccessKit.seg) window.AccessKit.seg(seg);
      Array.prototype.forEach.call(polCard.querySelectorAll('[data-pol-scope]'), function (b) {
        b.addEventListener('click', function () {
          const scope = b.getAttribute('data-pol-scope');
          if (scope === policyScope) return;
          policyScope = scope;
          paintPolicy();
          const who = polCard.querySelector('#acc-pol-who');
          if (who && !who.value) who.focus();
        });
      });
      Array.prototype.forEach.call(polCard.querySelectorAll('.acc-pol-chip'), function (b) {
        b.addEventListener('click', function () { showUserPolicy(b.dataset.userId); });
      });
      const who = polCard.querySelector('#acc-pol-who');
      if (who) who.addEventListener('change', function () {
        policyUserId = Number(who.value) || 0;
        paintPolicy();
        const again = polCard.querySelector('#acc-pol-who');
        if (again) again.focus();
      });

      const saveBtn = polCard.querySelector('#acc-pol-save');
      if (saveBtn) saveBtn.addEventListener('click', function () {
        window.AccessUI.setBtnLoading(saveBtn, true);
        window.AccessAPI.post('/api/access/settings/password-policy', { rules: readPolicy() }).then(function (res) {
          window.AccessUI.setBtnLoading(saveBtn, false);
          if (res && res.success) {
            // What the server keeps (a length out of range comes back within it).
            if (settingsData) { settingsData.password_policy = res.password_policy || {}; settingsData.password_hint = res.password_hint; }
            paintPolicy();
            window.AccessToast.success('Password Policy Saved', res.message || 'Saved.');
          } else {
            window.AccessToast.error('Save Failed', (res && res.message) || 'Could not save the password policy.');
          }
        }).catch(function () {
          window.AccessUI.setBtnLoading(saveBtn, false);
          window.AccessToast.error('Save Failed', 'Could not reach the server.');
        });
      });

      // One user's own rules: saved, or cleared back to the general policy.
      // The users table shows the "own password rules" badge, so all of it is redrawn.
      const sendUser = function (btn, body, okTitle) {
        const u = userById(policyUserId);
        if (!u) return;
        window.AccessUI.setBtnLoading(btn, true);
        window.AccessAPI.post('/api/access/settings/password-policy', Object.assign({ user_id: u.id }, body)).then(function (res) {
          window.AccessUI.setBtnLoading(btn, false);
          if (res && res.success) {
            const own = ownPolicies();
            if (res.own) own[String(u.id)] = { rules: res.own, hint: res.password_hint };
            else delete own[String(u.id)];
            renderAll(container, permData, userData, settingsData);
            window.AccessToast.success(okTitle, res.message || 'Saved.');
          } else {
            window.AccessToast.error('Not Saved', (res && res.message) || 'Could not save the password rules.');
          }
        }).catch(function () {
          window.AccessUI.setBtnLoading(btn, false);
          window.AccessToast.error('Not Saved', 'Could not reach the server.');
        });
      };
      const saveUserBtn = polCard.querySelector('#acc-pol-save-user');
      if (saveUserBtn) saveUserBtn.addEventListener('click', function () { sendUser(saveUserBtn, { rules: readPolicy() }, 'Password Rules Saved'); });
      const clearUserBtn = polCard.querySelector('#acc-pol-clear-user');
      if (clearUserBtn) clearUserBtn.addEventListener('click', function () { sendUser(clearUserBtn, { clear: true }, 'General Policy Again'); });
      const requireUserBtn = polCard.querySelector('#acc-pol-require-user');
      if (requireUserBtn) requireUserBtn.addEventListener('click', function () {
        const u = userById(policyUserId);
        if (u) requireOne(u.id, u.username);
      });

      const allBtn = polCard.querySelector('#acc-pol-all');
      if (allBtn) allBtn.addEventListener('click', function () {
        window.AccessModal.confirm({
          title: 'Require a new password from everyone?',
          message: 'All <b>' + usersCount + '</b> other account' + (usersCount === 1 ? '' : 's') + ' must choose a new password at their next page or sign-in, '
            + 'under their password policy, before going on. Their passwords work until then. Yours is not included.',
          confirmLabel: 'Require from everyone',
          cancelLabel: 'Cancel',
          danger: true
        }).then(function (ok) {
          if (!ok) return;
          window.AccessUI.setBtnLoading(allBtn, true);
          window.AccessAPI.post('/api/access/permissions/require-password-change', { all: true }).then(function (res) {
            window.AccessUI.setBtnLoading(allBtn, false);
            if (res && res.success) { window.AccessToast.success('Password Change Required', res.message || 'Done.'); load(); }
            else window.AccessToast.error('Failed', (res && res.message) || 'Could not require a password change.');
          }).catch(function () {
            window.AccessUI.setBtnLoading(allBtn, false);
            window.AccessToast.error('Failed', 'Could not reach the server.');
          });
        });
      });
    }

    function requireOne(userId, name) {
      window.AccessModal.confirm({
        title: 'Require a new password?',
        message: '<b>' + window.AccessModal.esc(name) + '</b> keeps their password until their next page or sign-in, then must choose a new one '
          + '(under their password policy) before going on.',
        confirmLabel: 'Require change',
        cancelLabel: 'Cancel'
      }).then(function (ok) {
        if (!ok) return;
        window.AccessAPI.post('/api/access/permissions/require-password-change', { user_id: userId }).then(function (res) {
          if (res && res.success) { window.AccessToast.success('Password Change Required', res.message || 'Done.'); load(); }
          else window.AccessToast.error('Failed', (res && res.message) || 'Could not require a password change.');
        }).catch(function () {
          window.AccessToast.error('Failed', 'Could not reach the server.');
        });
      });
    }

    paintPolicy();
    Array.prototype.forEach.call(container.querySelectorAll('.acc-require-pw'), function (btn) {
      btn.addEventListener('click', function () { requireOne(btn.dataset.userId, btn.dataset.username); });
    });
    Array.prototype.forEach.call(container.querySelectorAll('.acc-pol-badge'), function (btn) {
      btn.addEventListener('click', function () { showUserPolicy(btn.dataset.userId); });
    });

    Array.prototype.forEach.call(container.querySelectorAll('.acc-2fa-toggle'), function (cb) {
      cb.addEventListener('change', function () {
        const on = cb.checked;
        const username = cb.dataset.username;
        const enrolled = cb.dataset.enrolled === '1';
        window.AccessModal.confirm({
          title: on ? 'Switch 2FA on for ' + window.AccessModal.esc(username) + '?' : 'Switch 2FA off for ' + window.AccessModal.esc(username) + '?',
          message: on
            ? (enrolled
                ? 'They already use two-factor authentication. This locks it on — they will not be able to switch it off themselves.'
                : 'Next time they load a page they are taken to the setup screen to scan a code with their phone, and cannot continue without it.')
            : (enrolled
                ? 'Removes their two-factor authentication (authenticator and recovery codes) and <b>signs them out everywhere</b>. '
                  + 'Use this for a lost phone — confirm who is asking first. They can switch it back on themselves.'
                : 'They will no longer be asked to set it up.'),
          confirmLabel: on ? 'Switch on' : 'Switch off',
          danger: !on && enrolled
        }).then(function (ok) {
          if (!ok) { cb.checked = !on; return; }
          cb.disabled = true;
          window.AccessAPI.post('/api/access/permissions/set-2fa', { user_id: cb.dataset.userId, enabled: on }).then(function (res) {
            if (res && res.success) {
              window.AccessToast.success(on ? '2FA On' : '2FA Off', res.message || 'Done.');
            } else {
              window.AccessToast.error('Not Changed', (res && res.message) || 'The server refused.');
            }
            load();
          }).catch(function () {
            window.AccessToast.error('Not Changed', 'Could not reach the server.');
            load();
          });
        });
      });
    });

    Array.prototype.forEach.call(container.querySelectorAll('.acc-sessions-btn'), function (btn) {
      btn.addEventListener('click', function () {
        openUserSessionsModal(btn.dataset.userId, btn.dataset.username);
      });
    });

    Array.prototype.forEach.call(container.querySelectorAll('.acc-block-btn'), function (btn) {
      btn.addEventListener('click', function () {
        confirmToggleBlock(btn.dataset.userId, btn.dataset.username, btn.dataset.blocked === '1', load);
      });
    });

    Array.prototype.forEach.call(container.querySelectorAll('.acc-perm-toggle'), function (cb) {
      cb.addEventListener('change', function () {
        const role = cb.dataset.role, tabKey = cb.dataset.tab, allowed = cb.checked;
        cb.disabled = true;
        window.AccessAPI.post('/api/access/permissions/update', { role: role, tab_key: tabKey, allowed: allowed }).then(function (res) {
          cb.disabled = false;
          if (res && res.success) {
            window.AccessToast.success('Permission Updated', role + ' ' + (allowed ? 'granted' : 'revoked') + ' access to ' + tabKey + '.');
          } else {
            cb.checked = !allowed;
            window.AccessToast.error('Update Failed', (res && res.message) || 'Could not update permission.');
          }
        }).catch(function () {
          cb.disabled = false;
          cb.checked = !allowed;
          window.AccessToast.error('Update Failed', 'Could not reach the server.');
        });
      });
    });

    Array.prototype.forEach.call(container.querySelectorAll('.acc-role-select'), function (sel) {
      let original = sel.value;
      sel.addEventListener('change', function () {
        const userId = sel.dataset.userId, newRole = sel.value;
        sel.disabled = true;
        window.AccessAPI.post('/api/access/permissions/set-role', { user_id: userId, role: newRole }).then(function (res) {
          sel.disabled = false;
          if (res && res.success) {
            original = newRole;
            window.AccessToast.success('Role Changed', res.message || 'Role updated.');
          } else {
            sel.value = original;
            window.AccessToast.error('Role Change Failed', (res && res.message) || 'Could not change role.');
          }
        }).catch(function () {
          sel.disabled = false;
          sel.value = original;
          window.AccessToast.error('Role Change Failed', 'Could not reach the server.');
        });
      });
    });

    Array.prototype.forEach.call(container.querySelectorAll('.acc-reset-pw'), function (btn) {
      btn.addEventListener('click', function () {
        // Reloaded after: the row shows "new password due".
        confirmResetPassword(btn.dataset.userId, btn.dataset.username, load, { fullname: btn.dataset.fullname || '', role: btn.dataset.role || '' });
      });
    });

    Array.prototype.forEach.call(container.querySelectorAll('.acc-pw-window'), function (btn) {
      btn.addEventListener('click', function () {
        openPasswordWindowModal({ id: btn.dataset.userId, username: btn.dataset.username, left: Number(btn.dataset.left) || 0 });
      });
    });

    Array.prototype.forEach.call(container.querySelectorAll('.acc-edit-user-btn'), function (btn) {
      btn.addEventListener('click', function () {
        openEditUserModal({
          id: btn.dataset.userId,
          fullname: btn.dataset.fullname,
          username: btn.dataset.username
        });
      });
    });
  }

  // Password window (user, 2026-12-03): Reset Password opened for one user
  // for so many minutes - shown on their console at once, with a
  // notification; it closes when the time is up or once they have changed it.
  function openPasswordWindowModal(user) {
    const esc = window.AccessModal.esc;
    const open = user.left > 0;
    window.AccessModal.open({
      title: 'Password window',
      sub: 'Let <b>' + esc(user.username) + '</b> change their own password from the lock icon in the workflow console, for a set time. '
        + 'It closes when the time is up, or as soon as they have changed it.',
      bodyHtml:
        (open ? '<div class="access-card-sub" style="margin:0 0 10px; color:var(--teal); font-weight:600;">Open now: about ' + Math.ceil(user.left / 60) + ' minute' + (Math.ceil(user.left / 60) === 1 ? '' : 's') + ' left. Opening it again starts the time afresh.</div>' : '') +
        '<div class="access-modal-field"><label>For how long</label>' +
          '<select id="acc-pww-min" class="access-input">' +
            [15, 30, 40, 60, 90, 120].map(function (m) { return '<option value="' + m + '"' + (m === 30 ? ' selected' : '') + '>' + m + ' minutes</option>'; }).join('') +
            '<option value="custom">Other…</option>' +
          '</select></div>' +
        '<div class="access-modal-field" id="acc-pww-custom-wrap" hidden><label>Minutes (5 to 240)</label>' +
          '<input type="number" id="acc-pww-custom" class="access-input" min="5" max="240" step="1" value="45"></div>',
      actionsHtml:
        (open ? '<button type="button" class="access-btn danger" data-act="close-window">Close it now</button>' : '') +
        '<button type="button" class="access-btn" data-act="cancel">Cancel</button>' +
        '<button type="button" class="access-btn primary" data-act="open">' + (open ? 'Open again' : 'Open') + '</button>',
      onMount: function (el, close) {
        const sel = el.querySelector('#acc-pww-min');
        const customWrap = el.querySelector('#acc-pww-custom-wrap');
        const custom = el.querySelector('#acc-pww-custom');
        sel.addEventListener('change', function () { customWrap.hidden = sel.value !== 'custom'; if (!customWrap.hidden) custom.focus(); });
        el.querySelector('[data-act="cancel"]').addEventListener('click', close);
        const send = function (btn, body, title) {
          window.AccessUI.setBtnLoading(btn, true);
          window.AccessAPI.post('/api/access/permissions/password-window', Object.assign({ user_id: user.id }, body)).then(function (res) {
            window.AccessUI.setBtnLoading(btn, false);
            if (res && res.success) { window.AccessToast.success(title, res.message || 'Done.'); close(); load(); }
            else window.AccessToast.error('Not Done', (res && res.message) || 'Could not change the password window.');
          }).catch(function () {
            window.AccessUI.setBtnLoading(btn, false);
            window.AccessToast.error('Not Done', 'Could not reach the server.');
          });
        };
        const openBtn = el.querySelector('[data-act="open"]');
        openBtn.addEventListener('click', function () {
          const minutes = sel.value === 'custom' ? Math.round(Number(custom.value)) : Number(sel.value);
          if (!(minutes >= 5 && minutes <= 240)) {
            window.AccessToast.warning('Minutes', 'Choose between 5 and 240 minutes.');
            return;
          }
          send(openBtn, { minutes: minutes }, 'Password Window Open');
        });
        const closeBtn = el.querySelector('[data-act="close-window"]');
        if (closeBtn) closeBtn.addEventListener('click', function () { send(closeBtn, { close: true }, 'Password Window Closed'); });
      }
    });
  }

  function openEditUserModal(user) {
    window.AccessModal.open({
      title: 'Edit User',
      sub: 'Updates ' + window.AccessModal.esc(user.username) + '’s full name and username. Role, password and status are changed from their own controls.',
      bodyHtml:
        '<div class="access-modal-field"><label>Full name</label><input type="text" id="acc-eu-fullname" value="' + escapeHtml(user.fullname) + '" autocomplete="off"></div>' +
        '<div class="access-modal-field"><label>Username</label><input type="text" id="acc-eu-username" value="' + escapeHtml(user.username) + '" autocomplete="off"></div>',
      actionsHtml:
        '<button type="button" class="access-btn" data-act="cancel">Cancel</button>' +
        '<button type="button" class="access-btn primary" data-act="save">Save changes</button>',
      onMount: function (el, close) {
        const saveBtn = el.querySelector('[data-act="save"]');
        el.querySelector('[data-act="cancel"]').addEventListener('click', close);
        saveBtn.addEventListener('click', function () {
          const fullname = el.querySelector('#acc-eu-fullname').value.trim();
          const username = el.querySelector('#acc-eu-username').value.trim();

          if (!fullname || !username) {
            window.AccessToast.warning('Missing Fields', 'Full name and username are both required.');
            return;
          }

          window.AccessUI.setBtnLoading(saveBtn, true);
          window.AccessAPI.post('/api/access/permissions/update-user', {
            user_id: user.id, fullname: fullname, username: username
          }).then(function (res) {
            window.AccessUI.setBtnLoading(saveBtn, false);
            if (res && res.success) {
              window.AccessToast.success('User Updated', res.message || 'Saved.');
              close();
              load();
            } else {
              window.AccessToast.error('Update Failed', (res && res.message) || 'Could not update user.');
            }
          }).catch(function () {
            window.AccessUI.setBtnLoading(saveBtn, false);
            window.AccessToast.error('Update Failed', 'Could not reach the server.');
          });
        });
      }
    });
  }

  function twoFactorSwitchHtml(u, isSelf) {
    const enrolled = Number(u.totp_enabled) === 1;
    const required = Number(u.totp_required) === 1;
    const on = enrolled || required;
    const note = enrolled ? (required ? 'On · locked' : 'On') : (required ? 'On · setup pending' : 'Off');
    return '<label class="acc-switch"' + (isSelf ? ' title="Manage your own 2FA from Account security in the workflow console"' : '') + '>' +
      '<input type="checkbox" role="switch" class="acc-2fa-toggle" data-user-id="' + u.id + '"' +
        ' data-username="' + escapeHtml(u.username) + '" data-enrolled="' + (enrolled ? '1' : '0') + '"' +
        (on ? ' checked' : '') + (isSelf ? ' disabled' : '') + '>' +
      '<span class="acc-switch-track" aria-hidden="true"></span>' +
      '<span class="acc-switch-text">' + escapeHtml(note) + '</span>' +
    '</label>';
  }

  // "Chrome on Windows" out of a user-agent — enough to tell devices apart.
  function deviceSummary(ua) {
    ua = String(ua || '');
    if (!ua) return 'Unknown device';
    var browser = /Edg\//.test(ua) ? 'Edge' : /OPR\/|Opera/.test(ua) ? 'Opera' : /Firefox\//.test(ua) ? 'Firefox'
      : /Chrome\//.test(ua) ? 'Chrome' : /Safari\//.test(ua) ? 'Safari' : 'Browser';
    var os = /Windows/.test(ua) ? 'Windows' : /Android/.test(ua) ? 'Android' : /iPhone|iPad|iPod/.test(ua) ? 'iOS'
      : /Mac OS X|Macintosh/.test(ua) ? 'macOS' : /Linux/.test(ua) ? 'Linux' : 'unknown device';
    return browser + ' on ' + os;
  }

  // One user's signed-in devices: end one or end all. (2FA is the switch on
  // their row in the users table.) Both are alerted server-side.
  function openUserSessionsModal(userId, username) {
    window.AccessModal.open({
      title: 'Sessions — ' + window.AccessModal.esc(username),
      sub: 'Where this account is signed in right now.',
      bodyHtml: '<div id="acc-us-list"><div class="access-empty-state">Loading…</div></div>',
      actionsHtml:
        '<button type="button" class="access-btn danger" data-act="all">Sign out everywhere</button>' +
        '<button type="button" class="access-btn primary" data-act="close">Close</button>',
      onMount: function (el, close) {
        var list = el.querySelector('#acc-us-list');
        el.querySelector('[data-act="close"]').addEventListener('click', close);

        function post(path, body, okTitle) {
          return window.AccessAPI.post(path, body).then(function (res) {
            if (res && res.success) window.AccessToast.success(okTitle, res.message || 'Done.');
            else window.AccessToast.error('Failed', (res && res.message) || 'The server refused.');
            return res;
          }).catch(function () {
            window.AccessToast.error('Failed', 'Could not reach the server.');
          });
        }

        function load() {
          window.AccessAPI.get('/api/access/permissions/user-sessions', { user_id: userId }).then(function (res) {
            if (!res || !res.success) {
              list.innerHTML = '<div class="access-empty-state">' + escapeHtml((res && res.message) || 'Could not load sessions.') + '</div>';
              return;
            }

            var rows = res.sessions || [];
            if (!rows.length) {
              list.innerHTML = '<div class="access-empty-state">Not signed in anywhere right now.</div>';
              return;
            }
            list.innerHTML = '<div class="access-table-wrap"><table class="access-table"><thead><tr>' +
              '<th>Device</th><th>Console</th><th>Address</th><th>Signed in</th><th>Last active</th><th></th></tr></thead><tbody>' +
              rows.map(function (r) {
                return '<tr><td>' + escapeHtml(deviceSummary(r.user_agent)) + '</td>' +
                  '<td>' + (r.door === 'access' ? 'Admin' : 'Workflow') + '</td>' +
                  '<td>' + escapeHtml(r.ip_address || '—') + '</td>' +
                  '<td>' + escapeHtml(r.created_at || '') + '</td>' +
                  '<td>' + escapeHtml(r.last_seen_at || '') + '</td>' +
                  '<td><button type="button" class="access-btn acc-us-one" data-id="' + escapeHtml(r.id) + '">Sign out</button></td></tr>';
              }).join('') + '</tbody></table></div>';

            Array.prototype.forEach.call(list.querySelectorAll('.acc-us-one'), function (b) {
              b.addEventListener('click', function () {
                b.disabled = true;
                post('/api/access/permissions/revoke-sessions', { user_id: userId, session_id: Number(b.dataset.id) }, 'Signed Out').then(load);
              });
            });
          }).catch(function () {
            list.innerHTML = '<div class="access-empty-state">Could not reach the server.</div>';
          });
        }

        el.querySelector('[data-act="all"]').addEventListener('click', function () {
          post('/api/access/permissions/revoke-sessions', { user_id: userId }, 'Signed Out').then(load);
        });

        load();
      }
    });
  }


  // Shared with the 5_priv_users table view (access-tables.js), which offers
  // the same block/unblock and reset-password actions per row.
  function confirmToggleBlock(userId, username, blocked, onDone) {
    window.AccessModal.confirm({
      title: blocked ? 'Unblock user?' : 'Block user?',
      message: blocked
        ? 'Restores <b>' + window.AccessModal.esc(username) + '</b>’s ability to sign in.'
        : 'Prevents <b>' + window.AccessModal.esc(username) + '</b> from signing in anywhere in the system until unblocked. Every session they have is signed out now.',
      confirmLabel: blocked ? 'Unblock' : 'Block',
      danger: !blocked
    }).then(function (ok) {
      if (!ok) return;
      window.AccessAPI.post('/api/access/permissions/set-user-status', { user_id: userId, status: blocked ? 'active' : 'blocked' }).then(function (res) {
        if (res && res.success) {
          window.AccessToast.success(blocked ? 'User Unblocked' : 'User Blocked', res.message || 'Done.');
          if (onDone) onDone();
        } else {
          window.AccessToast.error('Failed', (res && res.message) || 'Could not update user status.');
        }
      }).catch(function () {
        window.AccessToast.error('Failed', 'Could not reach the server.');
      });
    });
  }

  // who: { fullname, role } for the sign-in PDF the new password is offered as.
  function confirmResetPassword(userId, username, onDone, who) {
    window.AccessModal.confirm({
      title: 'Reset password?',
      message: 'Generates a new temporary password for <b>' + window.AccessModal.esc(username) + '</b>, replacing their current one immediately. '
        + 'Every session they have is signed out, and they must choose a new password at next sign-in.',
      confirmLabel: 'Reset Password'
    }).then(function (ok) {
      if (!ok) return;
      window.AccessAPI.post('/api/access/permissions/reset-password', { user_id: userId }).then(function (res) {
        if (res && res.success) {
          // Shown once, with its sign-in PDF to send (user, 2026-11-20); the plain password table if access-pdf.js is missing.
          if (window.AccessCredentials) {
            window.AccessCredentials.show([{ fullname: (who && who.fullname) || '', username: username, role: (who && who.role) || '', password: res.temp_password }], { kind: 'reset' });
          } else {
            showTempPasswordModal(username, res.temp_password);
          }
          if (onDone) onDone();
        } else {
          window.AccessToast.error('Reset Failed', (res && res.message) || 'Could not reset password.');
        }
      }).catch(function () {
        window.AccessToast.error('Reset Failed', 'Could not reach the server.');
      });
    });
  }

  function showTempPasswordModal(username, tempPassword) {
    window.AccessModal.open({
      title: 'Password Reset',
      sub: window.AccessModal.esc(username) + '’s new temporary password — shown once.',
      bodyHtml:
        '<div class="access-modal-field">' +
          '<label>Temporary password</label>' +
          '<input type="text" id="acc-temp-pw" readonly value="' + window.AccessModal.esc(tempPassword) + '" style="font-family:monospace; font-weight:700;">' +
        '</div>' +
        '<div class="access-modal-sub">Copy this now — it will not be shown again. Share it with ' + window.AccessModal.esc(username) + ' through a secure channel.</div>',
      actionsHtml:
        '<button type="button" class="access-btn" data-act="copy">Copy</button>' +
        '<button type="button" class="access-btn primary" data-act="done">Done</button>',
      onMount: function (el, close) {
        el.querySelector('[data-act="done"]').addEventListener('click', close);
        el.querySelector('[data-act="copy"]').addEventListener('click', function () {
          const input = el.querySelector('#acc-temp-pw');
          input.select();
          const done = function () { window.AccessToast.success('Copied', 'Temporary password copied to clipboard.', 2500); };
          if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(tempPassword).then(done).catch(function () { document.execCommand('copy'); done(); });
          } else {
            document.execCommand('copy');
            done();
          }
        });
      }
    });
  }

  // The words users read under a new-password box, as PasswordPolicy::hint()
  // builds them - shown while the admin changes the policy, before Save.
  function policyHint(p, lim) {
    const len = Math.max(lim.length_min, Math.min(lim.length_max, p.min_length || 1));
    const hist = Math.max(0, Math.min(lim.history_max, p.history || 0));
    const kinds = [];
    if (p.lower) kinds.push('a lowercase letter');
    if (p.upper) kinds.push('an uppercase letter');
    if (p.digit) kinds.push('a number');
    if (p.symbol) kinds.push('a symbol');
    const list = kinds.length < 2 ? (kinds[0] || '') : kinds.slice(0, -1).join(', ') + ' and ' + kinds[kinds.length - 1];
    const parts = [];
    if (len > 1) parts.push('At least ' + len + ' characters');
    if (kinds.length) parts.push((parts.length ? 'with ' : 'With ') + list);
    let text = parts.length ? parts.join(', ') + '.' : 'Any password.';
    if (p.no_username) text += ' Must not contain your username.';
    if (p.no_common) text += ' Not a common password.';
    if (hist > 0) text += ' Not one of your last ' + hist + ' password' + (hist === 1 ? '' : 's') + '.';
    return text;
  }

  function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  window.AccessPermissions = {
    render: render, refresh: load,
    confirmToggleBlock: confirmToggleBlock, confirmResetPassword: confirmResetPassword
  };
})();
