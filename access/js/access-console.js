/* Admin console SPA shell (redesigned): boots via /api/access/boot and
 * renders only the tabs the server already filtered by permission. The
 * sidebar is grouped with icons (access-nav.js), the command palette (Ctrl/⌘K)
 * jumps to any tab, page changes use the View Transitions API when supported,
 * and the top bar exposes theme (Light / Dark / System), Reduce effects,
 * refresh and the account menu. SSE, CSRF, permission filtering and every API
 * contract are unchanged.
 */
(function () {
  'use strict';

  var tabbarEl = document.getElementById('access-tabbar');
  var contentEl = document.getElementById('access-content');
  var crumbEl = document.getElementById('access-breadcrumb');
  var I = function (n, s, l) { return window.AccessIcons ? window.AccessIcons.svg(n, s, l) : ''; };
  var Nav = window.AccessNav || { GROUPS: [], describe: function (t) { return { label: t.label || t.key, group: 'other', groupLabel: 'Other', icon: 'table', desc: '', raw: '' }; } };
  var Kit = window.AccessKit || { menu: function () {}, esc: function (s) { return String(s == null ? '' : s); } };
  function esc(s) { return Kit.esc ? Kit.esc(s) : String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function reducedMotion() {
    return document.documentElement.classList.contains('fx-reduced') ||
      (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  }

  var state = { tabs: [], activeKey: null, panes: {}, byKey: {} };
  var nav = { listEl: null, indicator: null, searchInput: null };

  // ---- icons in the PHP-rendered shell (before the sprite mounted) ----
  function hydrateIcons(root) {
    Array.prototype.forEach.call((root || document).querySelectorAll('.acc-ic-slot[data-ic]'), function (el) {
      el.outerHTML = I(el.getAttribute('data-ic'), el.getAttribute('data-size') || 20);
    });
  }

  // ---- sidebar --------------------------------------------------------
  function renderTabbar() {
    tabbarEl.innerHTML = '';
    if (!state.tabs.length) {
      tabbarEl.innerHTML = '<div class="acc-nav"><div class="access-tab-empty">No sections are available for your role yet.</div></div>';
      return;
    }

    var navEl = document.createElement('div');
    navEl.className = 'acc-nav';
    nav.listEl = navEl;
    nav.indicator = document.createElement('div');
    nav.indicator.className = 'acc-nav-indicator';
    nav.indicator.style.opacity = '0';
    navEl.appendChild(nav.indicator);

    // group the permitted tabs in the configured order
    var buckets = {};
    state.tabs.forEach(function (tab) {
      tab._d = Nav.describe(tab);
      (buckets[tab._d.group] || (buckets[tab._d.group] = [])).push(tab);
    });
    Nav.GROUPS.forEach(function (g) {
      var list = buckets[g.id];
      if (!list || !list.length) return;
      var group = document.createElement('div');
      group.className = 'acc-nav-group';
      group.innerHTML = '<div class="acc-nav-group-label">' + esc(g.label) + '</div>';
      list.forEach(function (tab) { group.appendChild(navButton(tab)); });
      navEl.appendChild(group);
    });
    Object.keys(buckets).forEach(function (g) { // anything the config didn't know
      if (Nav.GROUPS.some(function (x) { return x.id === g; })) return;
      var group = document.createElement('div');
      group.className = 'acc-nav-group';
      group.innerHTML = '<div class="acc-nav-group-label">Other tables</div>';
      buckets[g].forEach(function (tab) { group.appendChild(navButton(tab)); });
      navEl.appendChild(group);
    });

    // Search the menu (user, 2026-12-09): at the top, filters as you type
    // on each item's name, table name and group; Enter opens the first
    // match, Esc clears. "/" or Ctrl+K from anywhere puts the cursor here.
    var search = document.createElement('div');
    search.className = 'acc-nav-search';
    search.innerHTML = '<label class="acc-nav-search-box" data-tip="Search the menu (/ or Ctrl+K)" data-tip-side="right">' + I('search', 18) +
      '<input type="search" id="access-nav-q" placeholder="Search menu…" autocomplete="off" spellcheck="false" aria-label="Search the menu" aria-controls="access-tabbar">' +
      '<button type="button" class="acc-nav-search-clear" aria-label="Clear the search" hidden>&#10005;</button></label>' +
      '<div class="acc-nav-noresult" hidden>No menu matches.</div>';
    tabbarEl.appendChild(search);
    tabbarEl.appendChild(navEl);
    wireNavSearch(search, navEl);
    var foot = document.createElement('div');
    foot.className = 'acc-nav-foot';
    foot.innerHTML = '<button type="button" class="acc-nav-item" id="access-nav-collapse" data-tip="Collapse sidebar" data-tip-side="right">' +
      I('panel-left', 20) + '<span class="acc-nav-text"><span class="acc-nav-label">Collapse</span></span></button>';
    tabbarEl.appendChild(foot);
    updateCollapseLabel();
    foot.querySelector('#access-nav-collapse').addEventListener('click', toggleCollapse);
    positionIndicator(state.activeKey, false);
  }

  function wireNavSearch(box, navEl) {
    var input = box.querySelector('input');
    var clear = box.querySelector('.acc-nav-search-clear');
    var none = box.querySelector('.acc-nav-noresult');
    function apply() {
      var words = input.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
      var shown = 0;
      Array.prototype.forEach.call(navEl.querySelectorAll('.acc-nav-group'), function (g) {
        var inGroup = 0;
        Array.prototype.forEach.call(g.querySelectorAll('.acc-nav-item[data-key]'), function (b) {
          var hit = words.every(function (w) { return b.dataset.search.indexOf(w) !== -1; });
          b.style.display = hit ? '' : 'none';
          if (hit) inGroup++;
        });
        g.style.display = inGroup ? '' : 'none';
        shown += inGroup;
      });
      clear.hidden = !input.value;
      none.hidden = shown > 0;
      state.navQuery = input.value;
      positionIndicator(state.activeKey, false);
    }
    input.addEventListener('input', apply);
    input.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { input.value = ''; apply(); input.blur(); }
      else if (e.key === 'Enter') {
        var first = Array.prototype.find.call(navEl.querySelectorAll('.acc-nav-item[data-key]'), function (b) { return b.style.display !== 'none'; });
        if (first) { e.preventDefault(); first.click(); input.value = ''; apply(); }
      } else if (e.key === 'ArrowDown') {
        var next = Array.prototype.find.call(navEl.querySelectorAll('.acc-nav-item[data-key]'), function (b) { return b.style.display !== 'none'; });
        if (next) { e.preventDefault(); next.focus(); }
      }
    });
    clear.addEventListener('click', function () { input.value = ''; apply(); input.focus(); });
    // Collapsed sidebar: the icon opens it, ready to type.
    box.querySelector('.acc-nav-search-box').addEventListener('click', function () {
      if (document.documentElement.classList.contains('nav-collapsed')) { toggleCollapse(); setTimeout(function () { input.focus(); }, 50); }
    });
    if (state.navQuery) { input.value = state.navQuery; apply(); }
    if (!navSearchKeys) {
      navSearchKeys = true;
      document.addEventListener('keydown', function (e) {
        var t = e.target, typing = t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT' || t.isContentEditable);
        var slash = e.key === '/' && !typing && !e.ctrlKey && !e.metaKey && !e.altKey;
        var ctrlK = (e.ctrlKey || e.metaKey) && (e.key === 'k' || e.key === 'K');
        if (!slash && !ctrlK) return;
        if (document.querySelector('.access-modal-backdrop')) return;
        var q = document.getElementById('access-nav-q');
        if (!q) return;
        e.preventDefault();
        if (document.documentElement.classList.contains('nav-collapsed')) toggleCollapse();
        document.documentElement.classList.add('nav-open');   // the drawer, on a phone
        q.focus();
        q.select();
      });
    }
  }
  var navSearchKeys = false;

  function navButton(tab) {
    var d = tab._d;
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'acc-nav-item' + (tab.key === state.activeKey ? ' active' : '');
    btn.dataset.key = tab.key;
    btn.dataset.search = (d.label + ' ' + d.raw + ' ' + d.groupLabel + ' ' + (d.keywords || '')).toLowerCase();
    btn.setAttribute('data-tip', d.label + (d.raw ? ' — ' + d.raw : ''));
    btn.setAttribute('data-tip-side', 'right');
    btn.innerHTML = I(d.icon, 20) +
      '<span class="acc-nav-text"><span class="acc-nav-label">' + esc(d.label) + '</span>' +
      (d.raw ? '<span class="acc-nav-raw">' + esc(d.raw) + '</span>' : '') + '</span>';
    btn.addEventListener('click', function () { activateTab(tab.key); closeNav(); });
    return btn;
  }

  function positionIndicator(key, animate) {
    if (!nav.indicator || !nav.listEl) return;
    var btn = key && nav.listEl.querySelector('.acc-nav-item[data-key="' + CSSescape(key) + '"]');
    if (!btn || btn.style.display === 'none') { nav.indicator.style.opacity = '0'; return; }
    var nr = nav.listEl.getBoundingClientRect(), br = btn.getBoundingClientRect();
    var top = br.top - nr.top + nav.listEl.scrollTop;
    if (!animate || reducedMotion()) nav.indicator.style.transition = 'none';
    nav.indicator.style.opacity = '1';
    nav.indicator.style.transform = 'translateY(' + top + 'px)';
    nav.indicator.style.height = btn.offsetHeight + 'px';
    if (!animate || reducedMotion()) { nav.indicator.offsetHeight; nav.indicator.style.transition = ''; }
  }
  function CSSescape(s) { return (window.CSS && CSS.escape) ? CSS.escape(s) : String(s).replace(/["\\]/g, '\\$&'); }

  function toggleCollapse() {
    document.documentElement.classList.toggle('nav-collapsed');
    try { localStorage.setItem('access_nav', document.documentElement.classList.contains('nav-collapsed') ? 'collapsed' : 'expanded'); } catch (e) {}
    updateCollapseLabel();
    positionIndicator(state.activeKey, false);
  }
  function updateCollapseLabel() {
    var on = document.documentElement.classList.contains('nav-collapsed');
    var b = document.getElementById('access-nav-collapse');
    if (b) { b.setAttribute('data-tip', on ? 'Expand sidebar' : 'Collapse sidebar'); var t = b.querySelector('.acc-nav-label'); if (t) t.textContent = on ? 'Expand' : 'Collapse'; }
  }
  function closeNav() { document.documentElement.classList.remove('nav-open'); }

  // ---- panes / switching ----------------------------------------------
  function paneFor(tab) {
    if (state.panes[tab.key]) return state.panes[tab.key];
    var el = document.createElement('div');
    el.className = 'access-pane';
    el.dataset.tabKey = tab.key;
    contentEl.appendChild(el);
    var entry = { el: el, rendered: false, tab: tab };
    state.panes[tab.key] = entry;
    return entry;
  }

  function renderPaneContent(entry) {
    if (entry.rendered) return;
    entry.rendered = true;
    var tab = entry.tab;
    if (tab.key === 'dashboard' && window.AccessDashboard) window.AccessDashboard.render(entry.el);
    else if (tab.kind === 'table' && window.AccessTables) window.AccessTables.render(entry.el, tab);
    else if (tab.key === 'permissions' && window.AccessPermissions) window.AccessPermissions.render(entry.el);
    else if (tab.key === 'activity_log' && window.AccessActivity) window.AccessActivity.render(entry.el);
    else if (tab.key === 'notifications' && window.AccessNotifications) window.AccessNotifications.render(entry.el);
    else if (tab.key === 'security' && window.AccessSecurity) window.AccessSecurity.render(entry.el);
    else if (tab.key === 'interfaces') renderInterfaceManager(entry.el, tab);
    else entry.el.innerHTML = '<div class="access-empty-state">Nothing to show here.</div>';
  }

  /**
   * The Interface Manager's sub-tabs (2026-12-09): Interfaces, Backup
   * Manager, Scheduler Manager, Monitoring - whichever the server listed
   * for this account (boot: tab.sections). Each is drawn when first opened.
   */
  var IM_SECTIONS = { interfaces: 'Interfaces', backup: 'Backup Manager', scheduler: 'Scheduler Manager', monitor: 'Monitoring' };
  state.imDrawn = {};
  function renderInterfaceManager(el, tab) {
    var keys = (tab.sections || ['interfaces']).filter(function (k) { return IM_SECTIONS[k]; });
    el.innerHTML = '<div class="im-subtabs" role="tablist" aria-label="Interface Manager">' +
      keys.map(function (k) { return '<button type="button" role="tab" class="im-subtab" data-sec="' + k + '">' + IM_SECTIONS[k] + '</button>'; }).join('') +
      '</div>' + keys.map(function (k) { return '<div class="im-subpane" data-sec="' + k + '" hidden></div>'; }).join('');
    function show(k) {
      state.imSection = k;
      Array.prototype.forEach.call(el.querySelectorAll('.im-subtab'), function (b) {
        var on = b.dataset.sec === k; b.classList.toggle('is-on', on); b.setAttribute('aria-selected', on ? 'true' : 'false');
      });
      Array.prototype.forEach.call(el.querySelectorAll('.im-subpane'), function (p) { p.hidden = p.dataset.sec !== k; });
      if (state.imDrawn[k]) return;
      var pane = el.querySelector('.im-subpane[data-sec="' + k + '"]');
      state.imDrawn[k] = true;
      if (k === 'interfaces' && window.AccessInterfaces) window.AccessInterfaces.render(pane);
      else if (window.AccessBackup) window.AccessBackup.render(pane, k);
    }
    Array.prototype.forEach.call(el.querySelectorAll('.im-subtab'), function (b) { b.addEventListener('click', function () { show(b.dataset.sec); }); });
    show(keys.indexOf(state.imSection) !== -1 ? state.imSection : keys[0]);
  }

  function setActive(key) {
    state.activeKey = key;
    Object.keys(state.panes).forEach(function (k) { state.panes[k].el.classList.toggle('active', k === key); });
    Array.prototype.forEach.call(tabbarEl.querySelectorAll('.acc-nav-item[data-key]'), function (btn) {
      btn.classList.toggle('active', btn.dataset.key === key);
    });
    positionIndicator(key, true);
    var tab = state.byKey[key];
    if (tab) {
      var d = tab._d || Nav.describe(tab);
      crumbEl.innerHTML = '<span>' + esc(d.groupLabel) + '</span> <span class="acc-ic" aria-hidden="true">' + I('chevron-right', 14) + '</span> <b>' + esc(d.label) + '</b>';
      document.title = d.label + ' — ATL Admin Console';
    }
  }

  function activateTab(key) {
    var tab = state.byKey[key];
    if (!tab) return;
    var entry = paneFor(tab);
    var swap = function () { renderPaneContent(entry); setActive(key); };
    if (state.activeKey && state.activeKey !== key && !reducedMotion() && document.startViewTransition) {
      document.startViewTransition(swap);
    } else {
      swap();
    }
  }

  function showEmptyContent() {
    contentEl.innerHTML = '<div class="access-empty-state">Your role currently has no permitted sections in this console. Ask an admin to grant access from the Permissions &amp; Roles tab.</div>';
  }
  function hidePageLoader() { var el = document.getElementById('access-page-loader'); if (el) el.classList.add('hidden'); }
  function showPageLoader() { var el = document.getElementById('access-page-loader'); if (el) el.classList.remove('hidden'); }

  // ---- boot / refresh -------------------------------------------------
  function boot() {
    window.AccessAPI.get('/api/access/boot').then(function (data) {
      if (!data || !data.success) {
        contentEl.innerHTML = '<div class="access-empty-state">Could not load the console. Please refresh.</div>';
        hidePageLoader(); return;
      }
      state.tabs = (data.tabs || []).slice();
      // Dashboard is a client view built from existing endpoints; show it
      // first (it renders even when some data is unavailable).
      state.tabs.unshift({ key: 'dashboard', label: 'Dashboard', kind: 'static' });
      state.byKey = {};
      state.tabs.forEach(function (t) { state.byKey[t.key] = t; });
      renderTabbar();
      if (state.tabs.length === 0) { showEmptyContent(); hidePageLoader(); return; }
      activateTab(state.tabs[0].key);
      initSse();
      hidePageLoader();
    }).catch(function () {
      contentEl.innerHTML = '<div class="access-empty-state">Could not reach the server. Please refresh.</div>';
      hidePageLoader();
    });
  }

  function refreshConsole() {
    showPageLoader();
    var keepKey = state.activeKey;
    window.AccessAPI.get('/api/access/boot').then(function (data) {
      if (!data || !data.success) { hidePageLoader(); window.AccessToast.error('Refresh failed', 'Could not reload the console.'); return; }
      contentEl.innerHTML = ''; state.panes = {};
      state.tabs = (data.tabs || []).slice();
      state.tabs.unshift({ key: 'dashboard', label: 'Dashboard', kind: 'static' });
      state.byKey = {}; state.tabs.forEach(function (t) { state.byKey[t.key] = t; });
      renderTabbar();
      if (!state.tabs.length) { showEmptyContent(); hidePageLoader(); return; }
      activateTab(state.byKey[keepKey] ? keepKey : state.tabs[0].key);
      hidePageLoader();
      window.AccessToast.success('Refreshed', 'Console data reloaded.', 2000);
    }).catch(function () { hidePageLoader(); window.AccessToast.error('Refresh failed', 'Could not reach the server.'); });
  }

  // ---- theme / effects / user menu ------------------------------------
  function themeMode() { try { return localStorage.getItem('access_theme') || 'system'; } catch (e) { return 'system'; } }
  function applyTheme(mode) {
    var dark = mode === 'dark' || (mode === 'system' && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
    if (dark) document.documentElement.setAttribute('data-theme', 'dark'); else document.documentElement.removeAttribute('data-theme');
    var btn = document.getElementById('access-theme-btn');
    if (btn) { var ic = btn.querySelector('.acc-ic, .acc-ic-slot'); if (ic) ic.outerHTML = I(mode === 'system' ? 'monitor' : (dark ? 'moon' : 'sun'), 20); }
  }
  function setTheme(mode) { try { localStorage.setItem('access_theme', mode); } catch (e) {} applyTheme(mode); }
  function toggleEffects() {
    var on = !document.documentElement.classList.contains('fx-reduced');
    document.documentElement.classList.toggle('fx-reduced', on);
    try { localStorage.setItem('access_fx', on ? 'reduced' : 'full'); } catch (e) {}
    window.AccessToast.info(on ? 'Effects reduced' : 'Effects restored', on ? 'Transparency and motion turned down.' : 'Glass and motion turned on.', 2500);
  }

  function initTopbarControls() {
    hydrateIcons(document);
    applyTheme(themeMode());
    if (window.matchMedia) {
      var mq = window.matchMedia('(prefers-color-scheme: dark)');
      var onChange = function () { if (themeMode() === 'system') applyTheme('system'); };
      if (mq.addEventListener) mq.addEventListener('change', onChange); else if (mq.addListener) mq.addListener(onChange);
    }
    var refreshBtn = document.getElementById('access-refresh-btn');
    if (refreshBtn) refreshBtn.addEventListener('click', function () { refreshBtn.classList.add('is-spinning'); setTimeout(function () { refreshBtn.classList.remove('is-spinning'); }, 700); refreshConsole(); });

    var themeBtn = document.getElementById('access-theme-btn');
    if (themeBtn) themeBtn.addEventListener('click', function () {
      var mode = themeMode();
      Kit.menu(themeBtn, [
        { label: 'Light', icon: 'sun', checked: mode === 'light', onSelect: function () { setTheme('light'); } },
        { label: 'Dark', icon: 'moon', checked: mode === 'dark', onSelect: function () { setTheme('dark'); } },
        { label: 'System', icon: 'monitor', checked: mode === 'system', onSelect: function () { setTheme('system'); } },
        { sep: true },
        { label: document.documentElement.classList.contains('fx-reduced') ? 'Restore effects' : 'Reduce effects', icon: 'sparkles', onSelect: toggleEffects }
      ]);
    });

    var userBtn = document.getElementById('access-user-btn');
    var logoutForm = document.getElementById('access-logout-form');
    if (userBtn) userBtn.addEventListener('click', function () {
      var u = window.ACCESS_USER || {};
      Kit.menu(userBtn, [
        { header: { title: u.fullname || u.username || 'Account', sub: (u.role || '') + (u.username ? ' · ' + u.username : '') } },
        { sep: true },
        // Their own account (user, 2026-11-20): access-account.js.
        { label: 'Edit profile', icon: 'user', disabled: !window.AccessAccount, onSelect: function () { window.AccessAccount.editProfile(); } },
        { label: 'Change password', icon: 'key', disabled: !window.AccessAccount, onSelect: function () { window.AccessAccount.changePassword(); } },
        { sep: true },
        { label: 'Sign out', icon: 'log-out', danger: true, onSelect: function () {
          window.AccessModal.confirm({ title: 'Sign out?', message: 'You will need to sign in again to reach the admin console.', confirmLabel: 'Sign out', cancelLabel: 'Stay', danger: true }).then(function (ok) { if (ok && logoutForm) logoutForm.submit(); });
        } }
      ]);
    });

    var openNav = document.getElementById('access-nav-open');
    var scrim = document.getElementById('access-nav-scrim');
    if (openNav) openNav.addEventListener('click', function () { document.documentElement.classList.toggle('nav-open'); });
    if (scrim) scrim.addEventListener('click', closeNav);

    var cmdkBtn = document.getElementById('access-cmdk-btn');
    if (cmdkBtn) cmdkBtn.addEventListener('click', openPalette);
    document.addEventListener('keydown', function (e) {
      if ((e.metaKey || e.ctrlKey) && (e.key === 'k' || e.key === 'K')) { e.preventDefault(); openPalette(); }
    });
  }

  // ---- command palette ------------------------------------------------
  function openPalette() {
    if (document.querySelector('.acc-palette-back')) return;
    var back = document.createElement('div');
    back.className = 'acc-palette-back';
    back.innerHTML = '<div class="acc-palette" role="dialog" aria-modal="true" aria-label="Search tabs and actions">' +
      '<div class="acc-palette-input">' + I('search', 20) + '<input id="acc-pal-q" type="text" placeholder="Jump to a tab or action…" autocomplete="off" spellcheck="false">' +
      '<button type="button" class="acc-iconbtn" id="acc-pal-x" aria-label="Close" data-tip="Close">' + I('x', 18) + '</button></div>' +
      '<div class="acc-palette-list" id="acc-pal-list"></div>' +
      '<div class="acc-palette-foot"><span><span class="acc-kbd">↑↓</span> move</span><span><span class="acc-kbd">Enter</span> open</span><span><span class="acc-kbd">Esc</span> close</span></div></div>';
    document.body.appendChild(back);
    requestAnimationFrame(function () { back.classList.add('in'); });
    var q = back.querySelector('#acc-pal-q');
    var list = back.querySelector('#acc-pal-list');
    var idx = 0;
    function close() { back.classList.remove('in'); setTimeout(function () { if (back.parentNode) back.parentNode.removeChild(back); }, 160); }
    function results(term) {
      var s = String(term || '').trim().toLowerCase();
      var scored = state.tabs.map(function (tab) {
        var d = tab._d || Nav.describe(tab);
        var hay = (d.label + ' ' + d.raw + ' ' + d.groupLabel + ' ' + d.desc).toLowerCase();
        var score = !s ? 0 : hay.indexOf(s) === 0 ? 3 : hay.indexOf(' ' + s) !== -1 ? 2 : hay.indexOf(s) !== -1 ? 1 : -1;
        return { tab: tab, d: d, score: score };
      }).filter(function (r) { return r.score >= 0; });
      scored.sort(function (a, b) { return b.score - a.score || a.d.label.localeCompare(b.d.label); });
      return scored;
    }
    function draw() {
      var res = results(q.value);
      if (!res.length) { list.innerHTML = '<div class="acc-palette-empty">No matching tab.</div>'; return; }
      idx = Math.min(idx, res.length - 1);
      var last = null, html = '';
      res.forEach(function (r, i) {
        if (r.d.groupLabel !== last) { html += '<div class="acc-palette-group">' + esc(r.d.groupLabel) + '</div>'; last = r.d.groupLabel; }
        html += '<button type="button" class="acc-palette-item' + (i === idx ? ' is-on' : '') + '" data-key="' + esc(r.tab.key) + '">' +
          I(r.d.icon, 18) + '<span style="min-width:0"><span>' + esc(r.d.label) + '</span>' + (r.d.raw ? '<small>' + esc(r.d.raw) + '</small>' : '') + '</span>' +
          '<span class="acc-go">' + I('arrow-right', 16) + '</span></button>';
      });
      list.innerHTML = html;
      var on = list.querySelector('.is-on'); if (on && on.scrollIntoView) on.scrollIntoView({ block: 'nearest' });
    }
    function go() { var on = list.querySelector('.acc-palette-item.is-on'); if (on) { close(); activateTab(on.dataset.key); } }
    q.addEventListener('input', function () { idx = 0; draw(); });
    list.addEventListener('mousemove', function (e) { var b = e.target.closest('.acc-palette-item'); if (b) { idx = Array.prototype.indexOf.call(list.querySelectorAll('.acc-palette-item'), b); draw(); } });
    list.addEventListener('click', function (e) { var b = e.target.closest('.acc-palette-item'); if (b) { close(); activateTab(b.dataset.key); } });
    back.addEventListener('click', function (e) { if (e.target === back) close(); });
    back.querySelector('#acc-pal-x').addEventListener('click', close);
    q.addEventListener('keydown', function (e) {
      var n = list.querySelectorAll('.acc-palette-item').length;
      if (e.key === 'ArrowDown') { e.preventDefault(); idx = Math.min(n - 1, idx + 1); draw(); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); idx = Math.max(0, idx - 1); draw(); }
      else if (e.key === 'Enter') { e.preventDefault(); go(); }
      else if (e.key === 'Escape') { e.preventDefault(); close(); }
    });
    draw();
    q.focus({ preventScroll: true });
  }

  // ---- SSE (unchanged contract) ---------------------------------------
  function initSse() {
    if (typeof EventSource === 'undefined') return;
    try {
      var es = new EventSource(window.AccessAPI.getBaseUrl() + '/api/events/stream?console=admin');
      es.addEventListener('admin_activity', function (evt) {
        var data = parseEventData(evt); if (!data) return;
        window.AccessToast.realtime(data.title || 'Admin activity', data.message || '');
        if (state.panes['activity_log'] && state.panes['activity_log'].rendered && window.AccessActivity && window.AccessActivity.refresh) window.AccessActivity.refresh();
        if (state.panes['dashboard'] && state.panes['dashboard'].rendered && window.AccessDashboard && window.AccessDashboard.refresh) window.AccessDashboard.refresh();
      });
      es.addEventListener('admin_interfaces_changed', function () {
        if (state.imDrawn.interfaces && window.AccessInterfaces) window.AccessInterfaces.refresh();
      });
      es.addEventListener('admin_backup_complete', function (evt) {
        var data = parseEventData(evt); if (!data) return;
        window.AccessToast.realtime(data.title || 'Backup complete', data.message || '');
        if ((state.imDrawn.backup || state.imDrawn.scheduler || state.imDrawn.monitor) && window.AccessBackup && window.AccessBackup.refresh) window.AccessBackup.refresh();
        if (state.panes['dashboard'] && state.panes['dashboard'].rendered && window.AccessDashboard && window.AccessDashboard.refresh) window.AccessDashboard.refresh();
      });
      // A message sent (from here, the bell, or a password window): the
      // Sent list and its read counts follow.
      es.addEventListener('user_notification', function () {
        if (state.panes['notifications'] && state.panes['notifications'].rendered && window.AccessNotifications) window.AccessNotifications.refresh();
      });
      es.addEventListener('security_alert', function (evt) {
        var data = parseEventData(evt); if (!data) return;
        var actor = data.payload && data.payload.actor, me = window.ACCESS_USER && window.ACCESS_USER.username;
        if (!(actor && me && actor === me)) window.AccessToast.error(data.title || 'Security alert', data.message || '', 15000);
        if (state.panes['activity_log'] && state.panes['activity_log'].rendered && window.AccessActivity && window.AccessActivity.refresh) window.AccessActivity.refresh();
        if (state.panes['security'] && state.panes['security'].rendered && window.AccessSecurity) window.AccessSecurity.live(null);
      });
      // The security log (2026-12-07): new rows on the Security page as they happen.
      es.addEventListener('security_event', function (evt) {
        var data = parseEventData(evt); if (!data) return;
        if (state.panes['security'] && state.panes['security'].rendered && window.AccessSecurity) window.AccessSecurity.live(data);
      });
      es.onerror = function () {};
    } catch (e) {}
  }
  function parseEventData(evt) { try { return JSON.parse(evt.data); } catch (e) { return null; } }

  initTopbarControls();
  boot();
})();
