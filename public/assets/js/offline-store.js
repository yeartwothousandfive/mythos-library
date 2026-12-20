/*
 * Mythos Library — Opt-In Offline Book Cache, Offline Progress Sync Queue & Web Share Target Queue.
 *
 * Privacy model:
 * - Zero books are cached automatically; a book is only stored in IndexedDB when you explicitly tap
 *   "Pin Offline" on its Book Detail page.
 * - Pages and API endpoints remain strictly behind your server-enforced 6-digit PIN session.
 * - Use /system -> "Clear All Offline Data" to wipe all locally pinned books in one tap.
 */
(() => {
    const DB_NAME = 'mythos-offline-v1';
    const DB_VERSION = 1;
    const STORE_BOOKS = 'books';
    const STORE_PROGRESS = 'pending_progress';
    const STORE_SHARE = 'share_queue';

    let dbPromise = null;

    function isSupported() {
        return typeof window !== 'undefined' && 'indexedDB' in window;
    }

    function openDb() {
        if (!isSupported()) {
            return Promise.reject(new Error('IndexedDB is not available in this browser.'));
        }
        if (dbPromise) return dbPromise;

        dbPromise = new Promise((resolve, reject) => {
            const req = window.indexedDB.open(DB_NAME, DB_VERSION);
            req.onupgradeneeded = () => {
                const db = req.result;
                if (!db.objectStoreNames.contains(STORE_BOOKS)) {
                    db.createObjectStore(STORE_BOOKS, { keyPath: 'key' });
                }
                if (!db.objectStoreNames.contains(STORE_PROGRESS)) {
                    db.createObjectStore(STORE_PROGRESS, { keyPath: 'key' });
                }
                if (!db.objectStoreNames.contains(STORE_SHARE)) {
                    db.createObjectStore(STORE_SHARE, { keyPath: 'id', autoIncrement: true });
                }
            };
            req.onsuccess = () => resolve(req.result);
            req.onerror = () => {
                dbPromise = null;
                reject(req.error || new Error('Could not open offline storage.'));
            };
        });
        return dbPromise;
    }

    function txDone(tx) {
        return new Promise((resolve, reject) => {
            tx.oncomplete = () => resolve();
            tx.onerror = () => reject(tx.error || new Error('IndexedDB transaction failed.'));
            tx.onabort = () => reject(tx.error || new Error('IndexedDB transaction aborted.'));
        });
    }

    function reqPromise(req) {
        return new Promise((resolve, reject) => {
            req.onsuccess = () => resolve(req.result);
            req.onerror = () => reject(req.error || new Error('IndexedDB request failed.'));
        });
    }

    function bookKey(bookId, fileId) {
        return `${Number(bookId)}:${Number(fileId)}`;
    }

    function progressKey(bookId, format) {
        return `${Number(bookId)}:${String(format || '').toLowerCase()}`;
    }

    async function getPinnedBook(bookId, fileId) {
        if (!isSupported()) return null;
        try {
            const db = await openDb();
            const tx = db.transaction(STORE_BOOKS, 'readonly');
            const record = await reqPromise(tx.objectStore(STORE_BOOKS).get(bookKey(bookId, fileId)));
            return record || null;
        } catch {
            return null;
        }
    }

    async function isPinned(bookId, fileId) {
        const rec = await getPinnedBook(bookId, fileId);
        return Boolean(rec && rec.blob);
    }

    async function listPinnedBooks() {
        if (!isSupported()) return [];
        try {
            const db = await openDb();
            const tx = db.transaction(STORE_BOOKS, 'readonly');
            const rows = await reqPromise(tx.objectStore(STORE_BOOKS).getAll());
            if (!Array.isArray(rows)) return [];
            return rows
                .map((r) => ({
                    key: r.key,
                    bookId: Number(r.bookId),
                    fileId: Number(r.fileId),
                    title: String(r.title || 'Untitled'),
                    format: String(r.format || ''),
                    filename: String(r.filename || 'book'),
                    size: Number(r.size || (r.blob ? r.blob.size : 0)),
                    pinnedAt: r.pinnedAt || '',
                }))
                .sort((a, b) => String(b.pinnedAt).localeCompare(String(a.pinnedAt)));
        } catch {
            return [];
        }
    }

    async function getPinnedBookIds() {
        const list = await listPinnedBooks();
        return new Set(list.map((item) => item.bookId));
    }

    async function pinBook({ bookId, fileId, title, format, filename, onProgress }) {
        if (!isSupported()) {
            throw new Error('Offline storage is not supported in this browser.');
        }

        const sourceRes = await fetch(`/api/books/${encodeURIComponent(bookId)}/files/${encodeURIComponent(fileId)}/source`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'fetch' },
            credentials: 'same-origin',
        });
        if (sourceRes.status === 401) {
            throw new Error('Session locked. Please unlock with your PIN and retry.');
        }
        if (!sourceRes.ok) {
            const errBody = await sourceRes.json().catch(() => ({}));
            throw new Error(errBody.error || 'Could not obtain file download link.');
        }
        const source = await sourceRes.json();

        const sameOrigin = typeof source.url === 'string' && source.url.startsWith('/');
        const fileRes = await fetch(source.url, { credentials: sameOrigin ? 'same-origin' : 'omit' });
        if (!fileRes.ok) {
            throw new Error(`Storage returned HTTP ${fileRes.status}.`);
        }

        const total = Number(fileRes.headers.get('content-length')) || Number(source.size) || 0;
        let blob;
        if (fileRes.body && total > 0) {
            const reader = fileRes.body.getReader();
            const chunks = [];
            let received = 0;
            for (;;) {
                const { done, value } = await reader.read();
                if (done) break;
                chunks.push(value);
                received += value.length;
                if (typeof onProgress === 'function') {
                    onProgress(Math.min(100, Math.round((received / total) * 100)), received, total);
                }
            }
            blob = new Blob(chunks, { type: source.mime || 'application/octet-stream' });
        } else {
            blob = await fileRes.blob();
            if (typeof onProgress === 'function') onProgress(100, blob.size, blob.size);
        }

        const db = await openDb();
        const tx = db.transaction(STORE_BOOKS, 'readwrite');
        tx.objectStore(STORE_BOOKS).put({
            key: bookKey(bookId, fileId),
            bookId: Number(bookId),
            fileId: Number(fileId),
            title: String(title || 'Book'),
            format: String(source.format || format || ''),
            filename: String(source.filename || filename || 'book'),
            mime: String(source.mime || blob.type || 'application/octet-stream'),
            size: blob.size,
            blob,
            pinnedAt: new Date().toISOString(),
        });
        await txDone(tx);

        return { size: blob.size };
    }

    async function unpinBook(bookId, fileId) {
        if (!isSupported()) return;
        const db = await openDb();
        const tx = db.transaction(STORE_BOOKS, 'readwrite');
        tx.objectStore(STORE_BOOKS).delete(bookKey(bookId, fileId));
        await txDone(tx);
    }

    async function queueProgress(entry) {
        if (!isSupported() || !entry || !entry.bookId || !entry.format || !entry.position) return;
        try {
            const db = await openDb();
            const tx = db.transaction(STORE_PROGRESS, 'readwrite');
            tx.objectStore(STORE_PROGRESS).put({
                key: progressKey(entry.bookId, entry.format),
                bookId: Number(entry.bookId),
                fileId: Number(entry.fileId || 0) || null,
                format: String(entry.format),
                position: entry.position,
                label: entry.label || null,
                percent: typeof entry.percent === 'number' ? entry.percent : null,
                baseUpdatedAt: entry.baseUpdatedAt || null,
                savedAt: new Date().toISOString(),
            });
            await txDone(tx);
        } catch {
            // Best-effort offline progress queueing
        }
    }

    async function listPendingProgress() {
        if (!isSupported()) return [];
        try {
            const db = await openDb();
            const tx = db.transaction(STORE_PROGRESS, 'readonly');
            const rows = await reqPromise(tx.objectStore(STORE_PROGRESS).getAll());
            return Array.isArray(rows) ? rows : [];
        } catch {
            return [];
        }
    }

    async function removePendingProgress(key) {
        if (!isSupported()) return;
        try {
            const db = await openDb();
            const tx = db.transaction(STORE_PROGRESS, 'readwrite');
            tx.objectStore(STORE_PROGRESS).delete(key);
            await txDone(tx);
        } catch {
            // Ignore cleanup failure
        }
    }

    let inFlightProgressFlush = null;

    async function flushPendingProgress(csrfToken) {
        if (!isSupported() || !navigator.onLine || !csrfToken) return { synced: 0, conflicts: 0 };
        if (inFlightProgressFlush) return inFlightProgressFlush;

        inFlightProgressFlush = (async () => {
            const pending = await listPendingProgress();
            if (pending.length === 0) return { synced: 0, conflicts: 0 };

            let synced = 0;
            let conflicts = 0;
            for (const item of pending) {
                try {
                    const response = await fetch(`/api/books/${encodeURIComponent(item.bookId)}/progress`, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            Accept: 'application/json',
                            'X-Requested-With': 'fetch',
                            'X-CSRF-Token': csrfToken,
                        },
                        credentials: 'same-origin',
                        body: JSON.stringify({
                            _csrf: csrfToken,
                            format: item.format,
                            file_id: item.fileId,
                            position: item.position,
                            label: item.label,
                            percent: item.percent,
                            base_updated_at: item.baseUpdatedAt || null,
                        }),
                    });
                    if (response.ok) {
                        await removePendingProgress(item.key);
                        synced++;
                    } else if (response.status === 409) {
                        // Server has newer progress from another device; drop stale offline entry so we don't clobber
                        await removePendingProgress(item.key);
                        conflicts++;
                    } else if (response.status === 400 || response.status === 404 || response.status === 422) {
                        // Permanent client/missing-book error: discard poison pill so it never loops forever
                        await removePendingProgress(item.key);
                    } else if (response.status === 401 || response.status === 403) {
                        break;
                    }
                } catch {
                    // Still offline — keep queued for next reconnect
                    break;
                }
            }
            return { synced, conflicts };
        })().finally(() => {
            inFlightProgressFlush = null;
        });

        return inFlightProgressFlush;
    }

    async function consumeSharedFiles() {
        if (!isSupported()) return [];
        try {
            const db = await openDb();
            const tx = db.transaction(STORE_SHARE, 'readwrite');
            const store = tx.objectStore(STORE_SHARE);
            const rows = await reqPromise(store.getAll());
            store.clear();
            await txDone(tx);
            if (!Array.isArray(rows)) return [];
            return rows
                .filter((r) => r && r.file)
                .map((r) => {
                    if (r.file instanceof File) return r.file;
                    return new File([r.file], r.name || 'shared-book', { type: r.type || 'application/octet-stream' });
                });
        } catch {
            return [];
        }
    }

    async function getStats() {
        const books = await listPinnedBooks();
        const pending = await listPendingProgress();
        let shareCount = 0;
        if (isSupported()) {
            try {
                const db = await openDb();
                const tx = db.transaction(STORE_SHARE, 'readonly');
                const rows = await reqPromise(tx.objectStore(STORE_SHARE).getAll());
                shareCount = Array.isArray(rows) ? rows.length : 0;
            } catch {
                shareCount = 0;
            }
        }
        const totalBytes = books.reduce((sum, b) => sum + (b.size || 0), 0);
        return {
            supported: isSupported(),
            count: books.length,
            totalBytes,
            pendingSyncCount: pending.length + shareCount,
            sharedQueueCount: shareCount,
            books,
        };
    }

    async function clearAll() {
        if (!isSupported()) return;
        const db = await openDb();
        const tx = db.transaction([STORE_BOOKS, STORE_PROGRESS, STORE_SHARE], 'readwrite');
        tx.objectStore(STORE_BOOKS).clear();
        tx.objectStore(STORE_PROGRESS).clear();
        tx.objectStore(STORE_SHARE).clear();
        await txDone(tx);
    }

    window.MythosOffline = {
        isSupported,
        getPinnedBook,
        isPinned,
        listPinnedBooks,
        getPinnedBookIds,
        pinBook,
        unpinBook,
        queueProgress,
        listPendingProgress,
        flushPendingProgress,
        consumeSharedFiles,
        getStats,
        clearAll,
    };
})();
