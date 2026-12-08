/* Scales the whole interface to the screen it is on.
 *
 * Every size in the stylesheets is in pixels, laid out for a laptop screen
 * of about 1536 x 864 (a 1920 x 1080 panel at Windows' usual 125%). On a
 * bigger or denser monitor — a 1920 x 1080 desktop at 100%, 2560 x 1440,
 * an ultra-wide, 4K — the same pixels come out physically smaller while the
 * fields stretch, so screens look tiny and empty. This zooms the page by
 * how much bigger the screen is than that laptop:
 *
 *   - measured on the screen, not the window, so the browser's own zoom
 *     (Ctrl + / -) still works on top of it;
 *   - never below 1: smaller screens keep their pixels, and the stylesheets'
 *     own breakpoints handle laptops, tablets and phones;
 *   - capped at 2, and so the page always keeps at least 1152 px of width
 *     to lay out in — a window snapped to half an ultra-wide is not zoomed
 *     into a phone layout.
 *
 * Loaded in <head>, before anything paints. The scale is also published as
 * --ui-scale and window.uiScale() for code that positions things by screen
 * coordinates (see workflow-console.js' combo menus).
 */
(function () {
  'use strict';
  var root = document.documentElement;
  var supported = 'zoom' in root.style;
  var current = 1;

  function fit() {
    var s = Math.min(screen.width / 1536, screen.height / 864, window.innerWidth / 1152);
    s = Math.max(1, Math.min(2, s));
    s = Math.round(s * 100) / 100;
    if (!supported) s = 1;
    if (s === current && root.style.getPropertyValue('--ui-scale')) return;
    current = s;
    root.style.zoom = s === 1 ? '' : String(s);
    root.style.setProperty('--ui-scale', String(s));
  }

  window.uiScale = function () { return current; };
  fit();
  window.addEventListener('resize', fit);
})();
