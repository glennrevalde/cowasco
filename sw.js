/* =====================================================================
   Service worker of the installed app (registered by assets/js/pwa.js, on https or localhost only).

   - Pages are never stored: every page holds private data (members, balances, receipts), so a page always comes
     from the server. When there is no connection, offline.html is shown in its place ("No internet connection").
   - Only the program's own styles, scripts, fonts and icons under assets/ are kept on the device, so pages open
     faster. A file whose address carries ?v= (its version) is taken from the device until the version changes.
   - Not touched at all, and handled by the browser as without this file: anything that is not a GET (forms sent,
     uploads, saves), downloads and exports (CSV, Excel, PDF, backups, attachments), the water forms' handlers,
     requests for other sites, and anything outside this folder.
   ===================================================================== */
'use strict';

const VERSION = '2026-12-10.1';
const SCOPE = self.registration.scope;                       // this folder, e.g. https://host/coop/
// Several systems can run on one address (localhost/coop, localhost/hris): every cache name carries this folder,
// so one system never removes another one's files.
const PREFIX = 'gsmart-pwa|' + SCOPE + '|';
const ASSETS_CACHE = PREFIX + 'assets|' + VERSION;
const OFFLINE_CACHE = PREFIX + 'offline|' + VERSION;
const OFFLINE_URL = new URL('offline.html', SCOPE).href;
const ASSETS_URL = new URL('assets/', SCOPE).href;

self.addEventListener('install', (event) => {
  event.waitUntil((async () => {
    const cache = await caches.open(OFFLINE_CACHE);
    await cache.add(new Request(OFFLINE_URL, { cache: 'reload' }));
    await self.skipWaiting();
  })());
});

self.addEventListener('activate', (event) => {
  event.waitUntil((async () => {
    const keep = [ASSETS_CACHE, OFFLINE_CACHE];
    for (const name of await caches.keys()) {
      if (name.startsWith(PREFIX) && !keep.includes(name)) await caches.delete(name);
    }
    await self.clients.claim();
  })());
});

/** A download or an export: left to the browser (and never answered with the offline page). */
function isDownload(url) {
  const path = url.pathname.toLowerCase();
  if (/\.(csv|xlsx?|pdf|zip|gz|sql|docx?|txt|json|xml|bak)$/.test(path)) return true;
  if (/download|export|backup/.test(path)) return true;
  if (path.includes('/water/process/')) return true;
  for (const [key, value] of url.searchParams) {
    const k = key.toLowerCase();
    const v = String(value).toLowerCase();
    if (/^(export|download|dl|format|backup|file|attachment|print_pdf)$/.test(k)) return true;
    if (/^(csv|xlsx?|pdf|zip|sql|gz|download|export|file|backup|attachment)$/.test(v)) return true;
    if (k === 'p' && /(export|download|backup)/.test(v)) return true;
  }
  return false;
}

/** A style, script, font or icon of the program under assets/ (the manual's pictures are left to the browser). */
function isAsset(url) {
  if (!url.href.startsWith(ASSETS_URL)) return false;
  const path = url.pathname.toLowerCase();
  if (path.includes('/assets/manual/')) return false;
  if (/\.(css|js|woff2?|ttf|otf|eot)$/.test(path)) return true;
  return /\/assets\/(icons|vendor)\//.test(path) && /\.(png|svg|ico|webp)$/.test(path);
}

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;                           // forms sent, uploads, saves
  if (req.headers.has('range')) return;                       // parts of a file
  const url = new URL(req.url);
  if (url.origin !== self.location.origin || !url.href.startsWith(SCOPE)) return;
  if (req.mode === 'navigate') {
    if (!isDownload(url)) event.respondWith(page(event));
    return;
  }
  if (isAsset(url)) event.respondWith(asset(event, url));
});

/** A page: always from the server; offline.html when the server cannot be reached. Nothing is stored. */
async function page(event) {
  try {
    return await fetch(event.request);
  } catch (e) {
    const offline = await caches.match(OFFLINE_URL, { cacheName: OFFLINE_CACHE });
    return offline || new Response(
      '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
      + '<title>No internet connection</title><p style="font:16px system-ui,sans-serif;padding:24px">No internet connection. '
      + '<button onclick="location.reload()">Try again</button></p>',
      { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } }
    );
  }
}

/** A program file under assets/: from the device when it is there, otherwise from the server (and kept). */
async function asset(event, url) {
  const cache = await caches.open(ASSETS_CACHE);
  const hit = await cache.match(event.request);
  const versioned = url.search !== '';
  if (hit) {
    // a file without a version is brought up to date in the background for the next time
    if (!versioned) event.waitUntil(refresh(cache, event.request, url).catch(() => {}));
    return hit;
  }
  return refresh(cache, event.request, url);
}

async function refresh(cache, request, url) {
  const res = await fetch(request);
  if (res && res.ok && res.type === 'basic') {
    const copy = res.clone();
    // the earlier versions of the same file (style.css?v=1 when ?v=2 arrives) are removed, so the cache does not grow
    for (const old of await cache.keys()) {
      const o = new URL(old.url);
      if (o.pathname === url.pathname && o.search !== url.search) await cache.delete(old);
    }
    await cache.put(request, copy);
  }
  return res;
}
