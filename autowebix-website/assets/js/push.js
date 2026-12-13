/* AutoWebix push notifications — dashboard UI + in-app alerts.
   Loaded on both dashboards (mount: #awPushMount in the sidebar).
   - System push: permission → PushManager subscribe → backend register.
   - In-app alert: pleasant WebAudio tone + vibration when a new chat
     message / enquiry / project update arrives while the app is open
     (detected via service-worker push messages and a light delta poll).
   - Settings popover: push / sound / vibration toggles, test button.
   Preferences persist in localStorage and in the backend (per user).

   Enable-flow honesty rules (2026-12-09 fix round):
   - The bell button itself turns notifications ON (first tap asks for
     permission and subscribes); it never silently does nothing.
   - Every failure shows a plain-English reason (permission refused,
     server unreachable, subscription rejected, key mismatch…).
   - "Notifications on" is shown only after the server confirms this
     device's subscription is stored; a local-only subscription shows
     a "needs attention" state instead of a false ON.
   - A successful enable shows an immediate confirmation notification
     on the device, and the test button reports the server's honest
     device/sent counts. */
(function () {
  'use strict';

  var mount = document.getElementById('awPushMount');
  if (!mount) return;

  var isAdmin = /admin-dashboard/.test(location.pathname);
  var PREF_KEY = 'aw-push-prefs';
  var prefs = { push_enabled: true, sound: true, vibrate: true };
  try {
    var saved = JSON.parse(localStorage.getItem(PREF_KEY) || 'null');
    if (saved) prefs = { push_enabled: saved.push_enabled !== false, sound: saved.sound !== false, vibrate: saved.vibrate !== false };
  } catch (e) {}

  var supported = ('serviceWorker' in navigator) && ('PushManager' in window) && ('Notification' in window);
  var publicKey = '';
  var subscription = null;
  var serverConfirmed = false; /* server holds this device's subscription */
  var serverDevices = 0;
  var statusState = 'loading'; /* loading | ready | error */
  var busy = false;
  var lastError = '';

  function isStandalone() {
    try { if (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) return true; } catch (e) {}
    try { if (window.matchMedia && window.matchMedia('(display-mode: fullscreen)').matches) return true; } catch (e) {}
    return window.navigator.standalone === true;
  }
  function isIOS() {
    var ua = window.navigator.userAgent || '';
    if (/iPhone|iPad|iPod/i.test(ua)) return true;
    return window.navigator.platform === 'MacIntel' && window.navigator.maxTouchPoints > 1;
  }
  function inApp() {
    return isStandalone() || !!(window.AWAppMode && window.AWAppMode.mode);
  }

  /* ---------- API helpers (reuse the bridge when present) ---------- */
  function apiPost(path, data) {
    if (window.RSBackend && window.RSBackend.api) return window.RSBackend.api(path, data);
    return fetch('backend/api/csrf.php', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        var fd = new FormData();
        Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
        fd.append('csrf', (j && j.csrf) || '');
        return fetch(path, { method: 'POST', body: fd, credentials: 'same-origin' });
      })
      .then(function (r) { return r.json(); });
  }
  function apiGet(path) {
    if (window.RSBackend && window.RSBackend.get) return window.RSBackend.get(path);
    return fetch(path, { credentials: 'same-origin' }).then(function (r) { return r.json(); });
  }

  /* ---------- UI ---------- */
  var bellSvg = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>';
  mount.innerHTML =
    '<div class="aw-push-wrap">' +
      '<button type="button" class="aw-push-btn" id="awPushBtn" aria-haspopup="true" aria-expanded="false">' +
        bellSvg + '<span id="awPushBtnLabel">Enable notifications</span><span class="aw-push-dot"></span>' +
      '</button>' +
      '<p class="aw-push-hint" id="awPushHint" style="display:none"></p>' +
    '</div>';
  var btn = document.getElementById('awPushBtn');
  var btnLabel = document.getElementById('awPushBtnLabel');
  var hint = document.getElementById('awPushHint');
  var panel = null;

  function setHint(text) {
    if (!text) { hint.style.display = 'none'; hint.textContent = ''; return; }
    hint.textContent = text;
    hint.style.display = '';
  }

  function isOn() {
    return !!subscription && serverConfirmed && prefs.push_enabled && Notification.permission === 'granted';
  }

  function renderState() {
    btn.classList.remove('is-on', 'is-blocked', 'is-warn');
    if (!supported) {
      btnLabel.textContent = 'Notifications unavailable';
      btn.disabled = true;
      setHint(isIOS() && !isStandalone()
        ? 'On iPhone: tap Share → Add to Home Screen, then open the app to enable notifications (iOS 16.4+).'
        : 'This browser does not support notifications. Open the installed app or Chrome to enable them.');
      return;
    }
    btn.disabled = busy;
    if (Notification.permission === 'denied') {
      btn.classList.add('is-blocked');
      btnLabel.textContent = 'Notifications blocked';
      setHint(inApp()
        ? 'Notifications are blocked for this app. Open your phone Settings → Apps → AutoWebix → Notifications and turn them on, then tap again.'
        : 'Notifications are blocked for this site. Allow them in your browser site settings, then tap again.');
      return;
    }
    if (statusState === 'loading') {
      btnLabel.textContent = 'Checking notifications…';
      setHint('');
      return;
    }
    if (statusState === 'error') {
      btn.classList.add('is-warn');
      btnLabel.textContent = 'Notifications unavailable';
      setHint('Could not reach the notification server. Check your connection and tap to retry.');
      return;
    }
    if (isOn()) {
      btn.classList.add('is-on');
      btnLabel.textContent = 'Notifications on';
      setHint('');
      return;
    }
    if (subscription && !serverConfirmed) {
      btn.classList.add('is-warn');
      btnLabel.textContent = 'Notifications need attention';
      setHint('This device is not registered on the server yet. Tap to finish turning notifications on.');
      return;
    }
    btnLabel.textContent = busy ? 'Turning on…' : 'Enable notifications';
    setHint(lastError || '');
  }

  function savePrefsLocal() {
    try { localStorage.setItem(PREF_KEY, JSON.stringify(prefs)); } catch (e) {}
  }
  function savePrefsBackend() {
    apiPost('backend/api/push.php?action=prefs', {
      push_enabled: prefs.push_enabled ? '1' : '0',
      sound: prefs.sound ? '1' : '0',
      vibrate: prefs.vibrate ? '1' : '0'
    }).catch(function () {});
  }

  function urlB64ToUint8(b64) {
    var pad = '='.repeat((4 - (b64.length % 4)) % 4);
    var raw = atob((b64 + pad).replace(/-/g, '+').replace(/_/g, '/'));
    var arr = new Uint8Array(raw.length);
    for (var i = 0; i < raw.length; i++) arr[i] = raw.charCodeAt(i);
    return arr;
  }
  function keyEquals(existingKey, b64) {
    try {
      var want = urlB64ToUint8(b64);
      var have = new Uint8Array(existingKey);
      if (have.length !== want.length) return false;
      for (var i = 0; i < want.length; i++) if (have[i] !== want[i]) return false;
      return true;
    } catch (e) { return false; }
  }

  function postSubscription(sub) {
    var json = sub.toJSON();
    return apiPost('backend/api/push.php?action=subscribe', {
      endpoint: json.endpoint || '',
      p256dh: (json.keys && json.keys.p256dh) || '',
      auth: (json.keys && json.keys.auth) || ''
    });
  }

  /* Load server status (public key + prefs + device count). Safe to
     call repeatedly; enablePush awaits it so a fast first tap can
     never subscribe with an empty key. */
  var statusPromise = null;
  function loadStatus() {
    if (statusPromise) return statusPromise;
    statusPromise = apiGet('backend/api/push.php?action=status').then(function (j) {
      if (!j || !j.ok) throw new Error('status');
      publicKey = j.publicKey || '';
      serverDevices = Number(j.devices || 0);
      if (j.prefs) {
        prefs = { push_enabled: !!j.prefs.push_enabled, sound: !!j.prefs.sound, vibrate: !!j.prefs.vibrate };
        savePrefsLocal();
      }
      statusState = 'ready';
      return j;
    }).catch(function (err) {
      statusState = 'error';
      statusPromise = null; /* allow retry */
      throw err;
    });
    return statusPromise;
  }

  function refreshSubscription() {
    if (!supported) return Promise.resolve(null);
    return navigator.serviceWorker.ready.then(function (reg) {
      return reg.pushManager.getSubscription();
    }).then(function (sub) {
      subscription = sub || null;
      if (subscription && Notification.permission === 'granted' && statusState === 'ready') {
        return postSubscription(subscription).then(function (j) {
          serverConfirmed = !!(j && j.ok);
          if (j && typeof j.devices === 'number') serverDevices = j.devices;
          return subscription;
        }).catch(function () {
          serverConfirmed = false;
          return subscription;
        });
      }
      serverConfirmed = false;
      return subscription;
    }).catch(function () {
      subscription = null;
      serverConfirmed = false;
      return null;
    });
  }

  var REASONS = {
    'unsupported': 'This browser does not support notifications. Open the installed app or Chrome to enable them.',
    'permission-denied': 'Notification permission was refused. Allow notifications for AutoWebix in your phone/browser settings, then tap Enable again.',
    'permission-dismissed': 'The permission request was closed without allowing. Tap Enable and choose Allow.',
    'no-key': 'The notification server is not ready yet. Please try again in a moment.',
    'network': 'Could not reach the server. Check your connection and try again.',
    'server': 'The server refused this device subscription. Please try again.',
    'subscribe-failed': 'This device could not subscribe to notifications. Please try again.'
  };

  function enablePush() {
    if (busy) return Promise.resolve({ ok: false, reason: 'busy' });
    if (!supported) return Promise.resolve({ ok: false, reason: 'unsupported' });
    busy = true; lastError = '';
    renderState();
    var reg = null;
    return loadStatus().catch(function () { throw { reason: 'network' }; })
      .then(function () {
        if (!publicKey) throw { reason: 'no-key' };
        return Notification.requestPermission();
      }).then(function (perm) {
        if (perm === 'denied') throw { reason: 'permission-denied' };
        if (perm !== 'granted') throw { reason: 'permission-dismissed' };
        return navigator.serviceWorker.ready;
      }).then(function (r) {
        reg = r;
        return reg.pushManager.getSubscription();
      }).then(function (existing) {
        if (existing && existing.options && existing.options.applicationServerKey &&
            !keyEquals(existing.options.applicationServerKey, publicKey)) {
          /* Server keys changed since this device subscribed: start fresh. */
          return existing.unsubscribe().catch(function () {}).then(function () { return null; });
        }
        return existing;
      }).then(function (existing) {
        if (existing) return existing;
        return reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: urlB64ToUint8(publicKey) })
          .catch(function () { throw { reason: 'subscribe-failed' }; });
      }).then(function (sub) {
        subscription = sub;
        return postSubscription(sub).catch(function () { throw { reason: 'network' }; });
      }).then(function (j) {
        if (!j || !j.ok) throw { reason: 'server', detail: (j && j.error) || '' };
        serverConfirmed = true;
        if (typeof j.devices === 'number') serverDevices = j.devices;
        prefs.push_enabled = true;
        savePrefsLocal();
        /* Immediate visible proof on this device. */
        try {
          reg.showNotification('AutoWebix notifications are on', {
            body: 'You will now receive alerts on this device.',
            icon: '/assets/images/pwa/icon-192.png',
            badge: '/assets/images/pwa/icon-48.png',
            tag: 'aw-enabled',
            data: { url: isAdmin ? '/admin-dashboard?view=overview' : '/client-dashboard?view=overview' }
          }).catch(function () {});
        } catch (e) {}
        return { ok: true };
      }).catch(function (err) {
        var reason = (err && err.reason) || 'subscribe-failed';
        lastError = REASONS[reason] || REASONS['subscribe-failed'];
        return { ok: false, reason: reason };
      }).then(function (result) {
        busy = false;
        renderState();
        syncPanel();
        return result;
      });
  }

  function disablePush() {
    if (busy) return Promise.resolve(false);
    busy = true; btn.disabled = true;
    var endpoint = subscription ? subscription.endpoint : '';
    var done = function () {
      subscription = null;
      serverConfirmed = false;
      prefs.push_enabled = false;
      savePrefsLocal(); savePrefsBackend();
      busy = false;
      renderState(); syncPanel();
      return true;
    };
    return apiPost('backend/api/push.php?action=unsubscribe', { endpoint: endpoint })
      .catch(function () {})
      .then(function () {
        if (subscription) return subscription.unsubscribe().catch(function () {});
      })
      .then(done, done);
  }

  /* ---------- settings popover ---------- */
  function switchRow(id, label, desc) {
    return '<div class="aw-push-row"><div><div class="aw-push-label">' + label + '</div>' +
      '<div class="aw-push-desc">' + desc + '</div></div>' +
      '<label class="aw-push-switch"><input type="checkbox" id="' + id + '"><span class="aw-push-track"></span></label></div>';
  }

  function stateLine() {
    if (!supported) return 'Notifications are not supported in this browser.';
    if (Notification.permission === 'denied') {
      return inApp()
        ? 'Notifications are BLOCKED for this app. Turn them on in phone Settings → Apps → AutoWebix → Notifications.'
        : 'Notifications are BLOCKED for this site. Allow them in your browser site settings.';
    }
    if (statusState === 'error') return 'Could not reach the notification server. Check your connection.';
    if (isOn()) return 'Notifications are ON for this device.';
    if (subscription && !serverConfirmed) return 'This device still needs to finish registering. Use the switch below.';
    return 'Notifications are OFF for this device. Use the switch below to turn them on.';
  }

  function openPanel() {
    closePanel();
    panel = document.createElement('div');
    panel.className = 'aw-push-panel';
    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-label', 'Notification settings');
    panel.innerHTML =
      '<button type="button" class="aw-push-close" aria-label="Close">×</button>' +
      '<h4>Notifications</h4>' +
      '<p class="aw-push-sub">' + (isAdmin
        ? 'Get alerted on this device for new enquiries, client chat and new sign-ups.'
        : 'Get alerted on this device for team replies, project updates and invoices.') + '</p>' +
      '<p class="aw-push-state" id="awPushState"></p>' +
      switchRow('awPrefPush', 'Push notifications', 'System alerts on this device, even when the app is closed.') +
      switchRow('awPrefSound', 'In-app sound', 'Play a soft tone when something new arrives while the app is open.') +
      switchRow('awPrefVibrate', 'Vibration', 'Vibrate when something new arrives while the app is open.') +
      '<button type="button" class="aw-push-test" id="awPushTest">Send test notification</button>' +
      '<div class="aw-push-status" id="awPushStatus"></div>';
    document.body.appendChild(panel);
    positionPanel();
    panel.querySelector('.aw-push-close').addEventListener('click', closePanel);
    document.getElementById('awPrefPush').addEventListener('change', function (e) {
      if (e.target.checked) {
        setStatus('Turning notifications on…');
        enablePush().then(function (res) {
          setStatus(res.ok
            ? 'Notifications are on for this device. A confirmation notification was shown.'
            : (REASONS[res.reason] || 'Could not enable notifications. Please try again.'), !res.ok);
          syncPanel();
        });
      } else {
        disablePush().then(function () { setStatus('Notifications are off for this device.'); syncPanel(); });
      }
    });
    document.getElementById('awPrefSound').addEventListener('change', function (e) {
      prefs.sound = e.target.checked; savePrefsLocal(); savePrefsBackend();
      if (prefs.sound) playTone();
    });
    document.getElementById('awPrefVibrate').addEventListener('change', function (e) {
      prefs.vibrate = e.target.checked; savePrefsLocal(); savePrefsBackend();
      if (prefs.vibrate) vibrateNow();
    });
    document.getElementById('awPushTest').addEventListener('click', function () {
      var testBtn = document.getElementById('awPushTest');
      testBtn.disabled = true;
      var send = function () {
        setStatus('Sending test…');
        return apiPost('backend/api/push.php?action=test', {}).then(function (j) {
          setStatus(j && j.ok ? (j.message || 'Test sent.') : ((j && j.error) || 'Test failed.'), !(j && j.ok));
        }).catch(function () {
          setStatus('Test failed. Could not reach the server — please try again.', true);
        });
      };
      var finish = function () { testBtn.disabled = false; syncPanel(); };
      if (isOn()) {
        send().then(finish);
      } else {
        /* Not on yet: turn notifications on first, then send the test. */
        setStatus('Turning notifications on first…');
        enablePush().then(function (res) {
          if (!res.ok) {
            setStatus(REASONS[res.reason] || 'Could not enable notifications. Please try again.', true);
            finish();
            return;
          }
          send().then(finish);
        });
      }
    });
    syncPanel();
    btn.setAttribute('aria-expanded', 'true');
    setTimeout(function () { document.addEventListener('pointerdown', outsideClose); }, 0);
  }

  function outsideClose(e) {
    if (panel && !panel.contains(e.target) && !btn.contains(e.target)) closePanel();
  }
  function closePanel() {
    if (panel) { panel.remove(); panel = null; }
    btn.setAttribute('aria-expanded', 'false');
    document.removeEventListener('pointerdown', outsideClose);
  }
  function positionPanel() {
    if (!panel) return;
    var r = btn.getBoundingClientRect();
    var pw = Math.min(300, window.innerWidth - 24);
    var left = Math.max(12, Math.min(r.left, window.innerWidth - pw - 12));
    panel.style.left = left + 'px';
    var ph = panel.offsetHeight || 320;
    var top = r.top - ph - 10;
    if (top < 12) top = Math.min(r.bottom + 10, window.innerHeight - ph - 12);
    panel.style.top = Math.max(12, top) + 'px';
  }
  function setStatus(text, isError) {
    var el = document.getElementById('awPushStatus');
    if (!el) return;
    el.textContent = text || '';
    el.classList.toggle('is-error', !!isError);
  }
  function syncPanel() {
    if (!panel) return;
    var st = document.getElementById('awPushState');
    if (st) st.textContent = stateLine();
    var p = document.getElementById('awPrefPush');
    var s = document.getElementById('awPrefSound');
    var v = document.getElementById('awPrefVibrate');
    if (p) { p.checked = isOn(); p.disabled = busy || !supported || Notification.permission === 'denied'; }
    if (s) s.checked = prefs.sound;
    if (v) v.checked = prefs.vibrate;
  }

  btn.addEventListener('click', function () {
    if (panel) { closePanel(); return; }
    if (statusState === 'error') {
      /* Retry reaching the server once, then continue with the tap's
         intent. If the server is still unreachable, open the panel so
         the unavailable state and retry hint are visible (never loop). */
      statusState = 'loading';
      renderState();
      loadStatus().then(function () { return refreshSubscription(); })
        .catch(function () {})
        .then(function () {
          renderState();
          if (statusState === 'error') { openPanel(); return; }
          if (supported && !isOn() && Notification.permission !== 'denied') {
            enablePush().then(function (res) {
              openPanel();
              setStatus(res.ok
                ? 'Notifications are on for this device. A confirmation notification was shown.'
                : (REASONS[res.reason] || 'Could not enable notifications. Please try again.'), !res.ok);
              syncPanel();
            });
          } else {
            openPanel();
          }
        });
      return;
    }
    if (supported && !isOn() && Notification.permission !== 'denied') {
      /* First tap turns notifications on (permission prompt included),
         then the panel opens showing the result. */
      enablePush().then(function (res) {
        openPanel();
        setStatus(res.ok
          ? 'Notifications are on for this device. A confirmation notification was shown.'
          : (REASONS[res.reason] || 'Could not enable notifications. Please try again.'), !res.ok);
      });
      return;
    }
    openPanel();
  });
  window.addEventListener('resize', positionPanel);

  /* ---------- in-app tone + vibration ---------- */
  var audioCtx = null;
  function unlockAudio() {
    try {
      if (!audioCtx) {
        var AC = window.AudioContext || window.webkitAudioContext;
        if (AC) audioCtx = new AC();
      }
      if (audioCtx && audioCtx.state === 'suspended') audioCtx.resume();
    } catch (e) {}
  }
  document.addEventListener('pointerdown', unlockAudio, { passive: true });
  document.addEventListener('keydown', unlockAudio);

  function playTone() {
    if (!prefs.sound) return;
    try {
      unlockAudio();
      if (!audioCtx) return;
      var now = audioCtx.currentTime;
      [[880, 0], [1174.66, 0.12]].forEach(function (note) {
        var osc = audioCtx.createOscillator();
        var gain = audioCtx.createGain();
        osc.type = 'sine';
        osc.frequency.value = note[0];
        gain.gain.setValueAtTime(0.0001, now + note[1]);
        gain.gain.exponentialRampToValueAtTime(0.12, now + note[1] + 0.02);
        gain.gain.exponentialRampToValueAtTime(0.0001, now + note[1] + 0.32);
        osc.connect(gain); gain.connect(audioCtx.destination);
        osc.start(now + note[1]); osc.stop(now + note[1] + 0.36);
      });
    } catch (e) {}
  }
  function vibrateNow() {
    if (!prefs.vibrate) return;
    try { if (navigator.vibrate) navigator.vibrate([70, 40, 70]); } catch (e) {}
  }
  var lastAlertAt = 0;
  function alertNow() {
    if (document.visibilityState !== 'visible') return;
    var now = Date.now();
    if (now - lastAlertAt < 2500) return; /* collapse bursts */
    lastAlertAt = now;
    playTone();
    vibrateNow();
  }

  /* ---------- deep-link navigation ---------- */
  function applyNav(url) {
    var view = '', chat = '';
    try {
      var u = new URL(url, location.origin);
      view = u.searchParams.get('view') || '';
      chat = u.searchParams.get('chat') || '';
    } catch (e) { return; }
    if (!view && !chat) return;
    var tries = 0;
    var tick = function () {
      tries++;
      var navBtn = view ? document.querySelector('.ro-nav[data-view="' + view + '"]') : null;
      if (navBtn) navBtn.click();
      if (chat) {
        var chatBtn = document.querySelector('[data-chat-id="' + chat + '"]');
        if (chatBtn) { chatBtn.click(); return; }
        if (tries < 24) { setTimeout(tick, 500); return; }
      }
      if (!navBtn && tries < 24) setTimeout(tick, 500);
    };
    tick();
  }

  if ('serviceWorker' in navigator) {
    navigator.serviceWorker.addEventListener('message', function (event) {
      var data = event.data || {};
      if (data.type === 'aw-push') alertNow();
      if (data.type === 'aw-push-nav' && data.url) applyNav(data.url);
    });
  }

  /* ---------- delta poll (in-app alert backup when push is off) ---------- */
  var baseline = null;
  function snapshot(j) {
    if (!j || !j.ok) return null;
    if (isAdmin) {
      var s = j.stats || {};
      return { leads: Number(s.leads_new || 0), msgs: Number(s.messages_unread || 0), clients: Number(s.clients_total || 0) };
    }
    var unread = 0;
    (j.messages || []).forEach(function (m) { if (m.sender === 'team' && !Number(m.is_read)) unread++; });
    var projSig = (j.projects || []).map(function (p) { return p.id + ':' + p.progress + ':' + p.status; }).join(',');
    return { unread: unread, projSig: projSig, invoices: (j.invoices || []).length };
  }
  function pollDelta() {
    if (document.visibilityState !== 'visible') return;
    var path = isAdmin ? 'backend/api/admin.php?action=data' : 'backend/api/client.php?action=data';
    apiGet(path).then(function (j) {
      var snap = snapshot(j);
      if (!snap) return;
      if (baseline === null) { baseline = snap; return; }
      var changed = false;
      if (isAdmin) {
        changed = snap.leads > baseline.leads || snap.msgs > baseline.msgs || snap.clients > baseline.clients;
      } else {
        changed = snap.unread > baseline.unread || snap.projSig !== baseline.projSig || snap.invoices > baseline.invoices;
      }
      baseline = snap;
      if (changed) alertNow();
    }).catch(function () {});
  }

  /* ---------- init ---------- */
  renderState();
  applyNav(location.href);
  loadStatus().then(function () {
    return refreshSubscription();
  }).catch(function () {}).then(function () {
    renderState();
    syncPanel();
  });

  setTimeout(pollDelta, 4000);
  setInterval(pollDelta, 15000);

  window.AWPush = { enable: enablePush, disable: disablePush, alert: alertNow, isOn: isOn };
})();
