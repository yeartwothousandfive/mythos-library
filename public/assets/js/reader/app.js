/* Mythos Library — reader shell: loading, chrome, settings, progress saving,
   Phase 5: bookmarks, highlights, notes, and active reading session tracking.

   Engines (foliate-js / PDF.js / plain text) plug in through a small controller contract:

     mount(ctx) -> {
       prev(), next(),               // page turning
       seek(fraction),               // 0..1 seek from the slider
       applyPrefs(prefs, key),       // text size, font, flow, fit, ...
       applyTheme(name, colors),     // 'dark' | 'light' | 'sepia'
       toc: [{ label, depth, key }], // optional
       goToToc(item),                // optional
       goToPosition(position),       // jump to saved bookmark / highlight / note
       setHighlights(highlights),    // optional visual highlight rendering
       supportsSelection,            // boolean
       zoomIn(), zoomOut(),          // PDF only
       destroy(),
     }

   ctx.report({ fraction, position, label, chapter, tocKey }) is called on every relocation.
*/

const reader = document.getElementById('reader');
const $ = (id) => document.getElementById(id);

const csrfToken = document.querySelector('meta[name="mythos-csrf"]')?.getAttribute('content') || '';
const parseJson = (raw, fallback) => {
    try {
        const value = JSON.parse(raw || '');
        return value ?? fallback;
    } catch {
        return fallback;
    }
};

const info = {
    engine: reader.dataset.engine,
    format: reader.dataset.format,
    bookId: reader.dataset.bookId,
    fileId: reader.dataset.fileId,
    filename: reader.dataset.filename || 'book',
    title: reader.dataset.title || 'Book',
    exitUrl: reader.dataset.exitUrl || '/library',
    saved: parseJson(reader.dataset.progress, null),
    initialTarget: parseJson(reader.dataset.initialTarget, null),
};

const prefs = Object.assign(
    { theme: 'auto', fontSize: 100, fontFamily: 'publisher', lineHeight: 1.6, flow: 'paginated', justify: true, comicFit: 'page', mangaMode: false },
    parseJson(reader.dataset.preferences, {}),
);

const initialAnnotations = parseJson(reader.dataset.annotations, { bookmarks: [], highlights: [], notes: [] });
const annotations = {
    bookmarks: Array.isArray(initialAnnotations?.bookmarks) ? initialAnnotations.bookmarks : [],
    highlights: Array.isArray(initialAnnotations?.highlights) ? initialAnnotations.highlights : [],
    notes: Array.isArray(initialAnnotations?.notes) ? initialAnnotations.notes : [],
};

const THEMES = {
    dark: { bg: '#121316', fg: '#d9d5cb', link: '#8fb7e8', bar: '#121316' },
    light: { bg: '#fbfaf7', fg: '#1f1d19', link: '#1a5fb4', bar: '#fbfaf7' },
    sepia: { bg: '#f3e9d2', fg: '#3d3022', link: '#7a4a14', bar: '#f3e9d2' },
};

let controller = null;
let chromeTimer = 0;

/* ------------------------------------------------------------------ helpers */

const clamp = (value, min, max) => Math.min(max, Math.max(min, value));

function redirectToLock() {
    window.__mythosMarkInternalNavigation?.();
    const next = window.location.pathname + window.location.search;
    window.location.replace('/?locked=1&next=' + encodeURIComponent(next));
}

let toastTimer = 0;
function showToast(message) {
    const el = $('reader-toast');
    if (!el) return;
    el.textContent = message;
    el.hidden = false;
    requestAnimationFrame(() => el.classList.add('is-visible'));
    window.clearTimeout(toastTimer);
    toastTimer = window.setTimeout(() => {
        el.classList.remove('is-visible');
        window.setTimeout(() => {
            if (!el.classList.contains('is-visible')) el.hidden = true;
        }, 220);
    }, 2200);
}

async function apiPost(url, payload) {
    const response = await fetch(url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'fetch',
            'X-CSRF-Token': csrfToken,
        },
        credentials: 'same-origin',
        body: JSON.stringify(payload),
    });
    if (response.status === 401) {
        redirectToLock();
        throw new Error('locked');
    }
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
        throw new Error(data.error || 'Request failed.');
    }
    return data;
}

function formatShortDate(iso) {
    if (!iso || typeof iso !== 'string') return '';
    return iso.slice(0, 10);
}

let currentLoadingStep = 'Starting\u2026';

function setLoading(text, percent) {
    currentLoadingStep = text;
    $('reader-loading-text').textContent = text;
    const bar = $('reader-loading-bar');
    if (typeof percent === 'number' && Number.isFinite(percent)) {
        bar.hidden = false;
        bar.value = clamp(percent, 0, 100);
    } else {
        bar.hidden = true;
    }
}

function hideLoading() {
    $('reader-loading').hidden = true;
}

function showError(title, text) {
    $('reader-loading').hidden = true;
    $('reader-error-title').textContent = title;
    $('reader-error-text').textContent = text;
    $('reader-error').hidden = false;
    showChrome(true);
}

/* ------------------------------------------------------------------ themes */

function resolvedTheme() {
    if (prefs.theme === 'dark' || prefs.theme === 'light' || prefs.theme === 'sepia') {
        return prefs.theme;
    }
    return document.documentElement.getAttribute('data-theme') === 'light' ? 'light' : 'dark';
}

function applyTheme() {
    const name = resolvedTheme();
    reader.dataset.readerTheme = name;
    document.querySelector('meta[name="theme-color"]')?.setAttribute('content', THEMES[name].bar);
    controller?.applyTheme?.(name, THEMES[name]);
}

// Follow the app theme while "Auto" is selected (theme.js flips data-theme on <html>)
new MutationObserver(() => {
    if (prefs.theme === 'auto') applyTheme();
}).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });

/* ------------------------------------------------------------------ chrome (bars) */

function showChrome(keep = false) {
    reader.classList.remove('chrome-hidden');
    window.clearTimeout(chromeTimer);
    if (!keep) scheduleHideChrome(4500);
}

function scheduleHideChrome(delay) {
    window.clearTimeout(chromeTimer);
    chromeTimer = window.setTimeout(() => {
        if (!document.querySelector('.rs-root.is-open') && $('reader-error').hidden) {
            reader.classList.add('chrome-hidden');
        }
    }, delay);
}

function toggleChrome() {
    if (reader.classList.contains('chrome-hidden')) {
        showChrome();
    } else {
        window.clearTimeout(chromeTimer);
        reader.classList.add('chrome-hidden');
    }
}

/* ------------------------------------------------------------------ sheets */

