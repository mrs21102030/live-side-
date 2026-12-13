/* AutoWebix PWA — service-worker registration + install UI (workstream F).
   Loaded on every page (public, auth, dashboards). Self-contained: injects
   its own styles + instructions modal; binds any [data-aw-install] button.
   Internal navigation stays in-app: this script never opens new windows. */
(function () {
  'use strict';

  /* ---------- standalone detection ---------- */
  function isStandalone() {
    try {
      if (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) return true;
    } catch (e) {}
    return window.navigator.standalone === true; /* iOS Safari */
  }

  function isIOS() {
    var ua = window.navigator.userAgent || '';
    if (/iPhone|iPad|iPod/i.test(ua)) return true;
    /* iPadOS 13+ reports as MacIntel with touch */
    return window.navigator.platform === 'MacIntel' && window.navigator.maxTouchPoints > 1;
  }

  /* ---------- styles (injected once) ---------- */
  var css =
    '@media (display-mode: standalone){[data-aw-install]{display:none!important}}' +
    '.aw-pwa-hidden{display:none!important}' +
    '.aw-pwa-footer-link{display:inline-flex;align-items:center;gap:6px;margin-top:6px;padding:0;background:none;border:0;cursor:pointer;font:inherit;font-size:13px;color:#7dd3fc;text-decoration:none}' +
    '.aw-pwa-footer-link:hover{color:#bae6fd;text-decoration:underline}' +
    '.aw-pwa-overlay{position:fixed;inset:0;z-index:99999;background:rgba(3,6,16,.72);display:flex;align-items:center;justify-content:center;padding:18px}' +
    '.aw-pwa-modal{background:#0B1328;color:#E2E8F0;border:1px solid rgba(125,211,252,.25);border-radius:18px;max-width:420px;width:100%;padding:26px 24px 22px;box-shadow:0 24px 60px rgba(0,0,0,.55);font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}' +
    '.aw-pwa-modal h3{margin:0 0 4px;font-size:19px;color:#fff}' +
    '.aw-pwa-modal p{margin:0 0 14px;font-size:13.5px;color:#94A3B8;line-height:1.55}' +
    '.aw-pwa-steps{margin:0 0 16px;padding:0;list-style:none;counter-reset:awstep}' +
    '.aw-pwa-steps li{position:relative;padding:9px 0 9px 40px;font-size:14px;line-height:1.5;color:#E2E8F0;border-bottom:1px solid rgba(148,163,184,.14)}' +
    '.aw-pwa-steps li:last-child{border-bottom:0}' +
    '.aw-pwa-steps li::before{counter-increment:awstep;content:counter(awstep);position:absolute;left:0;top:8px;width:26px;height:26px;border-radius:50%;background:linear-gradient(135deg,#0450F5,#0EBEF6);color:#fff;font-size:13px;font-weight:700;display:flex;align-items:center;justify-content:center}' +
    '.aw-pwa-steps .aw-ur{display:block;font-size:12.5px;color:#7dd3fc;margin-top:2px}' +
    '.aw-pwa-close{width:100%;padding:11px;border:0;border-radius:12px;background:linear-gradient(135deg,#0450F5,#0EBEF6);color:#fff;font-size:14px;font-weight:600;cursor:pointer}' +
    '.aw-pwa-close:hover{filter:brightness(1.12)}';
  var styleEl = document.createElement('style');
  styleEl.id = 'aw-pwa-style';
  styleEl.textContent = css;
  (document.head || document.documentElement).appendChild(styleEl);

  /* ---------- service worker registration ---------- */
  if ('serviceWorker' in navigator) {
    var register = function () {
      try {
        navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(function () {
          /* registration is best-effort (e.g. plain http preview) — stay silent */
        });
      } catch (e) { /* never break the page over PWA */ }
    };
    if (document.readyState === 'complete') register();
    else window.addEventListener('load', register);
  }

  /* ---------- install prompt capture ---------- */
  var deferredPrompt = null;
  window.addEventListener('beforeinstallprompt', function (e) {
    e.preventDefault();
    deferredPrompt = e;
    refreshButtons();
  });
  window.addEventListener('appinstalled', function () {
    deferredPrompt = null;
    hideInstallUI();
  });

  function hideInstallUI() {
    var els = document.querySelectorAll('[data-aw-install]');
    for (var i = 0; i < els.length; i++) els[i].classList.add('aw-pwa-hidden');
  }
  function refreshButtons() {
    if (isStandalone()) { hideInstallUI(); return; }
    var els = document.querySelectorAll('[data-aw-install]');
    for (var i = 0; i < els.length; i++) els[i].classList.remove('aw-pwa-hidden');
  }

  /* ---------- instructions modal (iOS + fallback) ---------- */
  function stepsHTML() {
    if (isIOS()) {
      return '<li>Tap the <strong>Share</strong> button in Safari.</li>' +
        '<li>Choose <strong>&ldquo;Add to Home Screen&rdquo;</strong>.</li>' +
        '<li>Tap <strong>Add</strong> — the AutoWebix app icon will appear on your home screen.</li>';
    }
    return '<li>Open your browser menu (the <strong>&#8942;</strong> or <strong>&#9776;</strong> button).</li>' +
      '<li>Choose <strong>&ldquo;Install app&rdquo;</strong> or <strong>&ldquo;Add to Home Screen&rdquo;</strong>.</li>' +
      '<li>Confirm with <strong>Install</strong> — AutoWebix will open like a normal app.</li>';
  }

  var overlay = null;
  function closeModal() {
    if (overlay && overlay.parentNode) overlay.parentNode.removeChild(overlay);
    overlay = null;
    document.removeEventListener('keydown', onEsc);
  }
  function onEsc(e) { if (e.key === 'Escape') closeModal(); }

  function openModal() {
    closeModal();
    overlay = document.createElement('div');
    overlay.className = 'aw-pwa-overlay';
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.setAttribute('aria-label', 'Install the AutoWebix app');
    overlay.innerHTML =
      '<div class="aw-pwa-modal">' +
      '<h3>Install the AutoWebix App</h3>' +
      '<p>Once installed, your dashboard opens in one tap — just like a real app, no browser needed.</p>' +
      '<ol class="aw-pwa-steps">' + stepsHTML() + '</ol>' +
      '<button type="button" class="aw-pwa-close">Got it</button>' +
      '</div>';
    overlay.addEventListener('click', function (e) { if (e.target === overlay) closeModal(); });
    overlay.querySelector('.aw-pwa-close').addEventListener('click', closeModal);
    document.addEventListener('keydown', onEsc);
    document.body.appendChild(overlay);
  }

  function requestInstall() {
    if (isStandalone()) { hideInstallUI(); return; }
    if (deferredPrompt) {
      var promptEvent = deferredPrompt;
      deferredPrompt = null;
      try {
        promptEvent.prompt();
        if (promptEvent.userChoice && promptEvent.userChoice.then) {
          promptEvent.userChoice.then(function () { refreshButtons(); }).catch(function () { openModal(); });
        }
      } catch (e) { openModal(); }
      return;
    }
    /* No native prompt (iOS Safari, or criteria pending): never a dead button. */
    openModal();
  }

  /* ---------- bind buttons (delegated) ---------- */
  document.addEventListener('click', function (e) {
    var t = e.target;
    while (t && t !== document) {
      if (t.hasAttribute && t.hasAttribute('data-aw-install')) {
        e.preventDefault();
        requestInstall();
        return;
      }
      t = t.parentNode;
    }
  });

  /* ---------- discreet footer install link (public pages) ---------- */
  function injectFooterLink() {
    if (isStandalone()) return;
    var box = document.querySelector('.site-footer-two__copyright');
    if (!box || box.querySelector('[data-aw-install]')) return;
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'aw-pwa-footer-link';
    btn.setAttribute('data-aw-install', '');
    btn.innerHTML =
      '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>' +
      '<span>Install the AutoWebix App</span>';
    box.appendChild(btn);
  }

  function init() {
    if (isStandalone()) {
      document.body.classList.add('aw-standalone');
      hideInstallUI();
      return;
    }
    refreshButtons();
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();

  /* Small public API (used by tests + future UI). */
  window.AWInstall = {
    request: requestInstall,
    openInstructions: openModal,
    isStandalone: isStandalone,
    hasNativePrompt: function () { return !!deferredPrompt; }
  };
})();
