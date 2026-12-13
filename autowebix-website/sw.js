/* AutoWebix service worker — workstream F (PWA).
   Rules:
   - NEVER cache /backend/* (API, auth, sessions) — live chat & dashboard
     polling must always hit the network.
   - Non-GET requests bypass the worker entirely.
   - Navigations: network-first, cache fallback, branded offline page last.
   - Dashboard/auth/app-start HTML is never stored (no stale shells offline).
   - Images: stale-while-revalidate. CSS/JS/fonts: cache-first (versioned).
*/
'use strict';

var VERSION = 'aw-pwa-20261210-25';
var PRECACHE = VERSION + '-precache';
var PAGES = VERSION + '-pages';
var IMAGES = VERSION + '-images';
var STATIC = VERSION + '-static';
var KNOWN_CACHES = [PRECACHE, PAGES, IMAGES, STATIC];

var OFFLINE_URL = '/offline';

var PRECACHE_URLS = [
  OFFLINE_URL,
  '/assets/css/bootstrap.min.css',
  '/assets/css/style.css',
  '/assets/css/responsive.css',
  '/assets/css/autowebix-responsive.css',
  '/assets/css/module-css/footer.css',
  '/assets/js/jquery-3.6.0.min.js',
  '/assets/js/script.js',
  '/assets/js/backend-bridge.js',
  '/assets/js/app-mode.js',
  '/assets/js/pwa.js',
  '/assets/js/push.js',
  '/assets/css/push.css',
  '/assets/images/resources/autowebix-icon-dark.png',
  '/assets/images/resources/autowebix-wordmark-dark.png',
  '/assets/images/resources/footer-logo-light.png',
  '/assets/images/pwa/icon-192.png',
  '/assets/images/pwa/icon-512.png',
  '/assets/images/pwa/apple-touch-icon.png',
  '/assets/fonts/space-grotesk-latin-400-normal.woff2',
  '/assets/fonts/space-grotesk-latin-700-normal.woff2'
];

/* Pages whose HTML must never be stored: auth + dashboards + app entry. */
var NO_CACHE_PATHS = [
  '/client-dashboard', '/admin-dashboard', '/login', '/sign-up',
  '/forgot-password', '/reset-password', '/verify-code', '/app-start',
  '/admin-login', '/admin'
];

function isNoCachePath(pathname) {
  for (var i = 0; i < NO_CACHE_PATHS.length; i++) {
    if (pathname === NO_CACHE_PATHS[i] || pathname === NO_CACHE_PATHS[i] + '.html') return true;
  }
  return false;
}

self.addEventListener('install', function (event) {
  event.waitUntil(
    caches.open(PRECACHE).then(function (cache) {
      /* addAll would fail the whole install on one 404 — cache individually. */
      return Promise.all(PRECACHE_URLS.map(function (url) {
        return cache.add(url).catch(function () { /* optional asset missing: skip */ });
      }));
    }).then(function () { return self.skipWaiting(); })
  );
});

self.addEventListener('activate', function (event) {
  event.waitUntil(
    caches.keys().then(function (keys) {
      return Promise.all(keys.map(function (key) {
        if (KNOWN_CACHES.indexOf(key) === -1) return caches.delete(key);
        return null;
      }));
    }).then(function () { return self.clients.claim(); })
  );
});

self.addEventListener('message', function (event) {
  if (event.data && event.data.type === 'SKIP_WAITING') self.skipWaiting();
});

/* ================= Web Push notifications =================
   Payload (JSON): { title, body, url, tag, kind, icon, badge }.
   Every push shows a system notification (userVisibleOnly contract);
   open dashboards also get a message so they can play the in-app tone. */

self.addEventListener('push', function (event) {
  var data = {};
  try {
    data = event.data ? event.data.json() : {};
  } catch (e) {
    try { data = { body: event.data ? event.data.text() : '' }; } catch (e2) { data = {}; }
  }
  var title = data.title || 'AutoWebix';
  var options = {
    body: data.body || 'You have a new update.',
    icon: data.icon || '/assets/images/pwa/icon-192.png',
    badge: data.badge || '/assets/images/pwa/icon-48.png',
    tag: data.tag || 'autowebix',
    renotify: true,
    data: { url: data.url || '/app-start', kind: data.kind || '' },
    vibrate: [80, 40, 80]
  };
  event.waitUntil(
    self.registration.showNotification(title, options).then(function () {
      return self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    }).then(function (clients) {
      clients.forEach(function (client) {
        try { client.postMessage({ type: 'aw-push', payload: data }); } catch (e) {}
      });
    }).catch(function () {})
  );
});

self.addEventListener('notificationclick', function (event) {
  event.notification.close();
  var target = (event.notification.data && event.notification.data.url) || '/app-start';
  var targetUrl = new URL(target, self.location.origin).href;
  event.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (clients) {
      for (var i = 0; i < clients.length; i++) {
        var client = clients[i];
        var path = '';
        try { path = new URL(client.url).pathname; } catch (e) {}
        if (path.indexOf('dashboard') !== -1 || path === '/app-start') {
          return client.focus().then(function () {
            try { client.postMessage({ type: 'aw-push-nav', url: target }); } catch (e) {}
            if ('navigate' in client) {
              /* Only navigate when the open page is a different dashboard. */
              var wantAdmin = target.indexOf('admin-dashboard') !== -1;
              var isAdmin = path.indexOf('admin-dashboard') !== -1;
              if (wantAdmin !== isAdmin) return client.navigate(targetUrl).catch(function () {});
            }
            return null;
          });
        }
      }
      return self.clients.openWindow(targetUrl);
    })
  );
});