function openSheet(root) {
    if (!root) return;
    hideSelectionBar();
    root.hidden = false;
    requestAnimationFrame(() => root.classList.add('is-open'));
    showChrome(true);
}

function closeSheet(root) {
    if (!root || root.hidden) return;
    root.classList.remove('is-open');
    window.setTimeout(() => {
        if (!root.classList.contains('is-open')) root.hidden = true;
    }, 240);
    scheduleHideChrome(2500);
}

document.querySelectorAll('.rs-root').forEach((root) => {
    root.querySelectorAll('[data-rs-close]').forEach((el) => el.addEventListener('click', () => closeSheet(root)));

    // Drag the grabber/header down to dismiss
    const sheet = root.querySelector('.rs-sheet');
    const grip = root.querySelectorAll('.rs-handle, .rs-head');
    let startY = 0;
    let delta = 0;
    let dragging = false;
    grip.forEach((el) => {
        el.addEventListener('touchstart', (event) => {
            if (event.touches.length !== 1) return;
            startY = event.touches[0].clientY;
            delta = 0;
            dragging = true;
            sheet.style.transition = 'none';
        }, { passive: true });
        el.addEventListener('touchmove', (event) => {
            if (!dragging) return;
            delta = Math.max(0, event.touches[0].clientY - startY);
            sheet.style.transform = `translateY(${delta}px)`;
        }, { passive: true });
        const end = () => {
            if (!dragging) return;
            dragging = false;
            sheet.style.transition = '';
            sheet.style.transform = '';
            if (delta > 90) closeSheet(root);
        };
        el.addEventListener('touchend', end);
        el.addEventListener('touchcancel', end);
    });
});

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
        const open = document.querySelectorAll('.rs-root.is-open');
        if (open.length > 0) {
            closeSheet(open[open.length - 1]);
        } else {
            hideSelectionBar();
        }
    }
});

/* ------------------------------------------------------------------ settings UI */

let prefsSaveTimer = 0;
const pendingPrefs = {};

function persistPref(key, value) {
    pendingPrefs[key] = value;
    window.clearTimeout(prefsSaveTimer);
    prefsSaveTimer = window.setTimeout(async () => {
        const body = JSON.stringify({ preferences: { ...pendingPrefs } });
        Object.keys(pendingPrefs).forEach((k) => delete pendingPrefs[k]);
        try {
            const response = await fetch('/api/reader/preferences', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Requested-With': 'fetch',
                    'X-CSRF-Token': csrfToken,
                },
                credentials: 'same-origin',
                body,
            });
            if (response.status === 401) redirectToLock();
        } catch {
            // Preferences are cosmetic; keep reading even if the save fails
        }
    }, 600);
}

function syncSettingsUi() {
    document.querySelectorAll('[data-pref][data-value]').forEach((btn) => {
        const active = String(prefs[btn.dataset.pref]) === btn.dataset.value;
        btn.setAttribute('aria-checked', active ? 'true' : 'false');
    });
    document.querySelectorAll('[data-pref-toggle]').forEach((input) => {
        input.checked = Boolean(prefs[input.dataset.prefToggle]);
    });
    $('val-fontSize').textContent = `${Math.round(prefs.fontSize)}%`;
    $('val-lineHeight').textContent = Number(prefs.lineHeight).toFixed(1);
}

function setPref(key, value) {
    if (prefs[key] === value) return;
    prefs[key] = value;
    syncSettingsUi();
    if (key === 'theme') applyTheme();
    controller?.applyPrefs?.(prefs, key);
    persistPref(key, value);
}

document.querySelectorAll('[data-pref][data-value]').forEach((btn) => {
    btn.addEventListener('click', () => setPref(btn.dataset.pref, btn.dataset.value));
});

document.querySelectorAll('[data-pref-toggle]').forEach((input) => {
    input.addEventListener('change', () => setPref(input.dataset.prefToggle, input.checked));
});

document.querySelectorAll('[data-step]').forEach((btn) => {
    btn.addEventListener('click', () => {
        const key = btn.dataset.step;
        const delta = parseFloat(btn.dataset.delta);
        if (key === 'fontSize') {
            setPref('fontSize', clamp(Math.round(prefs.fontSize + delta), 70, 260));
        } else if (key === 'lineHeight') {
            setPref('lineHeight', clamp(Math.round((prefs.lineHeight + delta) * 10) / 10, 1.1, 2.4));
        }
    });
});

document.querySelectorAll('[data-action]').forEach((btn) => {
    btn.addEventListener('click', () => {
        if (btn.dataset.action === 'zoom-in') controller?.zoomIn?.();
        if (btn.dataset.action === 'zoom-out') controller?.zoomOut?.();
    });
});

$('btn-settings').addEventListener('click', () => openSheet($('settings-sheet')));
$('btn-toc').addEventListener('click', () => openSheet($('toc-sheet')));

/* ------------------------------------------------------------------ table of contents */

let tocItems = [];

function renderToc(items) {
    tocItems = items || [];
    const list = $('toc-list');
    list.replaceChildren();
    $('btn-toc').hidden = tocItems.length === 0;
    if (tocItems.length === 0) return;

    tocItems.forEach((item, index) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'toc-item';
        button.dataset.tocIndex = String(index);
        button.style.paddingLeft = `${0.6 + Math.min(item.depth || 0, 4) * 1}rem`;
        button.textContent = item.label || `Section ${index + 1}`;
        button.addEventListener('click', async () => {
            closeSheet($('toc-sheet'));
            try {
                await controller?.goToToc?.(item);
            } catch (error) {
                console.error(error);
            }
            scheduleHideChrome(1200);
        });
        list.append(button);
    });
}

function markCurrentToc(key) {
    if (key === undefined || key === null) return;
    let current = null;
    $('toc-list').querySelectorAll('.toc-item').forEach((el) => {
        const item = tocItems[Number(el.dataset.tocIndex)];
        const isCurrent = item && item.key === key;
        el.classList.toggle('is-current', Boolean(isCurrent));
        if (isCurrent) current = el;
    });
    if (current) current.dataset.current = '1';
}

$('toc-sheet').addEventListener('transitionend', () => {
    if ($('toc-sheet').classList.contains('is-open')) {
        $('toc-list').querySelector('.is-current')?.scrollIntoView({ block: 'center' });
    }
});

/* ------------------------------------------------------------------ progress reporting & saving */

const state = { fraction: 0, position: null, label: null, chapter: null };
let saveTimer = 0;
let lastSavedJson = '';
let readyToSave = false;
let sliderDragging = false;
let lastKnownServerUpdatedAt = typeof info.saved?.updated_at === 'string' ? info.saved.updated_at : null;
let pendingRemoteProgress = null;
let syncCheckInFlight = false;

