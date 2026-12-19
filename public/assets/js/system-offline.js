/* Mythos Library — Offline Device Storage manager on /system (opt-in IndexedDB cache) */
(() => {
    const panel = document.getElementById('offline-storage-panel');
    if (!panel) return;

    const countEl = document.getElementById('offline-stat-count');
    const sizeEl = document.getElementById('offline-stat-size');
    const pendingEl = document.getElementById('offline-stat-pending');
    const msgEl = document.getElementById('offline-storage-message');
    const listEl = document.getElementById('offline-pinned-list');
    const clearBtn = document.getElementById('clear-offline-data-btn');

    function formatBytes(bytes) {
        if (!bytes || bytes < 1024) return (bytes || 0) + ' B';
        const units = ['KB', 'MB', 'GB', 'TB'];
        let val = bytes / 1024;
        for (const unit of units) {
            if (val < 1024 || unit === 'TB') {
                const digits = val >= 100 ? 0 : (val >= 10 ? 1 : 2);
                return val.toFixed(digits) + ' ' + unit;
            }
            val /= 1024;
        }
        return bytes + ' B';
    }

    function setMessage(text) {
        if (!msgEl) return;
        if (!text) {
            msgEl.hidden = true;
            msgEl.textContent = '';
            return;
        }
        msgEl.textContent = text;
        msgEl.hidden = false;
    }

    async function refresh() {
        if (!window.MythosOffline || !window.MythosOffline.isSupported()) {
            if (countEl) countEl.textContent = 'Unavailable';
            if (sizeEl) sizeEl.textContent = '—';
            if (pendingEl) pendingEl.textContent = '—';
            setMessage('IndexedDB offline caching is not available in this browser context.');
            if (clearBtn) clearBtn.disabled = true;
            return;
        }

        const stats = await window.MythosOffline.getStats();
        if (countEl) countEl.textContent = String(stats.count);
        if (sizeEl) sizeEl.textContent = formatBytes(stats.totalBytes);
        if (pendingEl) pendingEl.textContent = String(stats.pendingSyncCount);

        const hasData = stats.count > 0 || stats.pendingSyncCount > 0;
        if (clearBtn) clearBtn.disabled = !hasData;

        if (!listEl) return;
        listEl.replaceChildren();

        if (stats.books.length === 0) {
            listEl.hidden = true;
            setMessage('No books are currently pinned offline on this device.');
            return;
        }

        setMessage('');
        listEl.hidden = false;

        for (const item of stats.books) {
            const li = document.createElement('li');
            li.className = 'preflight-item offline-pinned-row';

            const main = document.createElement('div');
            main.className = 'preflight-item-main';

            const badge = document.createElement('span');
            badge.className = 'format-badge';
            badge.textContent = (item.format || 'FILE').toUpperCase();

            const link = document.createElement('a');
            link.href = '/books/' + encodeURIComponent(String(item.bookId));
            link.className = 'preflight-label subtle-link';
            link.textContent = item.title;

            main.append(badge, link);

            const meta = document.createElement('div');
            meta.className = 'offline-pinned-meta';

            const sizeSpan = document.createElement('span');
            sizeSpan.className = 'muted-text';
            sizeSpan.textContent = formatBytes(item.size);

            const removeBtn = document.createElement('button');
            removeBtn.type = 'button';
            removeBtn.className = 'btn btn-ghost btn-sm';
            removeBtn.textContent = 'Remove';
            removeBtn.addEventListener('click', async () => {
                removeBtn.disabled = true;
                try {
                    await window.MythosOffline.unpinBook(item.bookId, item.fileId);
                    await refresh();
                } catch (err) {
                    setMessage(err instanceof Error ? err.message : 'Failed to remove offline book.');
                    removeBtn.disabled = false;
                }
            });

            meta.append(sizeSpan, removeBtn);
            li.append(main, meta);
            listEl.append(li);
        }
    }

    if (clearBtn) {
        clearBtn.addEventListener('click', () => {
            const runClear = async () => {
                clearBtn.disabled = true;
                try {
                    await window.MythosOffline.clearAll();
                    await refresh();
                    setMessage('Cleared all locally pinned offline books and queued sync data from this browser.');
                } catch (err) {
                    setMessage(err instanceof Error ? err.message : 'Failed to clear offline data.');
                    clearBtn.disabled = false;
                }
            };
            if (typeof window.__mythosConfirm === 'function') {
                window.__mythosConfirm(
                    'Clear Offline Device Storage?',
                    'This removes all locally pinned books and any unsynced offline reading progress from this browser. Your cloud library is unaffected.',
                    'Clear Offline Data',
                    runClear
                );
            } else {
                runClear();
            }
        });
    }

    refresh().catch((err) => {
        setMessage(err instanceof Error ? err.message : 'Unable to inspect offline storage.');
    });
})();
