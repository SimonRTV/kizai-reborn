const CACHE_NAME = 'kizai-static-v2';
const OFFLINE_PAGE = '/offline.html';
const STATIC_ASSETS = [
    OFFLINE_PAGE,
    '/favicon.ico',
    '/favicon.svg',
    '/favicon-96x96.png',
    '/apple-touch-icon.png',
    '/web-app-manifest-192x192.png',
    '/web-app-manifest-512x512.png',
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME).then((cache) => cache.addAll(STATIC_ASSETS)),
    );
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((keys) =>
                Promise.all(
                    keys
                        .filter((key) => key !== CACHE_NAME)
                        .map((key) => caches.delete(key)),
                ),
            ),
    );
    self.clients.claim();
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    const url = new URL(request.url);

    if (request.method !== 'GET' || url.origin !== self.location.origin) {
        return;
    }

    // Pages are never cached (Inertia responses must stay fresh); the offline page is the fallback.
    if (request.mode === 'navigate') {
        event.respondWith(
            fetch(request).catch(() => caches.match(OFFLINE_PAGE)),
        );

        return;
    }

    const isVersionedAsset = url.pathname.startsWith('/build/');
    const isDeclaredStaticAsset = STATIC_ASSETS.includes(url.pathname);

    // Everything else (Inertia JSON, scans, private media files, the dynamic manifest) passes through.
    if (!isVersionedAsset && !isDeclaredStaticAsset) {
        return;
    }

    event.respondWith(
        caches.match(request).then(
            (cached) =>
                cached ??
                fetch(request).then((response) => {
                    if (response.ok) {
                        const copy = response.clone();
                        caches
                            .open(CACHE_NAME)
                            .then((cache) => cache.put(request, copy));
                    }

                    return response;
                }),
        ),
    );
});