function percentText(fraction) {
    return `${Math.round(clamp(fraction, 0, 1) * 100)}%`;
}

function currentPercentNumber() {
    return Math.round(clamp(state.fraction, 0, 1) * 10000) / 100;
}

function currentLocationLabel() {
    const parts = [];
    if (state.chapter) parts.push(state.chapter);
    if (state.label && state.label !== state.chapter) parts.push(state.label);
    if (parts.length === 0) parts.push(percentText(state.fraction));
    return parts.join(' \u00b7 ');
}

function report({ fraction, position, label, chapter, tocKey, where }) {
    if (Number.isFinite(fraction)) state.fraction = clamp(fraction, 0, 1);
    if (position) state.position = position;
    state.label = label ?? where ?? state.label;
    if (chapter !== undefined) state.chapter = chapter || null;

    if (!sliderDragging) $('reader-slider').value = String(Math.round(state.fraction * 1000));
    $('reader-percent').textContent = percentText(state.fraction);
    $('reader-position').textContent = where || label || '';
    if (chapter) $('reader-chapter').textContent = chapter;
    $('reader-mini').textContent = [percentText(state.fraction), where || label].filter(Boolean).join(' \u00b7 ');
    markCurrentToc(tocKey);
    updateNoteAnchorPreview();
    syncQuickBookmarkIcon();

    if (readyToSave && position) scheduleSave();
}

function savePayload(force = false) {
    return {
        _csrf: csrfToken,
        format: info.format,
        file_id: Number(info.fileId),
        position: state.position,
        label: state.label,
        percent: currentPercentNumber(),
        base_updated_at: lastKnownServerUpdatedAt,
        force: Boolean(force),
    };
}

function scheduleSave() {
    window.clearTimeout(saveTimer);
    saveTimer = window.setTimeout(() => saveProgress(false), 1500);
}

function hideSyncBanner() {
    const banner = $('reader-sync-banner');
    if (banner) banner.hidden = true;
    pendingRemoteProgress = null;
}

function showSyncBanner(remoteProgress) {
    if (!remoteProgress || !remoteProgress.position) return;
    pendingRemoteProgress = remoteProgress;
    const banner = $('reader-sync-banner');
    const detail = $('reader-sync-detail');
    if (!banner) return;
    const pct = typeof remoteProgress.progress_percent === 'number'
        ? `${Math.round(remoteProgress.progress_percent)}%`
        : '';
    const loc = remoteProgress.location_label || '';
    if (detail) {
        detail.textContent = [pct, loc].filter(Boolean).join(' · ') || 'Updated on another device';
    }
    banner.hidden = false;
    showChrome(true);
}

function positionsDifferMeaningfully(remoteProgress) {
    if (!remoteProgress || !remoteProgress.position) return false;
    const rPos = remoteProgress.position;
    const lPos = state.position;
    if (!lPos) return true;
    if (typeof rPos.cfi === 'string' && typeof lPos.cfi === 'string') {
        return rPos.cfi !== lPos.cfi;
    }
    if (typeof rPos.page === 'number' && typeof lPos.page === 'number') {
        return rPos.page !== lPos.page;
    }
    if (typeof rPos.index === 'number' && typeof lPos.index === 'number') {
        return rPos.index !== lPos.index;
    }
    if (typeof rPos.paraIndex === 'number' && typeof lPos.paraIndex === 'number') {
        return Math.abs(rPos.paraIndex - lPos.paraIndex) > 1;
    }
    const rPct = typeof remoteProgress.progress_percent === 'number' ? remoteProgress.progress_percent : null;
    if (rPct !== null) {
        return Math.abs(rPct - currentPercentNumber()) >= 0.5;
    }
    return true;
}

async function checkRemoteProgress() {
    if (syncCheckInFlight || !navigator.onLine || !readyToSave) return;
    syncCheckInFlight = true;
    try {
        const res = await fetch(
            `/api/books/${info.bookId}/progress?format=${encodeURIComponent(info.format)}`,
            {
                headers: { Accept: 'application/json', 'X-Requested-With': 'fetch' },
                credentials: 'same-origin',
            },
        );
        if (res.status === 401) {
            redirectToLock();
            return;
        }
        if (!res.ok) return;
        const data = await res.json().catch(() => ({}));
        const remote = data?.progress || null;
        if (!remote || !remote.updated_at) return;

        if (!lastKnownServerUpdatedAt || remote.updated_at > lastKnownServerUpdatedAt) {
            if (positionsDifferMeaningfully(remote)) {
                showSyncBanner(remote);
            } else {
                lastKnownServerUpdatedAt = remote.updated_at;
            }
        }
    } catch {
        // Ignore offline/network failures cleanly
    } finally {
        syncCheckInFlight = false;
    }
}

$('reader-sync-jump')?.addEventListener('click', async () => {
    const remote = pendingRemoteProgress;
    hideSyncBanner();
    if (!remote || !remote.position) return;
    lastKnownServerUpdatedAt = remote.updated_at || lastKnownServerUpdatedAt;
    lastSavedJson = '';
    await jumpTo(remote.position);
    showToast('Jumped to latest device position');
});

$('reader-sync-keep')?.addEventListener('click', () => {
    hideSyncBanner();
    lastSavedJson = '';
    saveProgress(false, true);
    showToast('Kept this device position');
});

function saveProgress(useBeacon, force = false) {
    window.clearTimeout(saveTimer);
    if (!state.position) return;
    const payload = savePayload(force);
    const json = JSON.stringify(payload);
    if (!force && json === lastSavedJson) return;
    lastSavedJson = json;

    const url = `/api/books/${info.bookId}/progress`;
    if (!navigator.onLine) {
        window.MythosOffline?.queueProgress({
            bookId: info.bookId,
            fileId: info.fileId,
            format: info.format,
            position: state.position,
            label: state.label,
            percent: currentPercentNumber(),
            baseUpdatedAt: lastKnownServerUpdatedAt,
        });
        lastSavedJson = '';
        return;
    }

    if (useBeacon && typeof navigator.sendBeacon === 'function') {
        navigator.sendBeacon(url, new Blob([json], { type: 'application/json' }));
        return;
    }
    fetch(url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'fetch',
            'X-CSRF-Token': csrfToken,
        },
        credentials: 'same-origin',
        keepalive: true,
        body: json,
    }).then(async (response) => {
        if (response.status === 401) {
            redirectToLock();
            return;
        }
        const data = await response.json().catch(() => ({}));
        if (response.status === 409 && data?.conflict && data?.server_progress) {
            lastSavedJson = '';
            showSyncBanner(data.server_progress);
            return;
        }
        if (response.ok && typeof data?.updated_at === 'string') {
            lastKnownServerUpdatedAt = data.updated_at;
        }
    }).catch(() => {
        window.MythosOffline?.queueProgress({
            bookId: info.bookId,
            fileId: info.fileId,
            format: info.format,
            position: state.position,
            label: state.label,
            percent: currentPercentNumber(),
            baseUpdatedAt: lastKnownServerUpdatedAt,
        });
        lastSavedJson = ''; // retry on the next movement or reconnect
    });
}

