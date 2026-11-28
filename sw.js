const CACHE_VERSION = 'v3';
const STATIC_CACHE = `deacons-static-${CACHE_VERSION}`;
const CONTENT_CACHE = `deacons-content-${CACHE_VERSION}`;
const API_CACHE = `deacons-api-${CACHE_VERSION}`;

const OFFLINE_URL = '/offline.html';
const CACHE_TIMESTAMP_HEADER = 'X-Deacons-Cached-At';

const MAX_STATIC_AGE_MS = 7 * 24 * 60 * 60 * 1000;
const MAX_CONTENT_AGE_MS = 24 * 60 * 60 * 1000;
const MAX_API_AGE_MS = 12 * 60 * 60 * 1000;

const PRECACHE_ASSETS = [
  OFFLINE_URL,
  '/assets/css/style.css',
  '/assets/js/main.js',
  '/assets/js/dynamic-dropdowns.js',
  '/assets/js/qr-scanner.js',
  '/assets/js/qrcode.min.js',
  '/assets/js/offline-sync.js',
  '/assets/images/logo.png',
  '/assets/images/icons/icon-192.png',
  '/assets/images/icons/apple-touch-icon-180.png'
];

// Sensitive routes and endpoints must NEVER be stored in shared SW HTTP caches.
const NEVER_CACHE_PATTERNS = [
  /\/authentication\//i,
  /\/login\.php/i,
  /\/logout\.php/i,
  /\/register\.php/i,
  /\/forgot-password\.php/i,
  /\/profile\.php/i,
  /\/admin\//i,
  /\/servant\//i,
  /\/parent\//i,
  /\/api\/scan_attendance/i,
  /\/api\/manage_points/i,
  /\/api\/export/i,
  /\/api\/notifications_api/i,
  /\/api\/v1\/auth\//i,
  /\/api\/v1\/admin\//i,
  /\/api\/v1\/sync\//i,
  /\/api\/v1\/devices\//i,
  /\/api\/v1\/web-push\//i,
  /\/student\/exams\.php/i,
  /\/student\/store\.php/i,
  /\/student\/card\.php/i,
  /\/student\/notifications\.php/i,
  /\/student\/attendance\.php/i,
  /\/student\/points\.php/i,
  /\/student\/index\.php/i,
  /\/app\/download\//i,
  /\/broadcasting\//i
];

// Explicitly allowlisted read-only educational pages (shared / non-sensitive).
const ALLOWLIST_PUBLIC_PAGES = [
  '/download-app',
  '/student/coptic_flashcards.php',
  '/student/books.php',
  '/student/courses.php'
];

// Explicitly allowlisted read-only public API endpoints.
const ALLOWLIST_PUBLIC_API = [
  '/api/liturgical/today',
  '/api/liturgical/synaxarium',
  '/api/hymns',
  '/api/v1/app/version-check',
  '/api/v1/app/releases'
];

function isNeverCached(url) {
  return NEVER_CACHE_PATTERNS.some((pattern) => pattern.test(url.pathname));
}

function isStaticAsset(url) {
  if (url.pathname.startsWith('/assets/')) {
    return true;
  }
  return /\.(css|js|png|jpg|jpeg|svg|gif|webp|ico|woff2?|ttf|json)$/i.test(url.pathname)
    && !url.pathname.startsWith('/api/');
}

function isAllowedPublicPage(url) {
  return ALLOWLIST_PUBLIC_PAGES.includes(url.pathname);
}

function isAllowedPublicApi(url) {
  return ALLOWLIST_PUBLIC_API.some((prefix) => url.pathname === prefix || url.pathname.startsWith(`${prefix}/`));
}

function isResponseExpired(response, maxAgeMs) {
  if (!response) {
    return true;
  }
  const cachedAt = Number(response.headers.get(CACHE_TIMESTAMP_HEADER) || '0');
  if (!cachedAt) {
    return false;
  }
  return (Date.now() - cachedAt) > maxAgeMs;
}

async function storeWithTimestamp(cacheName, request, networkResponse) {
  if (!networkResponse || !networkResponse.ok || networkResponse.type === 'opaque') {
    return;
  }
  const cacheControl = (networkResponse.headers.get('Cache-Control') || '').toLowerCase();
  if (cacheControl.includes('no-store') || cacheControl.includes('private')) {
    return;
  }
  const headers = new Headers(networkResponse.headers);
  headers.set(CACHE_TIMESTAMP_HEADER, String(Date.now()));
  const body = await networkResponse.clone().arrayBuffer();
  const stampedResponse = new Response(body, {
    status: networkResponse.status,
    statusText: networkResponse.statusText,
    headers
  });
  const cache = await caches.open(cacheName);
  await cache.put(request, stampedResponse);
}

self.addEventListener('install', (event) => {
  self.skipWaiting();
  event.waitUntil((async () => {
    const cache = await caches.open(STATIC_CACHE);
    await Promise.allSettled(
      PRECACHE_ASSETS.map(async (assetUrl) => {
        try {
          const response = await fetch(assetUrl, { cache: 'reload' });
          if (response.ok) {
            await storeWithTimestamp(STATIC_CACHE, assetUrl, response);
          }
        } catch (err) {
          // Skip transient install failure on individual optional files
        }
      })
    );
  })());
});