/* Push service rotated the subscription: re-subscribe and re-register. */
self.addEventListener('pushsubscriptionchange', function (event) {
  event.waitUntil(
    Promise.resolve().then(function () {
      var oldKey = event.oldSubscription && event.oldSubscription.options
        ? event.oldSubscription.options.applicationServerKey : null;
      var keyPromise = oldKey ? Promise.resolve(oldKey)
        : fetch('/backend/api/push.php?action=status', { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (j) {
              var raw = atob(String(j.publicKey || '').replace(/-/g, '+').replace(/_/g, '/'));
              var arr = new Uint8Array(raw.length);
              for (var i = 0; i < raw.length; i++) arr[i] = raw.charCodeAt(i);
              return arr.buffer;
            });
      return keyPromise.then(function (key) {
        return self.registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key });
      }).then(function (sub) {
        return fetch('/backend/api/csrf.php', { credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (j) {
            var json = sub.toJSON();
            var fd = new FormData();
            fd.append('csrf', j.csrf || '');
            fd.append('endpoint', json.endpoint || '');
            fd.append('p256dh', (json.keys && json.keys.p256dh) || '');
            fd.append('auth', (json.keys && json.keys.auth) || '');
            return fetch('/backend/api/push.php?action=subscribe', { method: 'POST', body: fd, credentials: 'same-origin' });
          });
      });
    }).catch(function () {})
  );
});

self.addEventListener('fetch', function (event) {
  var request = event.request;

  /* Only GET is ever handled; POST/PUT/etc. go straight to the network. */
  if (request.method !== 'GET') return;

  var url;
  try { url = new URL(request.url); } catch (e) { return; }

  /* Cross-origin: leave to the network. */
  if (url.origin !== self.location.origin) return;

  /* Backend API, auth and sessions: NEVER cached, never intercepted. */
  if (url.pathname.indexOf('/backend/') === 0) return;

  /* Navigations: network-first (never HTTP-cache) → page cache → offline page.
     A single transient failure (mobile network switch, brief reset) must not
     dump the user on the offline page: retry the fetch once before falling back. */
  if (request.mode === 'navigate') {
    var makeNavReq = function () {
      try { return new Request(request, { cache: 'no-store' }); } catch (e) { return request; }
    };
    var fetchNav = function () { return fetch(makeNavReq()); };
    event.respondWith(
      fetchNav().catch(function () {
        return new Promise(function (resolve) { setTimeout(resolve, 450); }).then(fetchNav);
      }).then(function (response) {
        if (response && response.ok && !isNoCachePath(url.pathname)) {
          var copy = response.clone();
          caches.open(PAGES).then(function (cache) { cache.put(request, copy); });
        }
        return response;
      }).catch(function () {
        var serveOffline = function () {
          return caches.match(OFFLINE_URL, { ignoreSearch: true }).then(function (r) {
            if (!r) return new Response('<!DOCTYPE html><title>Offline — AutoWebix</title><body style="background:#050914;color:#E2E8F0;font-family:sans-serif;text-align:center;padding:40px"><h1>You are offline</h1><p>Please check your connection and try again.</p></body>', { status: 200, headers: { 'Content-Type': 'text/html; charset=utf-8' } });
            /* Rebuild the response: a cached redirected response is
               rejected by Chrome for navigation requests (ERR_FAILED). */
            return r.text().then(function (html) {
              return new Response(html, { status: 200, headers: { 'Content-Type': 'text/html; charset=utf-8' } });
            });
          });
        };
        if (isNoCachePath(url.pathname)) return serveOffline();
        return caches.match(request, { ignoreSearch: true }).then(function (cached) {
          return cached || serveOffline();
        });
      })
    );
    return;
  }

  var dest = request.destination;

  /* Images: stale-while-revalidate (precache counts as a hit). */
  if (dest === 'image' || /\.(png|jpe?g|webp|gif|svg|ico|avif)$/i.test(url.pathname)) {
    event.respondWith(
      caches.match(request, { ignoreSearch: true }).then(function (cached) {
        var network = fetch(request).then(function (response) {
          if (response && response.ok) {
            var copy = response.clone();
            caches.open(IMAGES).then(function (cache) { cache.put(request, copy); });
          }
          return response;
        }).catch(function () { return cached; });
        return cached || network;
      })
    );
    return;
  }

  /* CSS / JS / fonts: network-first so UI updates never mix with stale
     styles in the app; cache is the offline fallback (versioned cache). */
  if (dest === 'style' || dest === 'script' || dest === 'font' ||
      /\.(css|js|woff2?|ttf|eot)$/i.test(url.pathname)) {
    event.respondWith(
      fetch(request).then(function (response) {
        if (response && response.ok) {
          var copy = response.clone();
          caches.open(STATIC).then(function (cache) { cache.put(request, copy); });
        }
        return response;
      }).catch(function () {
        return caches.match(request, { ignoreSearch: true });
      })
    );
    return;
  }

  /* Everything else same-origin: network-first with cache fallback. */
  event.respondWith(
    fetch(request).then(function (response) {
      if (response && response.ok) {
        var copy = response.clone();
        caches.open(PAGES).then(function (cache) { cache.put(request, copy); });
      }
      return response;
    }).catch(function () {
      return caches.match(request, { ignoreSearch: true });
    })
  );
});