/* ------------------------------------------------------------------ active reading session tracking */

const session = {
    id: null,
    activeSeconds: 0,
    lastSentSeconds: -1,
    lastActivityAt: Date.now(),
    tickTimer: 0,
    flushTimer: 0,
};

function markActivity() {
    session.lastActivityAt = Date.now();
    window.__mythosMarkActivity?.();
}

['pointerdown', 'keydown', 'wheel', 'touchstart'].forEach((evt) => {
    window.addEventListener(evt, markActivity, { passive: true });
});

async function startReadingSession() {
    try {
        const data = await apiPost(`/api/books/${info.bookId}/sessions`, {
            format: info.format,
            file_id: Number(info.fileId),
            progress_start: currentPercentNumber(),
        });
        if (data?.session_id) {
            session.id = Number(data.session_id);
            session.lastActivityAt = Date.now();
            session.tickTimer = window.setInterval(() => {
                if (document.visibilityState !== 'visible') return;
                if (Date.now() - session.lastActivityAt <= 120000) {
                    session.activeSeconds += 1;
                }
            }, 1000);
            session.flushTimer = window.setInterval(() => flushReadingSession(false), 30000);
        }
    } catch {
        // Non-blocking: reading should never be interrupted if session logging fails
    }
}

function flushReadingSession(useBeacon) {
    if (!session.id) return;
    if (session.activeSeconds === session.lastSentSeconds && !useBeacon) return;
    session.lastSentSeconds = session.activeSeconds;

    const payload = {
        _csrf: csrfToken,
        duration_seconds: session.activeSeconds,
        progress_end: currentPercentNumber(),
    };
    const json = JSON.stringify(payload);
    const url = `/api/books/${info.bookId}/sessions/${session.id}`;

    if (useBeacon && typeof navigator.sendBeacon === 'function') {
        navigator.sendBeacon(url, new Blob([json], { type: 'application/json' }));
        return;
    }

    fetch(url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'fetch',
            'X-CSRF-Token': csrfToken,
        },
        credentials: 'same-origin',
        keepalive: true,
        body: json,
    }).catch(() => {});
}

// Save progress & reading session right before the page is hidden or closed
// (capture listener runs before session-guard.js locks the session)
const flushOnExit = (useBeacon) => {
    saveProgress(useBeacon);
    flushReadingSession(useBeacon);
};

window.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'hidden') flushOnExit(true);
    else {
        markActivity();
        checkRemoteProgress();
    }
}, true);
document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'hidden') flushOnExit(true);
    else markActivity();
}, true);
window.addEventListener('online', async () => {
    if (window.MythosOffline && csrfToken) {
        await window.MythosOffline.flushPendingProgress(csrfToken).catch(() => {});
    }
    checkRemoteProgress();
});
window.addEventListener('focus', () => {
    if (readyToSave) checkRemoteProgress();
});
window.addEventListener('pagehide', () => flushOnExit(true), true);
$('reader-exit').addEventListener('click', () => flushOnExit(false));
document.querySelectorAll('.rs-format').forEach((link) => {
    link.addEventListener('click', () => flushOnExit(false));
});

/* ------------------------------------------------------------------ Phase 5: Bookmarks, Highlights & Notes */

let activeSelection = null;
let editorContext = null;
let editorSelectedColor = 'amber';

function updateAnnotationCounts() {
    const bmCount = annotations.bookmarks.length;
    const hlCount = annotations.highlights.length;
    const nCount = annotations.notes.length;
    const total = bmCount + hlCount + nCount;

    $('count-bookmarks').textContent = String(bmCount);
    $('count-highlights').textContent = String(hlCount);
    $('count-notes').textContent = String(nCount);

    const badge = $('annotations-badge');
    if (badge) {
        badge.hidden = total === 0;
        badge.textContent = total > 99 ? '99+' : String(total);
    }
}

function updateNoteAnchorPreview() {
    const el = $('note-anchor-preview');
    if (el) {
        el.textContent = state.position ? `Anchored to: ${currentLocationLabel()}` : 'Book-level note';
    }
}

function isNearBookmark(bm) {
    const pos = bm?.position;
    if (!pos || !state.position) return false;
    if (typeof pos.page === 'number' && typeof state.position.page === 'number') {
        return pos.page === state.position.page;
    }
    if (typeof pos.index === 'number' && typeof state.position.index === 'number') {
        return pos.index === state.position.index;
    }
    if (typeof pos.paraIndex === 'number' && typeof state.position.paraIndex === 'number') {
        return Math.abs(pos.paraIndex - state.position.paraIndex) <= 1;
    }
    if (typeof pos.cfi === 'string' && typeof state.position.cfi === 'string' && pos.cfi === state.position.cfi) {
        return true;
    }
    if (typeof pos.fraction === 'number') {
        return Math.abs(pos.fraction - state.fraction) < 0.005;
    }
    return false;
}

function syncQuickBookmarkIcon() {
    const btn = $('btn-bookmark');
    if (!btn) return;
    const active = annotations.bookmarks.some(isNearBookmark);
    btn.classList.toggle('is-bookmarked', active);
    btn.setAttribute('aria-pressed', active ? 'true' : 'false');
}

function makeEmptyNotice(text) {
    const p = document.createElement('p');
    p.className = 'ra-empty';
    p.textContent = text;
    return p;
}

async function jumpTo(position) {
    if (!position || typeof controller?.goToPosition !== 'function') return;
    closeSheet($('annotations-sheet'));
    closeSheet($('annotation-editor-sheet'));
    try {
        await controller.goToPosition(position);
    } catch (error) {
        console.error(error);
    }
    scheduleHideChrome(1400);
}

