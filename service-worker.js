// Service Worker para GEdeCon PWA (compatible con subcarpetas y hosting)
const CACHE_NAME = 'gedecon-static-v12';
const ASSET_VER = '20261218a';

// Solo recursos estáticos seguros (NUNCA cachear endpoints PHP con sesión ni logout.php)
const STATIC_ASSETS = [
  './offline.html',
  './css/style.css?v=' + ASSET_VER,
  './css/tutienda-theme.css?v=' + ASSET_VER,
  './js/theme.js?v=' + ASSET_VER,
  './js/pwa-register.js?v=' + ASSET_VER,
  './images/icon-96x96.png',
  './images/icon-192x192.png',
  './images/icon-512x512.png'
];

const STATIC_EXT_REGEX = /\.(css|js|png|jpg|jpeg|gif|svg|webp|ico|ttf|woff|woff2)$/i;

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE_NAME).then((cache) => {
      return Promise.all(
        STATIC_ASSETS.map((asset) =>
          cache.add(new Request(asset, { cache: 'reload' })).catch(() => null)
        )
      );
    })
  );
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((cacheNames) =>
      Promise.all(
        cacheNames
          .filter((name) => name !== CACHE_NAME)
          .map((name) => caches.delete(name))
      )
    )
  );
  self.clients.claim();
});

self.addEventListener('fetch', (event) => {
  const { request } = event;
  const url = new URL(request.url);

  // Ignorar peticiones que no sean GET o de otro origen
  if (request.method !== 'GET' || url.origin !== self.location.origin) {
    return;
  }

  // Endpoints de chequeo / API: nunca responder offline.html (evita recarga infinita en ping.php)
  if (url.pathname.endsWith('/ping.php') || url.pathname.indexOf('/api/') !== -1) {
    event.respondWith(
      fetch(request).catch(() =>
        new Response(JSON.stringify({ status: 'offline', ok: false }), {
          status: 503,
          headers: { 'Content-Type': 'application/json; charset=utf-8' }
        })
      )
    );
    return;
  }

  // Navegación principal (HTML/PHP): red primero y fallback offline.html SOLO en navigate
  if (request.mode === 'navigate') {
    event.respondWith(
      fetch(request).catch(() => caches.match('./offline.html'))
    );
    return;
  }

  // Otras peticiones .php (subrecursos): siempre red sin cachear
  if (url.pathname.endsWith('.php') || url.pathname.endsWith('/')) {
    return;
  }

  // Recursos estáticos: stale-while-revalidate
  if (STATIC_EXT_REGEX.test(url.pathname)) {
    event.respondWith(
      caches.match(request).then((cached) => {
        const networkPromise = fetch(request)
          .then((fresh) => {
            if (fresh && fresh.ok && fresh.status === 200) {
              const copy = fresh.clone();
              caches.open(CACHE_NAME).then((cache) => cache.put(request, copy));
            }
            return fresh;
          })
          .catch(() => cached || caches.match(request, { ignoreSearch: true }));

        return cached || networkPromise;
      })
    );
  }
});

self.addEventListener('message', (event) => {
  if (event.data && event.data.type === 'SKIP_WAITING') {
    self.skipWaiting();
  }
});
