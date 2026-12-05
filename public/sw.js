/*
 * Service Worker لموقع FreshMarket: يجعل الموقع يُفتح ويعمل دون إنترنت بعد أول زيارة.
 *
 * - صفحات الموقع (HTML): من الشبكة أولاً، وعند انقطاعها من النسخة المحفوظة.
 * - ملفات البناء /build/* (أسماؤها فيها بصمة المحتوى فلا تتغير): من الذاكرة أولاً.
 * - الرسومات والأيقونات والخطوط: من الذاكرة فوراً، وتُحدَّث في الخلفية.
 * - /api/*: من الشبكة دائماً ولا تُحفظ أبداً. بيانات البيع دون اتصال في IndexedDB، لا هنا.
 *
 * غيّر VERSION عند تغيير هذا الملف فقط، أما تحديثات الموقع العادية فتصل تلقائياً.
 */
const VERSION = 'v1';
const SHELL = `fm-shell-${VERSION}`;
const ASSETS = `fm-assets-${VERSION}`;
const STATIC = `fm-static-${VERSION}`;
const KEEP = [SHELL, ASSETS, STATIC];

const STATIC_FILES = [
  '/manifest.webmanifest',
  '/favicon.svg',
  '/icons/icon-192.png',
  '/icons/icon-512.png',
  '/illus/tomato.svg', '/illus/cucumber.svg', '/illus/potato.svg', '/illus/onion.svg', '/illus/zucchini.svg',
  '/illus/eggplant.svg', '/illus/pepper.svg', '/illus/carrot.svg', '/illus/lemon.svg', '/illus/garlic.svg',
  '/illus/banana.svg', '/illus/apple.svg', '/illus/orange.svg', '/illus/grapes.svg', '/illus/strawberry.svg',
  '/illus/watermelon.svg', '/illus/mango.svg', '/illus/mint.svg', '/illus/parsley.svg', '/illus/lettuce.svg',
];

/** ملفات البناء الحالية من manifest.json الذي يكتبه Vite (JS و CSS لكل مدخل). */
async function buildFiles() {
  try {
    const res = await fetch('/build/manifest.json', { cache: 'no-store' });
    if (!res.ok) return [];
    const manifest = await res.json();
    const files = new Set();
    for (const entry of Object.values(manifest)) {
      if (entry.file) files.add(`/build/${entry.file}`);
      for (const css of entry.css ?? []) files.add(`/build/${css}`);
    }
    return [...files];
  } catch {
    return [];
  }
}

self.addEventListener('install', (event) => {
  event.waitUntil(
    (async () => {
      const shell = await caches.open(SHELL);
      await shell.add(new Request('/', { cache: 'reload' }));
      await (await caches.open(STATIC)).addAll(STATIC_FILES).catch(() => {});
      await (await caches.open(ASSETS)).addAll(await buildFiles()).catch(() => {});
      await self.skipWaiting();
    })(),
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    (async () => {
      for (const key of await caches.keys()) {
        if (key.startsWith('fm-') && !KEEP.includes(key)) await caches.delete(key);
      }
      await self.clients.claim();
    })(),
  );
});

self.addEventListener('fetch', (event) => {
  const request = event.request;
  if (request.method !== 'GET') return;
  const url = new URL(request.url);

  // الخطوط من Google: تُحفظ بعد أول تحميل
  if (url.hostname === 'fonts.googleapis.com' || url.hostname === 'fonts.gstatic.com') {
    event.respondWith(staleWhileRevalidate(request, STATIC));
    return;
  }
  if (url.origin !== self.location.origin) return;
  // صور المنتجات: اسم كل صورة فريد عند الرفع، فالنسخة المحفوظة صحيحة دائماً وتظهر في نقطة البيع دون اتصال
  if (url.pathname.startsWith('/storage/products/')) {
    event.respondWith(cacheFirst(request, STATIC));
    return;
  }
  if (url.pathname.startsWith('/api/') || url.pathname.startsWith('/storage/') || url.pathname === '/sw.js') return;

  // صفحات الموقع: كلها نفس صفحة React، فالنسخة المحفوظة من "/" تكفي لأي عنوان دون اتصال
  if (request.mode === 'navigate') {
    event.respondWith(
      (async () => {
        try {
          const fresh = await fetch(request);
          if (fresh.ok) (await caches.open(SHELL)).put('/', fresh.clone());
          return fresh;
        } catch {
          return (await caches.match('/', { cacheName: SHELL })) ?? Response.error();
        }
      })(),
    );
    return;
  }

  if (url.pathname.startsWith('/build/')) {
    event.respondWith(cacheFirst(request, ASSETS));
    return;
  }

  if (url.pathname.startsWith('/illus/') || url.pathname.startsWith('/icons/') || url.pathname === '/favicon.svg' || url.pathname === '/manifest.webmanifest') {
    event.respondWith(staleWhileRevalidate(request, STATIC));
  }
});

// يقرأ manifest.json الذي يكتبه Vite ويحفظ كل ملفات البناء (JS و CSS) غير المحفوظة بعد
self.addEventListener('message', (event) => {
  if (event.data?.type !== 'precache-build') return;
  event.waitUntil(
    (async () => {
      try {
        const res = await fetch('/build/manifest.json', { cache: 'no-store' });
        if (!res.ok) return;
        const manifest = await res.json();
        const files = new Set();
        for (const entry of Object.values(manifest)) {
          if (entry.file) files.add(`/build/${entry.file}`);
          for (const css of entry.css ?? []) files.add(`/build/${css}`);
        }
        const cache = await caches.open(ASSETS);
        for (const file of files) {
          if (!(await cache.match(file))) {
            const r = await fetch(file);
            if (r.ok) await cache.put(file, r);
          }
        }
      } catch {
        // دون اتصال: نحاول في الفتح القادم
      }
    })(),
  );
});

async function cacheFirst(request, cacheName) {
  const cached = await caches.match(request, { cacheName });
  if (cached) return cached;
  const response = await fetch(request);
  if (response.ok) (await caches.open(cacheName)).put(request, response.clone());
  return response;
}

async function staleWhileRevalidate(request, cacheName) {
  const cache = await caches.open(cacheName);
  const cached = await cache.match(request);
  const network = fetch(request)
    .then((response) => {
      if (response.ok || response.type === 'opaque') cache.put(request, response.clone());
      return response;
    })
    .catch(() => undefined);
  return cached ?? (await network) ?? Response.error();
}