function renderBookmarksList() {
    const container = $('list-bookmarks');
    container.replaceChildren();
    if (annotations.bookmarks.length === 0) {
        container.append(makeEmptyNotice('No bookmarks yet. Tap the bookmark icon in the top bar anytime to save your place.'));
        return;
    }
    for (const bm of annotations.bookmarks) {
        const card = document.createElement('div');
        card.className = 'ra-card';

        const main = document.createElement('button');
        main.type = 'button';
        main.className = 'ra-card-main';
        main.addEventListener('click', () => jumpTo(bm.position));

        const title = document.createElement('div');
        title.className = 'ra-card-title';
        title.textContent = bm.label;

        const meta = document.createElement('div');
        meta.className = 'ra-card-meta';
        meta.textContent = [bm.location_label !== bm.label ? bm.location_label : null, formatShortDate(bm.created_at)]
            .filter(Boolean)
            .join(' \u00b7 ');

        main.append(title, meta);

        const actions = document.createElement('div');
        actions.className = 'ra-card-actions';

        const editBtn = document.createElement('button');
        editBtn.type = 'button';
        editBtn.className = 'ra-mini-btn';
        editBtn.textContent = 'Rename';
        editBtn.addEventListener('click', () => openBookmarkEditor(bm));

        const delBtn = document.createElement('button');
        delBtn.type = 'button';
        delBtn.className = 'ra-mini-btn ra-mini-danger';
        delBtn.textContent = 'Remove';
        delBtn.addEventListener('click', () => deleteBookmark(bm.id));

        actions.append(editBtn, delBtn);
        card.append(main, actions);
        container.append(card);
    }
}

function renderHighlightsList() {
    const container = $('list-highlights');
    container.replaceChildren();
    if (annotations.highlights.length === 0) {
        container.append(makeEmptyNotice('No highlights yet. Select a passage on the page or tap "+ Quote" to save memorable lines.'));
        return;
    }
    for (const hl of annotations.highlights) {
        const card = document.createElement('div');
        card.className = `ra-card ra-hl-card ra-hl-${hl.color || 'amber'}`;

        const main = document.createElement('button');
        main.type = 'button';
        main.className = 'ra-card-main';
        main.addEventListener('click', () => {
            if (hl.position && !hl.position.manual) {
                jumpTo(hl.position);
            }
        });

        const quote = document.createElement('blockquote');
        quote.className = 'ra-card-quote';
        quote.textContent = hl.selected_text;
        main.append(quote);

        if (hl.note) {
            const noteEl = document.createElement('div');
            noteEl.className = 'ra-card-note';
            noteEl.textContent = hl.note;
            main.append(noteEl);
        }

        const meta = document.createElement('div');
        meta.className = 'ra-card-meta';
        meta.textContent = [hl.location_label, formatShortDate(hl.created_at)].filter(Boolean).join(' \u00b7 ');
        main.append(meta);

        const actions = document.createElement('div');
        actions.className = 'ra-card-actions';

        const editBtn = document.createElement('button');
        editBtn.type = 'button';
        editBtn.className = 'ra-mini-btn';
        editBtn.textContent = 'Edit';
        editBtn.addEventListener('click', () => openHighlightEditor(hl));

        const delBtn = document.createElement('button');
        delBtn.type = 'button';
        delBtn.className = 'ra-mini-btn ra-mini-danger';
        delBtn.textContent = 'Delete';
        delBtn.addEventListener('click', () => deleteHighlight(hl.id));

        actions.append(editBtn, delBtn);
        card.append(main, actions);
        container.append(card);
    }
}

function renderNotesList() {
    const container = $('list-notes');
    container.replaceChildren();
    if (annotations.notes.length === 0) {
        container.append(makeEmptyNotice('No notes yet. Capture chapter reflections or questions above.'));
        return;
    }
    for (const note of annotations.notes) {
        const card = document.createElement('div');
        card.className = 'ra-card';

        const main = document.createElement('button');
        main.type = 'button';
        main.className = 'ra-card-main';
        main.addEventListener('click', () => {
            if (note.position) jumpTo(note.position);
        });

        if (note.title) {
            const title = document.createElement('div');
            title.className = 'ra-card-title';
            title.textContent = note.title;
            main.append(title);
        }

        const body = document.createElement('div');
        body.className = 'ra-card-body';
        body.textContent = note.body;
        main.append(body);

        const meta = document.createElement('div');
        meta.className = 'ra-card-meta';
        meta.textContent = [note.location_label, formatShortDate(note.updated_at || note.created_at)].filter(Boolean).join(' \u00b7 ');
        main.append(meta);

        const actions = document.createElement('div');
        actions.className = 'ra-card-actions';

        const editBtn = document.createElement('button');
        editBtn.type = 'button';
        editBtn.className = 'ra-mini-btn';
        editBtn.textContent = 'Edit';
        editBtn.addEventListener('click', () => openNoteEditor(note));

        const delBtn = document.createElement('button');
        delBtn.type = 'button';
        delBtn.className = 'ra-mini-btn ra-mini-danger';
        delBtn.textContent = 'Delete';
        delBtn.addEventListener('click', () => deleteNote(note.id));

        actions.append(editBtn, delBtn);
        card.append(main, actions);
        container.append(card);
    }
}

function renderAllAnnotations() {
    updateAnnotationCounts();
    renderBookmarksList();
    renderHighlightsList();
    renderNotesList();
    syncQuickBookmarkIcon();
    controller?.setHighlights?.(annotations.highlights);
}

/* ---------- Selection Action Bar ---------- */

function isTouchSelectionLayout() {
    return (
        window.matchMedia?.('(pointer: coarse)').matches ||
        window.matchMedia?.('(hover: none)').matches ||
        (window.innerWidth || 360) <= 768
    );
}

function hideSelectionBar() {
    const bar = $('selection-bar');
    if (bar) {
        bar.hidden = true;
        bar.classList.remove('is-docked', 'is-docked-bottom', 'is-docked-top');
    }
    activeSelection = null;
}

function handleTextSelect(selection) {
    const bar = $('selection-bar');
    if (!bar) return;
    if (!selection || !selection.text) {
        hideSelectionBar();
        return;
    }
    activeSelection = selection;
    bar.hidden = false;

    const vw = window.innerWidth || 360;
    const vh = window.innerHeight || 640;
    const rect = selection.rect || { left: vw / 2, top: vh / 2, right: vw / 2, bottom: vh / 2, width: 0, height: 0 };

    // On phones/tablets, Android and iOS render an OS text-selection toolbar directly above/below
    // the highlighted words that cannot be covered by web z-index. Dock our highlight bar cleanly
    // at the opposite viewport edge (bottom by default, top when selection is in the lower third).
    if (isTouchSelectionLayout()) {
        bar.style.left = '';
        bar.style.top = '';
        const nearBottom = (rect.bottom || rect.top || 0) > vh * 0.65;
        bar.classList.add('is-docked');
        bar.classList.toggle('is-docked-top', nearBottom);
        bar.classList.toggle('is-docked-bottom', !nearBottom);
        return;
    }

    bar.classList.remove('is-docked', 'is-docked-bottom', 'is-docked-top');

    // Desktop: position floating popover nicely above or below the selected text within viewport bounds
    const barW = bar.offsetWidth || 280;
    const barH = bar.offsetHeight || 46;

    const centerX = rect.left + (rect.width || 0) / 2;
    const left = clamp(centerX - barW / 2, 12, Math.max(12, vw - barW - 12));
    let top = rect.top - barH - 12;
    if (top < 64) {
        top = Math.min(vh - barH - 72, (rect.bottom || rect.top) + 12);
    }
    top = clamp(top, 60, Math.max(60, vh - barH - 60));

    bar.style.left = `${Math.round(left)}px`;
    bar.style.top = `${Math.round(top)}px`;
}

