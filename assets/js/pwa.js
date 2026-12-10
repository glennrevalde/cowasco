/* =====================================================================
   The system as an app on a phone or computer (PWA).

   - Any element with data-pwa-install (the "Install app" button in the top bar, the "Install the app" box on the
     log-in page): when the browser offers the installation, its own install window opens; otherwise a window
     shows the steps for this browser (Chrome, Edge, Android, iPhone and iPad, Safari on a Mac) and, on an http://
     address other than localhost, that browsers install apps only from https or from localhost.
   - Elements with the class pwa-browser-only are hidden inside the installed app (html.pwa-app, set by the page
     head before anything is drawn: pwa_head() in app/helpers.php).
   - sw.js is registered on https and on localhost only, the only places browsers allow it.
   ===================================================================== */
(function () {
  'use strict';
  var cfg = window.GS_PWA = window.GS_PWA || {};
  var inFrame = false;
  try { inFrame = window.top !== window.self; } catch (e) { inFrame = true; }
  if (inFrame || cfg.started) return;                     // a form drawn inside another page's window (Add new)
  cfg.started = true;

  var base = String(cfg.base || '').replace(/\/+$/, '');
  var host = location.hostname;
  var isLocal = host === 'localhost' || host === '127.0.0.1' || host === '[::1]' || host === '::1' || /\.localhost$/.test(host);
  var isSecure = location.protocol === 'https:' || isLocal;

  // ---------------------------------------------------------------- the service worker
  if (isSecure && 'serviceWorker' in navigator) {
    var register = function () {
      navigator.serviceWorker.register(base + '/sw.js', { scope: base + '/' }).catch(function () { /* the pages still work without it */ });
    };
    if (document.readyState === 'complete') register(); else window.addEventListener('load', register);
  }

  // ---------------------------------------------------------------- the browser's own install window
  window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); cfg.prompt = e; });
  window.addEventListener('appinstalled', function () { cfg.prompt = null; remember(); close(); });

  function remember() { try { localStorage.setItem('gsPwaInstalled', '1'); } catch (e) { /* storage off */ } }
  function installedBefore() { try { return localStorage.getItem('gsPwaInstalled') === '1'; } catch (e) { return false; } }

  document.addEventListener('click', function (e) {
    var t = e.target && e.target.closest ? e.target.closest('[data-pwa-install]') : null;
    if (!t) return;
    e.preventDefault();
    install(t);
  });

  function install(trigger) {
    var p = cfg.prompt;
    if (p && typeof p.prompt === 'function') {
      cfg.prompt = null;                                    // the browser lets each offer be used once
      try {
        var shown = p.prompt();
        if (p.userChoice && p.userChoice.then) {
          p.userChoice.then(function (r) { if (r && r.outcome === 'accepted') remember(); }).catch(function () {});
        }
        if (shown && shown.catch) shown.catch(function () { showSteps(trigger); });
        return;
      } catch (err) { /* already used: the steps instead */ }
    }
    showSteps(trigger);
  }

  // ---------------------------------------------------------------- which browser this is
  var ua = navigator.userAgent || '';
  var isIOS = /iPad|iPhone|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  var isAndroid = /Android/i.test(ua);
  var isSamsung = /SamsungBrowser/i.test(ua);
  var isEdge = /Edg(e|A|iOS)?\//.test(ua);
  var isFirefox = /Firefox\/|FxiOS/.test(ua);
  var isOpera = /OPR\/|Opera/.test(ua);
  var isMacSafari = !isIOS && /Macintosh/.test(ua) && /Safari\//.test(ua) && !/Chrome|Chromium|CriOS|Edg|OPR|Firefox/.test(ua);

  function browserKey() {
    if (isIOS) return 'ios';
    if (isAndroid) {
      if (isSamsung) return 'samsung';
      if (isEdge) return 'edgeAndroid';
      if (isFirefox) return 'firefoxAndroid';
      return 'android';
    }
    if (isEdge) return 'edge';
    if (isFirefox) return 'firefox';
    if (isMacSafari) return 'safari';
    return 'chrome';                                        // Chrome, and the browsers built on it (Opera, Brave, Vivaldi)
  }

  var STEPS = {
    chrome: {
      title: isOpera ? 'Opera, Brave and other Chrome-based browsers' : 'Chrome on a computer',
      steps: [
        'At the right end of the address bar, click the <b>install</b> icon (a screen with a small arrow). Not there? Open the menu <b>&#8942;</b>, then <b>Cast, save, and share</b> &gt; <b>Install page as app</b>.',
        'Click <b>Install</b>. The app opens in its own window, with its icon on the desktop and in the Start menu (Applications on a Mac).'
      ]
    },
    edge: {
      title: 'Microsoft Edge on a computer',
      steps: [
        'Click the <b>app available</b> icon at the right end of the address bar, or open the menu <b>&hellip;</b>, then <b>Apps</b> &gt; <b>Install this site as an app</b>.',
        'Click <b>Install</b>. The app opens in its own window; Edge offers to pin it to the taskbar and the Start menu.'
      ]
    },
    android: {
      title: 'Chrome on Android',
      steps: [
        'Tap the menu <b>&#8942;</b> at the top right.',
        'Tap <b>Install app</b>. On some phones it reads <b>Add to Home screen</b>, then <b>Install</b>.',
        'The app\'s icon is put on the Home screen and in the app list. Open the app from there.'
      ]
    },
    samsung: {
      title: 'Samsung Internet',
      steps: [
        'Tap the menu <b>&#8801;</b> at the bottom right.',
        'Tap <b>Add page to</b>, then <b>Home screen</b>, then <b>Add</b>.',
        'Open the app from its icon on the Home screen.'
      ]
    },
    edgeAndroid: {
      title: 'Microsoft Edge on Android',
      steps: [
        'Tap the menu <b>&hellip;</b> at the bottom.',
        'Tap <b>Add to phone</b>, then <b>Install</b>.',
        'Open the app from its icon on the Home screen.'
      ]
    },
    firefoxAndroid: {
      title: 'Firefox on Android',
      steps: [
        'Tap the menu <b>&#8942;</b>.',
        'Tap <b>Add app to Home screen</b> (or <b>Install</b>), then <b>Add</b>.',
        'Open the app from its icon on the Home screen.'
      ]
    },
    ios: {
      title: 'iPhone or iPad',
      steps: [
        'Open this page in <b>Safari</b>. Chrome and Edge on an iPhone can do it too, from their <b>Share</b> button.',
        'Tap the <b>Share</b> button (a square with an arrow pointing up). Not there? Tap <b>&middot;&middot;&middot;</b> first.',
        'Scroll down and tap <b>Add to Home Screen</b>.',
        'Tap <b>Add</b>. Open the app from its icon on the Home Screen.'
      ]
    },
    safari: {
      title: 'Safari on a Mac',
      steps: [
        'Click <b>File</b> &gt; <b>Add to Dock</b> (macOS Sonoma or newer).',
        'Click <b>Add</b>. The app opens from the Dock in its own window.'
      ]
    },
    firefox: {
      title: 'Firefox on a computer',
      steps: [
        'Firefox on a computer does not install apps. Open this page in <b>Chrome</b> or <b>Edge</b> and click <b>Install app</b> there.'
      ]
    }
  };
  var ORDER = ['chrome', 'edge', 'android', 'ios', 'samsung', 'edgeAndroid', 'firefoxAndroid', 'safari', 'firefox'];

  // ---------------------------------------------------------------- the steps window
  var CSS = ''
    + '.pwa-back{position:fixed;inset:0;z-index:2050;display:flex;align-items:center;justify-content:center;padding:16px;'
    + 'background:rgba(17,24,39,.46);backdrop-filter:blur(2px);-webkit-backdrop-filter:blur(2px);opacity:0;transition:opacity .16s ease}'
    + '.pwa-back.is-open{opacity:1}'
    + '.pwa-dlg{width:min(520px,100%);max-height:calc(100vh - 32px);max-height:calc(100dvh - 32px);display:flex;flex-direction:column;background:#fff;color:#1f2933;border-radius:14px;'
    + 'border:1px solid #dfe3e9;box-shadow:0 1px 0 rgba(255,255,255,.9) inset,0 24px 48px -18px rgba(15,23,42,.45),0 4px 10px rgba(15,23,42,.08);'
    + 'transform:translateY(8px) scale(.98);transition:transform .18s cubic-bezier(.16,1,.3,1);'
    + 'font-family:"Segoe UI Variable Text","Segoe UI",system-ui,-apple-system,"Helvetica Neue",Arial,sans-serif;font-size:.92rem;text-align:left}'
    + '.pwa-back.is-open .pwa-dlg{transform:none}'
    + '.pwa-head{display:flex;align-items:center;gap:.8rem;padding:1rem 1.15rem .6rem}'
    + '.pwa-head img{flex:0 0 42px;width:42px;height:42px;border-radius:11px;box-shadow:0 2px 6px rgba(11,94,215,.3)}'
    + '.pwa-title{margin:0;font-size:1.05rem;font-weight:650;line-height:1.25}'
    + '.pwa-name{font-size:.8rem;color:#6b7280;margin-top:.1rem}'
    + '.pwa-x{margin-left:auto;align-self:flex-start;appearance:none;border:0;background:transparent;width:32px;height:32px;border-radius:8px;'
    + 'font-size:1.35rem;line-height:1;color:#6b7280;cursor:pointer}'
    + '.pwa-x:hover{background:#f1f3f6;color:#1f2933}'
    + '.pwa-x:focus-visible,.pwa-btn:focus-visible,.pwa-more summary:focus-visible{outline:2px solid rgba(13,110,253,.55);outline-offset:2px}'
    + '.pwa-body{padding:.2rem 1.15rem 1rem;line-height:1.5;color:#374151;overflow:auto}'
    + '.pwa-lead{margin:0 0 .8rem}'
    + '.pwa-note{border-radius:10px;padding:.65rem .8rem;margin:0 0 .85rem;font-size:.86rem;background:#eef4ff;border:1px solid #cfe0ff;color:#173f7a}'
    + '.pwa-note.is-warn{background:#fff8e6;border-color:#f3dca0;color:#5f4300}'
    + '.pwa-note b{color:inherit}'
    + '.pwa-h{margin:0 0 .3rem;font-size:.92rem;font-weight:650;color:#1f2933}'
    + '.pwa-steps{margin:0 0 .2rem;padding-left:1.35rem}'
    + '.pwa-steps li{padding:.12rem 0 .42rem .2rem}'
    + '.pwa-steps li::marker{color:#0b5ed7;font-weight:700}'
    + '.pwa-steps b{font-weight:650;color:#1f2933}'
    + '.pwa-more{margin-top:.6rem;border-top:1px solid #ebeef2;padding-top:.65rem}'
    + '.pwa-more summary{cursor:pointer;color:#0b5ed7;font-weight:600;border-radius:6px;width:max-content;max-width:100%}'
    + '.pwa-more .pwa-h{margin-top:.85rem}'
    + '.pwa-foot{display:flex;justify-content:flex-end;gap:.5rem;padding:.8rem 1.15rem 1rem;border-top:1px solid #ebeef2;background:#fbfcfd;border-radius:0 0 14px 14px}'
    + '.pwa-btn{appearance:none;border:1px solid #0b5ed7;border-radius:8px;padding:.5rem 1rem;font:inherit;font-weight:600;cursor:pointer;min-width:96px;color:#fff;'
    + 'background:linear-gradient(180deg,#2f82ff,#0b5ed7);box-shadow:0 1px 0 rgba(255,255,255,.3) inset,0 2px 4px rgba(13,110,253,.3);transition:background-color .12s,transform .05s}'
    + '.pwa-btn:hover{background:linear-gradient(180deg,#1f76f7,#0a53c1)}'
    + '.pwa-btn:active{transform:translateY(1px)}'
    + '@media (max-width:575.98px){.pwa-back{align-items:flex-end;padding:0}'
    + '.pwa-dlg{width:100%;border-radius:16px 16px 0 0;max-height:90vh;max-height:90dvh;border-bottom:0}'
    + '.pwa-foot{border-radius:0;padding-bottom:calc(1rem + env(safe-area-inset-bottom,0px))}.pwa-btn{flex:1 1 0;padding:.65rem 1rem}}'
    + '@media (prefers-reduced-motion:reduce){.pwa-back,.pwa-dlg{transition:none}}'
    + '@media print{.pwa-back{display:none!important}}';

  function esc(t) {
    return String(t == null ? '' : t).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function block(key, headingTag) {
    var s = STEPS[key];
    return '<' + headingTag + ' class="pwa-h">' + esc(s.title) + '</' + headingTag + '>'
      + '<ol class="pwa-steps">' + s.steps.map(function (li) { return '<li>' + li + '</li>'; }).join('') + '</ol>';
  }

  var back = null, lastFocus = null;

  function close() {
    if (!back) return;
    var b = back;
    back = null;
    document.removeEventListener('keydown', onKey, true);
    b.classList.remove('is-open');
    setTimeout(function () { if (b.parentNode) b.parentNode.removeChild(b); }, 180);
    if (lastFocus && lastFocus.focus) { try { lastFocus.focus(); } catch (e) { /* gone */ } }
  }

  function onKey(e) {
    if (!back) return;
    if (e.key === 'Escape') { e.preventDefault(); close(); return; }
    if (e.key === 'Tab') {                                  // keep the keyboard inside the window
      var f = back.querySelectorAll('button, summary, a[href]');
      if (!f.length) return;
      var first = f[0], last = f[f.length - 1];
      if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    }
  }

  function showSteps(trigger) {
    if (back) return;
    if (!document.getElementById('pwa-style')) {
      var st = document.createElement('style');
      st.id = 'pwa-style';
      st.textContent = CSS;
      (document.head || document.documentElement).appendChild(st);
    }
    lastFocus = trigger || document.activeElement;
    var key = browserKey();
    var name = cfg.name || document.title;
    var html = '';
    html += '<p class="pwa-lead">Install the system on this device: it gets its own icon and opens full screen in its own window, without the browser\'s address bar.</p>';
    if (installedBefore()) {
      html += '<div class="pwa-note">The app was installed from this browser before. If it is still on this device, open it from its icon on the Home Screen, the desktop, the Start menu or the app list.</div>';
    }
    if (!isSecure) {
      html += '<div class="pwa-note is-warn"><b>Installing needs https or localhost.</b> This address starts with <b>http://</b> and is not secure, so browsers do not install the app from it. '
        + 'Ask your system administrator to open the system with an <b>https://</b> address, or install it on the server computer itself from <b>http://localhost</b>. '
        + 'Until then, Chrome on a computer can still give it an icon and a window of its own: menu <b>&#8942;</b> &gt; <b>Cast, save, and share</b> &gt; <b>Create shortcut</b> (in newer versions <b>Install page as app</b>), and tick <b>Open as window</b> if it is offered.</div>';
    }
    html += block(key, 'h3');
    html += '<details class="pwa-more"><summary>Steps for other browsers</summary>'
      + ORDER.filter(function (k) { return k !== key; }).map(function (k) { return block(k, 'h4'); }).join('')
      + '</details>';

    back = document.createElement('div');
    back.className = 'pwa-back';
    back.innerHTML = '<div class="pwa-dlg" role="dialog" aria-modal="true" aria-labelledby="pwaTitle">'
      + '<div class="pwa-head">' + (cfg.icon ? '<img src="' + esc(cfg.icon) + '" alt="">' : '')
      + '<div><h2 class="pwa-title" id="pwaTitle">Install the app</h2><div class="pwa-name">' + esc(name) + '</div></div>'
      + '<button type="button" class="pwa-x" data-pwa-close aria-label="Close">&times;</button></div>'
      + '<div class="pwa-body">' + html + '</div>'
      + '<div class="pwa-foot"><button type="button" class="pwa-btn" data-pwa-close>Close</button></div></div>';
    back.addEventListener('click', function (e) {
      if (e.target === back || (e.target.closest && e.target.closest('[data-pwa-close]'))) close();
    });
    document.body.appendChild(back);
    document.addEventListener('keydown', onKey, true);
    // the next frame, so the window fades in
    requestAnimationFrame(function () { if (back) back.classList.add('is-open'); });
    var ok = back.querySelector('.pwa-btn');
    if (ok) ok.focus();
  }

  // for the tests and the console: GS_PWA.steps() opens the steps window
  cfg.steps = function () { showSteps(null); };
})();
