/*
 * Mythos Library service worker.
 *
 * Privacy first: this worker ONLY caches versioned static files under /assets/ and /icons/
 * (CSS, JS, reader libraries, icons). HTML pages, covers, book files, and API responses are
 * never cached by the service worker so a locked library always stays locked.
 *
 * Also handles PWA Web Share Target (POST /share-target) by temporarily handing shared ebook
 * files into IndexedDB and redirecting to /manage?shared=1 (which remains behind your 6-digit PIN).
 */
const CACHE = 'mythos-static-v12';
const STATIC_PREFIXES = ['/assets/', '/icons/'];
const OFFLINE_DB_NAME = 'mythos-offline-v1';
const OFFLINE_DB_VERSION = 1;
const STORE_SHARE = 'share_queue';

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

function openOfflineDb() {
    return new Promise((resolve, reject) => {
        const req = self.indexedDB.open(OFFLINE_DB_NAME, OFFLINE_DB_VERSION);
        req.onupgradeneeded = () => {
            const db = req.result;
            if (!db.objectStoreNames.contains('books')) {
                db.createObjectStore('books', { keyPath: 'key' });
            }
            if (!db.objectStoreNames.contains('pending_progress')) {
                db.createObjectStore('pending_progress', { keyPath: 'key' });
            }
            if (!db.objectStoreNames.contains(STORE_SHARE)) {
                db.createObjectStore(STORE_SHARE, { keyPath: 'id', autoIncrement: true });
            }
        };
        req.onsuccess = () => resolve(req.result);
        req.onerror = () => reject(req.error);
    });
}

const MAX_SHARED_FILES = 10;
const MAX_SHARED_FILE_BYTES = 200 * 1024 * 1024;
const ALLOWED_SHARE_EXTS = new Set(['epub', 'pdf', 'cbz', 'cbr', 'mobi', 'txt']);

function isAllowedSharedFile(file) {
    if (!file || typeof file.size !== 'number' || file.size <= 0 || file.size > MAX_SHARED_FILE_BYTES) {
        return false;
    }
    const name = typeof file.name === 'string' ? file.name : '';
    const dot = name.lastIndexOf('.');
    const ext = dot > 0 ? name.slice(dot + 1).toLowerCase() : '';
    return ext !== '' && ALLOWED_SHARE_EXTS.has(ext);
}

async function stashSharedFiles(files) {
    if (!files || files.length === 0) return;
    const accepted = files.filter(isAllowedSharedFile).slice(0, MAX_SHARED_FILES);
    if (accepted.length === 0) return;
    const db = await openOfflineDb();
    try {
        await new Promise((resolve, reject) => {
            const tx = db.transaction(STORE_SHARE, 'readwrite');
            const store = tx.objectStore(STORE_SHARE);
            store.clear();
            for (const file of accepted) {
                store.add({
                    file,
                    name: file.name || 'shared-book',
                    type: file.type || 'application/octet-stream',
                    sharedAt: Date.now(),
                });
            }
            tx.oncomplete = () => resolve();
            tx.onerror = () => reject(tx.error);
        });
    } finally {
        db.close();
    }
}

self.addEventListener('fetch', (event) => {
    const request = event.request;
    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;

    // PWA Web Share Target: capture shared ebook files and hand off to /manage?shared=1
    if (request.method === 'POST' && url.pathname === '/share-target') {
        event.respondWith((async () => {
            try {
                const formData = await request.formData();
                const rawFiles = formData.getAll('files');
                const validFiles = rawFiles.filter((entry) => entry && typeof entry === 'object' && typeof entry.arrayBuffer === 'function');
                if (validFiles.length > 0) {
                    await stashSharedFiles(validFiles);
                    return Response.redirect('/manage?shared=1', 303);
                }
            } catch (_) {
                // Fall back to /manage cleanly
            }
            return Response.redirect('/manage', 303);
        })());
        return;
    }

    if (request.method !== 'GET') return;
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