// Keep active iframe/page text selection intact while clicking toolbar buttons
$('selection-bar')?.addEventListener('mousedown', (event) => {
    event.preventDefault();
});

document.querySelectorAll('#selection-bar [data-hl-color]').forEach((btn) => {
    btn.addEventListener('click', async () => {
        if (!activeSelection) return;
        const sel = activeSelection;
        const color = btn.dataset.hlColor || 'amber';
        hideSelectionBar();
        sel.clearSelection?.();
        await createHighlight(sel.text, color, null, sel.position);
    });
});

$('sel-note-btn')?.addEventListener('click', () => {
    if (!activeSelection) return;
    const sel = activeSelection;
    hideSelectionBar();
    sel.clearSelection?.();
    openNewHighlightEditor(sel.text, sel.position);
});

$('sel-copy-btn')?.addEventListener('click', async () => {
    if (!activeSelection) return;
    const text = activeSelection.text;
    activeSelection.clearSelection?.();
    hideSelectionBar();
    try {
        await navigator.clipboard.writeText(text);
        showToast('Copied to clipboard');
    } catch {
        showToast('Could not copy automatically');
    }
});

/* ---------- Notebook Sheet Tabs & Quick Forms ---------- */

function switchNotebookTab(tabName) {
    document.querySelectorAll('.ra-tab').forEach((tab) => {
        const active = tab.dataset.raTab === tabName;
        tab.classList.toggle('is-active', active);
        tab.setAttribute('aria-selected', active ? 'true' : 'false');
    });
    ['bookmarks', 'highlights', 'notes'].forEach((name) => {
        const panel = $(`ra-panel-${name}`);
        if (panel) panel.hidden = name !== tabName;
    });
}

document.querySelectorAll('.ra-tab').forEach((tab) => {
    tab.addEventListener('click', () => switchNotebookTab(tab.dataset.raTab));
});

$('btn-annotations')?.addEventListener('click', () => {
    updateNoteAnchorPreview();
    openSheet($('annotations-sheet'));
});

$('btn-bookmark')?.addEventListener('click', async () => {
    if (!state.position) {
        showToast('Wait for the book to finish loading');
        return;
    }
    const existing = annotations.bookmarks.find(isNearBookmark);
    if (existing) {
        switchNotebookTab('bookmarks');
        openSheet($('annotations-sheet'));
        return;
    }
    await createBookmark('');
});

$('form-add-bookmark')?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const input = $('input-bookmark-label');
    const label = input.value.trim();
    const ok = await createBookmark(label);
    if (ok) input.value = '';
});

$('btn-manual-highlight')?.addEventListener('click', () => {
    openNewHighlightEditor('', state.position || { manual: true });
});

$('form-add-note')?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const titleEl = $('input-note-title');
    const bodyEl = $('input-note-body');
    const body = bodyEl.value.trim();
    if (!body) return;
    const ok = await createNote(titleEl.value.trim(), body);
    if (ok) {
        titleEl.value = '';
        bodyEl.value = '';
    }
});

/* ---------- CRUD Operations ---------- */

async function createBookmark(customLabel) {
    if (!state.position) return false;
    try {
        const loc = currentLocationLabel();
        const data = await apiPost(`/api/books/${info.bookId}/bookmarks`, {
            format: info.format,
            file_id: Number(info.fileId),
            label: customLabel || loc,
            location_label: loc,
            position: state.position,
        });
        if (data.bookmark) {
            annotations.bookmarks.unshift(data.bookmark);
            renderAllAnnotations();
            showToast(`Bookmarked: ${data.bookmark.label}`);
            return true;
        }
    } catch (error) {
        if (error?.message !== 'locked') showToast(error.message || 'Could not save bookmark');
    }
    return false;
}

async function deleteBookmark(id) {
    try {
        await apiPost(`/api/books/${info.bookId}/bookmarks/${id}/delete`, {});
        annotations.bookmarks = annotations.bookmarks.filter((b) => b.id !== id);
        renderAllAnnotations();
        showToast('Bookmark removed');
    } catch (error) {
        if (error?.message !== 'locked') showToast(error.message || 'Could not delete bookmark');
    }
}

async function createHighlight(text, color, note, position) {
    try {
        const data = await apiPost(`/api/books/${info.bookId}/highlights`, {
            format: info.format,
            file_id: Number(info.fileId),
            selected_text: text,
            color,
            note,
            location_label: currentLocationLabel(),
            position: position || state.position || { manual: true },
        });
        if (data.highlight) {
            annotations.highlights.unshift(data.highlight);
            renderAllAnnotations();
            showToast('Highlight saved');
            return true;
        }
    } catch (error) {
        if (error?.message !== 'locked') showToast(error.message || 'Could not save highlight');
    }
    return false;
}

async function deleteHighlight(id) {
    try {
        await apiPost(`/api/books/${info.bookId}/highlights/${id}/delete`, {});
        annotations.highlights = annotations.highlights.filter((h) => h.id !== id);
        renderAllAnnotations();
        showToast('Highlight deleted');
    } catch (error) {
        if (error?.message !== 'locked') showToast(error.message || 'Could not delete highlight');
    }
}

async function createNote(title, body) {
    try {
        const data = await apiPost(`/api/books/${info.bookId}/notes`, {
            format: info.format,
            file_id: Number(info.fileId),
            title: title || null,
            body,
            location_label: state.position ? currentLocationLabel() : null,
            position: state.position || null,
        });
        if (data.note) {
            annotations.notes.unshift(data.note);
            renderAllAnnotations();
            showToast('Note saved');
            return true;
        }
    } catch (error) {
        if (error?.message !== 'locked') showToast(error.message || 'Could not save note');
    }
    return false;
}