self.addEventListener('activate', (event) => {
  const validCaches = new Set([STATIC_CACHE, CONTENT_CACHE, API_CACHE]);
  event.waitUntil((async () => {
    const keys = await caches.keys();
    await Promise.all(
      keys.filter((key) => !validCaches.has(key)).map((key) => caches.delete(key))
    );
    await self.clients.claim();
  })());
});

self.addEventListener('message', (event) => {
  const payload = event.data || {};
  if (payload.type === 'SKIP_WAITING') {
    self.skipWaiting();
    return;
  }
  if (payload.type === 'CLEAR_PRIVATE_CACHE') {
    event.waitUntil(Promise.all([
      caches.delete(CONTENT_CACHE),
      caches.delete(API_CACHE)
    ]));
  }
});

self.addEventListener('fetch', (event) => {
  const { request } = event;
  if (request.method !== 'GET') {
    return;
  }

  const url = new URL(request.url);
  if (url.origin !== self.location.origin) {
    return;
  }

  if (isNeverCached(url)) {
    if (request.mode === 'navigate') {
      event.respondWith(
        fetch(request).catch(async () => {
          const fallback = await caches.match(OFFLINE_URL);
          return fallback || new Response('Offline', { status: 503, statusText: 'Offline' });
        })
      );
    }
    return;
  }

  // 1. Static Assets: Stale-while-revalidate within max age
  if (isStaticAsset(url)) {
    event.respondWith((async () => {
      const cache = await caches.open(STATIC_CACHE);
      const cached = await cache.match(request, { ignoreSearch: url.pathname.startsWith('/assets/') });
      const networkPromise = fetch(request).then(async (res) => {
        await storeWithTimestamp(STATIC_CACHE, request, res);
        return res;
      }).catch(() => null);

      if (cached && !isResponseExpired(cached, MAX_STATIC_AGE_MS)) {
        event.waitUntil(networkPromise);
        return cached;
      }

      const fresh = await networkPromise;
      return fresh || cached || Response.error();
    })());
    return;
  }

  // 2. Allowlisted Public Read-Only APIs: Network-first with TTL cache fallback
  if (isAllowedPublicApi(url)) {
    event.respondWith((async () => {
      const cache = await caches.open(API_CACHE);
      try {
        const res = await fetch(request);
        await storeWithTimestamp(API_CACHE, request, res);
        return res;
      } catch (err) {
        const cached = await cache.match(request);
        if (cached && !isResponseExpired(cached, MAX_API_AGE_MS)) {
          return cached;
        }
        return new Response(
          JSON.stringify({ status: 'offline', message: 'لا يوجد اتصال بالإنترنت حالياً.' }),
          { status: 503, headers: { 'Content-Type': 'application/json; charset=utf-8' } }
        );
      }
    })());
    return;
  }

  // 3. Allowlisted Public/Educational Navigation Pages: Network-first with cached fallback -> offline.html
  if (request.mode === 'navigate') {
    event.respondWith((async () => {
      try {
        const res = await fetch(request);
        if (isAllowedPublicPage(url)) {
          await storeWithTimestamp(CONTENT_CACHE, request, res);
        }
        return res;
      } catch (err) {
        if (isAllowedPublicPage(url)) {
          const cache = await caches.open(CONTENT_CACHE);
          const cached = await cache.match(request);
          if (cached && !isResponseExpired(cached, MAX_CONTENT_AGE_MS)) {
            return cached;
          }
        }
        const fallback = await caches.match(OFFLINE_URL);
        return fallback || new Response('Offline', { status: 503, statusText: 'Offline' });
      }
    })());
  }
});

// Web Push Notification handler (iOS 16.4+ Home Screen Web App & Desktop/Android Browsers)
self.addEventListener('push', (event) => {
  if (!event.data) {
    return;
  }
  let data = {};
  try {
    data = event.data.json();
  } catch (err) {
    data = { title: 'مدرسة الشهيد إسطفانوس', body: event.data.text() };
  }

  const title = data.title || 'مدرسة الشهيد إسطفانوس';
  const options = {
    body: data.body || data.message || 'يوجد تحديث جديد في تطبيق مدرسة الشمامسة',
    icon: data.icon || '/assets/images/icons/icon-192.png',
    badge: '/assets/images/icons/icon-192.png',
    dir: 'rtl',
    lang: 'ar',
    data: {
      url: data.url || '/'
    }
  };

  event.waitUntil(self.registration.showNotification(title, options));
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const targetUrl = (event.notification.data && event.notification.data.url) || '/';

  event.waitUntil((async () => {
    const clientList = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const client of clientList) {
      if ('focus' in client) {
        await client.focus();
        if ('navigate' in client) {
          await client.navigate(targetUrl);
        }
        return;
      }
    }
    if (self.clients.openWindow) {
      await self.clients.openWindow(targetUrl);
    }
  })());
});
