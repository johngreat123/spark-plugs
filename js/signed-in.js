/* "Signed in" page (views/signed-in.php): on to the console after a moment.
 * Where to goes in the script tag's data-next. replace(), not assign(): Back
 * from the console must not land on this page (or re-send the sign-in form
 * that produced it). */
(function () {
  var me = document.currentScript;
  var next = me && me.getAttribute('data-next');
  if (!next) return;
  setTimeout(function () { window.location.replace(next); }, 1500);
})();
