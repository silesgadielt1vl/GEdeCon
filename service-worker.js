// Service Worker para GEdeCon PWA (compatible con subcarpetas y hosting)
const CACHE_NAME = 'gedecon-static-v10';

// Solo recursos estáticos seguros (NUNCA cachear endpoints PHP con sesión ni logout.php)
const STATIC_ASSETS = [
  './offline.html',
  './css/style.css',
  './css/tutienda-theme.css',
  './js/theme.js',
  './js/pwa-register.js',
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

  // Navegación / páginas PHP: siempre red primero (nunca cachear sesiones)
  const isPhpOrNav =
    request.mode === 'navigate' ||
    url.pathname.endsWith('.php') ||
    url.pathname.endsWith('/');

  if (isPhpOrNav) {
    event.respondWith(
      fetch(request).catch(() => caches.match('./offline.html'))
    );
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
          .catch(() => cached);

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
