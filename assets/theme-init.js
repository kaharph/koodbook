// Apply the saved theme before first paint so the page never flashes light.
// Loaded as a blocking script in <head>; kept out of the page so the app can
// serve a strict script-src 'self' policy with no inline exceptions.
(function () {
  try {
    var root = document.documentElement;
    var account = root.hasAttribute('data-theme-account');
    var saved = localStorage.getItem('koodbook-theme');

    // Older builds stored all four modes here; split them into the skin and the
    // light/dark choice so existing picks are preserved.
    if (saved === 'brutal' || saved === 'brutal-dark') {
      try {
        localStorage.setItem('koodbook-skin', 'brutal');
        localStorage.setItem('koodbook-theme', saved === 'brutal-dark' ? 'dark' : 'light');
      } catch (e) {}
      saved = saved === 'brutal-dark' ? 'dark' : 'light';
    }

    // The account preference is already on <html>; guests use this browser's
    // light/dark choice instead.
    var dark = account ? root.getAttribute('data-theme') === 'dark' : saved === 'dark';
    // The skin toggle lives in the account menu and is for signed-in users only.
    var brutal = account && localStorage.getItem('koodbook-skin') === 'brutal';

    if (brutal) {
      root.setAttribute('data-theme', 'brutal');
      if (dark) root.setAttribute('data-brutal-tone', 'dark');
      else root.removeAttribute('data-brutal-tone');
      return;
    }

    root.removeAttribute('data-brutal-tone');
    if (account) return;
    if (dark) root.setAttribute('data-theme', 'dark');
    else root.removeAttribute('data-theme');
  } catch (e) {}
})();
