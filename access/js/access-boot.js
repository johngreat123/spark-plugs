/* Admin console and its sign-in page: the look saved in this browser (theme,
 * reduced effects, collapsed menu, compact rows), applied before the
 * stylesheets draw anything, so the page never flashes the other theme.
 * Loaded in <head> by access/views/console.php and access/views/login.php.
 * The menu and row settings only style the console; on the sign-in page
 * nothing they target is present. */
(function () {
  try {
    var root = document.documentElement;
    var t = localStorage.getItem('access_theme');
    var m = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
    if (t === 'dark' || (t !== 'light' && m)) root.setAttribute('data-theme', 'dark');
    if (localStorage.getItem('access_fx') === 'reduced') root.classList.add('fx-reduced');
    if (localStorage.getItem('access_nav') === 'collapsed') root.classList.add('nav-collapsed');
    if (localStorage.getItem('access_density') === 'compact') root.classList.add('density-compact');
  } catch (e) {}
})();