async function deleteNote(id) {
    try {
        await apiPost(`/api/books/${info.bookId}/notes/${id}/delete`, {});
        annotations.notes = annotations.notes.filter((n) => n.id !== id);
        renderAllAnnotations();
        showToast('Note deleted');
    } catch (error) {
        if (error?.message !== 'locked') showToast(error.message || 'Could not delete note');
    }
}

/* ---------- Annotation Editor / Inspector Sheet ---------- */

function setEditorColor(color) {
    editorSelectedColor = color || 'amber';
    document.querySelectorAll('[data-editor-color]').forEach((btn) => {
        btn.setAttribute('aria-checked', btn.dataset.editorColor === editorSelectedColor ? 'true' : 'false');
    });
}

document.querySelectorAll('[data-editor-color]').forEach((btn) => {
    btn.addEventListener('click', () => setEditorColor(btn.dataset.editorColor));
});

function openNewHighlightEditor(quoteText, position) {
    editorContext = { mode: 'create-highlight', quoteText, position };
    $('editor-sheet-title').textContent = quoteText ? 'Highlight with Note' : 'Save Highlighted Quote';
    $('editor-quote-preview').hidden = !quoteText;
    $('editor-quote-preview').textContent = quoteText;
    $('editor-quote-input-wrap').hidden = Boolean(quoteText);
    $('editor-quote-input').value = '';
    $('editor-colors-wrap').hidden = false;
    setEditorColor('amber');
    $('editor-title-wrap').hidden = true;
    $('editor-body-wrap').hidden = false;
    $('editor-body-label').textContent = 'Note (optional)';
    $('editor-body-input').value = '';
    $('editor-delete-btn').hidden = true;
    openSheet($('annotation-editor-sheet'));
    (quoteText ? $('editor-body-input') : $('editor-quote-input')).focus();
}

function openHighlightEditor(hl) {
    editorContext = { mode: 'edit-highlight', item: hl };
    $('editor-sheet-title').textContent = 'Edit Highlight';
    $('editor-quote-preview').hidden = false;
    $('editor-quote-preview').textContent = hl.selected_text;
    $('editor-quote-input-wrap').hidden = true;
    $('editor-colors-wrap').hidden = false;
    setEditorColor(hl.color || 'amber');
    $('editor-title-wrap').hidden = true;
    $('editor-body-wrap').hidden = false;
    $('editor-body-label').textContent = 'Note (optional)';
    $('editor-body-input').value = hl.note || '';
    $('editor-delete-btn').hidden = false;
    openSheet($('annotation-editor-sheet'));
}

function openNoteEditor(note) {
    editorContext = { mode: 'edit-note', item: note };
    $('editor-sheet-title').textContent = 'Edit Note';
    $('editor-quote-preview').hidden = true;
    $('editor-quote-input-wrap').hidden = true;
    $('editor-colors-wrap').hidden = true;
    $('editor-title-wrap').hidden = false;
    $('editor-title-label').textContent = 'Title (optional)';
    $('editor-title-input').value = note.title || '';
    $('editor-body-wrap').hidden = false;
    $('editor-body-label').textContent = 'Note';
    $('editor-body-input').value = note.body || '';
    $('editor-delete-btn').hidden = false;
    openSheet($('annotation-editor-sheet'));
}

function openBookmarkEditor(bm) {
    editorContext = { mode: 'edit-bookmark', item: bm };
    $('editor-sheet-title').textContent = 'Rename Bookmark';
    $('editor-quote-preview').hidden = true;
    $('editor-quote-input-wrap').hidden = true;
    $('editor-colors-wrap').hidden = true;
    $('editor-title-wrap').hidden = false;
    $('editor-title-label').textContent = 'Bookmark label';
    $('editor-title-input').value = bm.label || '';
    $('editor-body-wrap').hidden = true;
    $('editor-delete-btn').hidden = false;
    openSheet($('annotation-editor-sheet'));
    $('editor-title-input').focus();
}

$('editor-delete-btn')?.addEventListener('click', async () => {
    if (!editorContext?.item) return;
    const ctxMode = editorContext.mode;
    const itemId = editorContext.item.id;
    closeSheet($('annotation-editor-sheet'));
    if (ctxMode === 'edit-highlight') await deleteHighlight(itemId);
    else if (ctxMode === 'edit-note') await deleteNote(itemId);
    else if (ctxMode === 'edit-bookmark') await deleteBookmark(itemId);
});

$('annotation-editor-form')?.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (!editorContext) return;

    try {
        if (editorContext.mode === 'create-highlight') {
            const quote = editorContext.quoteText || $('editor-quote-input').value.trim();
            if (!quote) {
                showToast('Please enter a passage to highlight');
                return;
            }
            const note = $('editor-body-input').value.trim() || null;
            const ok = await createHighlight(quote, editorSelectedColor, note, editorContext.position);
            if (ok) closeSheet($('annotation-editor-sheet'));
        } else if (editorContext.mode === 'edit-highlight') {
            const hl = editorContext.item;
            const data = await apiPost(`/api/books/${info.bookId}/highlights/${hl.id}/update`, {
                color: editorSelectedColor,
                note: $('editor-body-input').value.trim(),
            });
            if (data.highlight) {
                const idx = annotations.highlights.findIndex((h) => h.id === hl.id);
                if (idx !== -1) annotations.highlights[idx] = data.highlight;
                renderAllAnnotations();
                showToast('Highlight updated');
            }
            closeSheet($('annotation-editor-sheet'));
        } else if (editorContext.mode === 'edit-note') {
            const note = editorContext.item;
            const body = $('editor-body-input').value.trim();
            if (!body) {
                showToast('Note text cannot be empty');
                return;
            }
            const data = await apiPost(`/api/books/${info.bookId}/notes/${note.id}/update`, {
                title: $('editor-title-input').value.trim() || null,
                body,
            });
            if (data.note) {
                const idx = annotations.notes.findIndex((n) => n.id === note.id);
                if (idx !== -1) annotations.notes[idx] = data.note;
                renderAllAnnotations();
                showToast('Note updated');
            }
            closeSheet($('annotation-editor-sheet'));
        } else if (editorContext.mode === 'edit-bookmark') {
            const bm = editorContext.item;
            const label = $('editor-title-input').value.trim();
            if (!label) {
                showToast('Label cannot be empty');
                return;
            }
            const data = await apiPost(`/api/books/${info.bookId}/bookmarks/${bm.id}/update`, { label });
            if (data.bookmark) {
                const idx = annotations.bookmarks.findIndex((b) => b.id === bm.id);
                if (idx !== -1) annotations.bookmarks[idx] = data.bookmark;
                renderAllAnnotations();
                showToast('Bookmark renamed');
            }
            closeSheet($('annotation-editor-sheet'));
        }
    } catch (error) {
        if (error?.message !== 'locked') showToast(error.message || 'Could not save changes');
    }
});

