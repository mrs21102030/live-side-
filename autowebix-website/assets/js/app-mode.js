/* AutoWebix app separation — Admin app / Client app mode guard.
   Loaded FIRST (blocking, in <head>) on every auth/dashboard page.

   The two Android apps are TWAs of this same site:
     Admin app  (com.autowebix.admin)  -> start URL /admin
     Client app (com.autowebix.client) -> start URL /app-start?app=client

   Mode detection, strongest signal first:
     1. document.referrer "android-app://com.autowebix.admin|client"
        (present on the first navigation inside each TWA)
     2. ?app=admin|client start-URL parameter
     3. persisted mode (localStorage + aw_app_mode cookie), honored only
        in an app context (standalone/fullscreen display mode)

   A fresh signal (1 or 2) persists the mode to localStorage and to the
   first-party aw_app_mode cookie (SameSite=Lax, Secure on HTTPS, 1 year)
   so the PHP backend can enforce the same separation server-side.

   Normal browser tabs are never in app mode: TWAs share Chrome's cookie
   jar on Android, so outside an app context this guard clears the cookie
   and applies no redirects — browser use is completely unchanged.

   Guards (app mode only):
     admin mode  -> client pages (/login, /sign-up, /client-dashboard,
                    /verify-email) redirect to /admin. The admin login
                    page forwards an existing admin session straight to
                    the admin dashboard, so signed-in admins still land
                    on their dashboard.
     client mode -> admin pages (/admin, /admin-login, /admin-dashboard)
                    redirect to /login, which forwards an existing
                    client session to the client dashboard.
     shared pages (/forgot-password, /reset-password, /verify-code):
                    admin mode forces ?portal=admin (admin password
                    reset keeps working in the Admin app); client mode
                    removes the admin portal so admin resets cannot run
                    in the Client app. Other query params (reset token,
                    email) are preserved.
   Redirects use location.replace and only fire when the target differs
   from the current page, so loops cannot occur. */
(function () {
  'use strict';

  var LS_KEY = 'aw_app_mode';
  var COOKIE = 'aw_app_mode';

  function norm(v) {
    v = String(v || '').toLowerCase();
    return (v === 'admin' || v === 'client') ? v : '';
  }
  function fromReferrer() {
    try {
      var r = document.referrer || '';
      if (r.indexOf('android-app://com.autowebix.admin') === 0) return 'admin';
      if (r.indexOf('android-app://com.autowebix.client') === 0) return 'client';
    } catch (e) {}
    return '';
  }
  function fromParam() {
    try { return norm(new URLSearchParams(window.location.search).get('app')); } catch (e) { return ''; }
  }
  function fromCookie() {
    try {
      var m = document.cookie.match(/(?:^|;\s*)aw_app_mode=(admin|client)(?:;|$)/);
      return m ? m[1] : '';
    } catch (e) { return ''; }
  }
  function fromLS() {
    try { return norm(window.localStorage.getItem(LS_KEY)); } catch (e) { return ''; }
  }
  function isStandalone() {
    try {
      if (window.matchMedia) {
        if (window.matchMedia('(display-mode: standalone)').matches) return true;
        if (window.matchMedia('(display-mode: fullscreen)').matches) return true;
      }
    } catch (e) {}
    return window.navigator.standalone === true; /* iOS home-screen app */
  }
  function secureFlag() { return window.location.protocol === 'https:' ? '; Secure' : ''; }
  function setCookie(mode) {
    try { document.cookie = COOKIE + '=' + mode + '; Path=/; Max-Age=31536000; SameSite=Lax' + secureFlag(); } catch (e) {}
  }
  function clearCookie() {
    try { document.cookie = COOKIE + '=; Path=/; Max-Age=0; SameSite=Lax' + secureFlag(); } catch (e) {}
  }
  function persist(mode) {
    try { window.localStorage.setItem(LS_KEY, mode); } catch (e) {}
    setCookie(mode);
  }

  var fresh = fromReferrer() || fromParam();
  var stored = fromLS() || fromCookie();
  var standalone = isStandalone();
  var mode = '';
  if (fresh) {
    mode = fresh;
    persist(mode);
  } else if (standalone && stored) {
    mode = stored;
    setCookie(mode); /* keep the backend cookie in sync inside the app */
  } else {
    clearCookie(); /* normal browser tab: never enforce app mode */
  }

  window.AWAppMode = { mode: mode, fresh: !!fresh, standalone: standalone };

  if (!mode) return;

  function currentPath() {
    var p = window.location.pathname.replace(/\/+$/, '');
    if (p === '') p = '/';
    return p.replace(/\.html$/, '');
  }
  function go(url) { window.location.replace(url); }

  var CLIENT_PAGES = { '/login': 1, '/sign-up': 1, '/client-dashboard': 1, '/verify-email': 1 };
  var ADMIN_PAGES = { '/admin': 1, '/admin-login': 1, '/admin-dashboard': 1 };
  var SHARED_PAGES = { '/forgot-password': 1, '/reset-password': 1, '/verify-code': 1 };

  var p = currentPath();

  if (mode === 'admin' && CLIENT_PAGES[p]) { go('/admin'); return; }
  if (mode === 'client' && ADMIN_PAGES[p]) { go('/login'); return; }

  if (SHARED_PAGES[p]) {
    try {
      var url = new URL(window.location.href);
      var portal = (url.searchParams.get('portal') || '').toLowerCase();
      if (mode === 'admin' && portal !== 'admin') {
        url.searchParams.set('portal', 'admin');
        try { window.sessionStorage.setItem('rs_reset_portal', 'admin'); } catch (e) {}
        go(url.pathname + url.search + url.hash);
        return;
      }
      if (mode === 'client' && portal === 'admin') {
        url.searchParams.delete('portal');
        try { window.sessionStorage.removeItem('rs_reset_portal'); } catch (e) {}
        go(url.pathname + url.search + url.hash);
        return;
      }
    } catch (e) {}
  }
})();
