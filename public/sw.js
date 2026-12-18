/*
 * Mythos Library service worker.
 *
 * Privacy first: this worker ONLY caches versioned static files under /assets/ and /icons/
 * (CSS, JS, reader libraries, icons). Pages, covers, book files, and API responses are never
 * cached, so nothing private is ever stored by the worker and a locked library stays locked.
 */
const CACHE = 'mythos-static-v5';
const STATIC_PREFIXES = ['/assets/', '/icons/'];

self.addEventListener('install', () => {
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        const keys = await caches.keys();
        await Promise.all(keys.filter((key) => key !== CACHE).map((key) => caches.delete(key)));
        await self.clients.claim();
    })());
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    if (request.method !== 'GET') return;

    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;
    if (!STATIC_PREFIXES.some((prefix) => url.pathname.startsWith(prefix))) return;

    // Network first (fresh code after deploys); fall back to cache when offline or the network is slow/failing.
    event.respondWith((async () => {
        const cache = await caches.open(CACHE);
        try {
            const response = await fetch(request);
            if (response.ok && response.status === 200) {
                cache.put(request, response.clone()).catch(() => {});
            }
            return response;
        } catch (error) {
            const cached = await cache.match(request);
            if (cached) return cached;
            throw error;
        }
    })());
});