/* ------------------------------------------------------------------ seek slider */

let seekFrame = 0;
$('reader-slider').addEventListener('input', (event) => {
    sliderDragging = true;
    const fraction = Number(event.target.value) / 1000;
    $('reader-percent').textContent = percentText(fraction);
    cancelAnimationFrame(seekFrame);
    seekFrame = requestAnimationFrame(() => controller?.seek?.(fraction));
});
$('reader-slider').addEventListener('change', () => {
    sliderDragging = false;
    window.setTimeout(() => scheduleHideChrome(2500), 0);
});

/* ------------------------------------------------------------------ keyboard & edge buttons */

document.addEventListener('keydown', (event) => {
    if (event.target instanceof HTMLInputElement || event.target instanceof HTMLTextAreaElement || event.defaultPrevented) return;
    if (document.querySelector('.rs-root.is-open')) return;
    if (event.key === 'ArrowRight' || event.key === 'PageDown') controller?.nextKey?.() ?? controller?.next?.();
    else if (event.key === 'ArrowLeft' || event.key === 'PageUp') controller?.prevKey?.() ?? controller?.prev?.();
});
$('edge-left').addEventListener('click', () => controller?.left?.() ?? controller?.prev?.());
$('edge-right').addEventListener('click', () => controller?.right?.() ?? controller?.next?.());

/* ------------------------------------------------------------------ loading the book bytes */

async function fetchBookBlob() {
    setLoading('Preparing book\u2026');

    // Offline-first for explicitly pinned books in this browser's IndexedDB
    if (window.MythosOffline && window.MythosOffline.isSupported()) {
        const pinned = await window.MythosOffline.getPinnedBook(info.bookId, info.fileId);
        if (pinned && pinned.blob) {
            setLoading('Opening offline copy\u2026', 100);
            window.setTimeout(() => showToast('Opened from offline cache'), 400);
            return {
                blob: pinned.blob,
                source: {
                    filename: pinned.filename || info.filename,
                    format: pinned.format || info.format,
                    size: pinned.size || pinned.blob.size,
                    mime: pinned.mime || pinned.blob.type,
                },
            };
        }
    }

    const sourceResponse = await fetch(`/api/books/${info.bookId}/files/${info.fileId}/source`, {
        headers: { Accept: 'application/json', 'X-Requested-With': 'fetch' },
        credentials: 'same-origin',
    });
    if (sourceResponse.status === 401) {
        redirectToLock();
        throw new Error('locked');
    }
    if (!sourceResponse.ok) {
        const body = await sourceResponse.json().catch(() => ({}));
        throw new Error(body.error || 'The server could not provide this file.');
    }
    const source = await sourceResponse.json();

    const sameOrigin = source.url.startsWith('/');
    const response = await fetch(source.url, { credentials: sameOrigin ? 'same-origin' : 'omit' });
    if (!response.ok) {
        throw new Error(`Storage returned ${response.status}. If this keeps happening, check the bucket CORS policy.`);
    }

    const total = Number(response.headers.get('content-length')) || Number(source.size) || 0;
    if (!response.body || !total) {
        setLoading('Downloading book\u2026');
        return { blob: await response.blob(), source };
    }

    const readerStream = response.body.getReader();
    const chunks = [];
    let received = 0;
    for (;;) {
        const { done, value } = await readerStream.read();
        if (done) break;
        chunks.push(value);
        received += value.length;
        setLoading(`Downloading book\u2026 ${percentText(received / total)}`, (received / total) * 100);
    }
    return { blob: new Blob(chunks, { type: source.mime || 'application/octet-stream' }), source };
}

/* ------------------------------------------------------------------ boot */

const ENGINES = {
    foliate: () => import('./engine-foliate.js'),
    pdf: () => import('./engine-pdf.js'),
    txt: () => import('./engine-txt.js'),
};

async function boot() {
    syncSettingsUi();
    applyTheme();
    renderAllAnnotations();
    showChrome(true);

    if (!ENGINES[info.engine]) {
        $('btn-settings').hidden = true;
        $('btn-bookmark').hidden = true;
        showError(
            'Not readable in the browser',
            'CBR comics use RAR compression, which browsers cannot open. Download the file to read it in a comic app, '
            + 'or convert it to CBZ and attach that as another format of this book.',
        );
        return;
    }

    try {
        const [{ blob, source }, engine] = await Promise.all([fetchBookBlob(), ENGINES[info.engine]()]);
        setLoading('Opening book\u2026');

        const ctx = {
            stage: $('reader-stage'),
            info,
            prefs,
            saved: info.saved?.position || null,
            initialTarget: info.initialTarget || null,
            blob,
            filename: source.filename || info.filename,
            colors: () => THEMES[resolvedTheme()],
            report,
            setLoading,
            setKind: (kind) => {
                reader.dataset.kind = kind;
            },
            setToc: renderToc,
            toggleChrome,
            showChrome,
            markActivity,
            onTextSelect: handleTextSelect,
            onHighlightClick: (highlightId) => {
                const hl = annotations.highlights.find((h) => h.id === highlightId);
                if (hl) openHighlightEditor(hl);
            },
            edgeButtons: (visible) => {
                $('edge-left').hidden = !visible;
                $('edge-right').hidden = !visible;
            },
            fail: showError,
        };

        const mountPromise = engine.mount(ctx);
        let timeoutId = 0;
        const timeoutPromise = new Promise((_, reject) => {
            timeoutId = window.setTimeout(() => {
                reject(new Error(`Timed out during "${currentLoadingStep}". Try reloading or downloading the file.`));
            }, 15000);
        });
        try {
            controller = await Promise.race([mountPromise, timeoutPromise]);
        } finally {
            window.clearTimeout(timeoutId);
        }
        applyTheme();
        controller.applyPrefs?.(prefs, '*');
        controller.setHighlights?.(annotations.highlights);
        $('reader-slider').disabled = typeof controller.seek !== 'function';

        const hlHint = $('hl-hint-text');
        if (hlHint && !controller.supportsSelection) {
            hlHint.textContent = 'Save memorable passages anchored to the current page.';
        }

        hideLoading();
        readyToSave = true;
        startReadingSession();
        scheduleHideChrome(2600);
    } catch (error) {
        if (error && error.message === 'locked') return;
        console.error(error);
        showError('This book could not be opened', error?.message || 'An unexpected error occurred while opening the file.');
    }
}

boot();
