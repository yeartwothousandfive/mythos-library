/* Mythos Library — reading progress sync, cross-device conflict banner & session tracking. */

import {
    $,
    apiPost,
    clamp,
    csrfToken,
    info,
    percentText,
    redirectToLock,
    showToast,
} from './dom.js';
import { markCurrentToc, showChrome } from './chrome.js';

export const state = { fraction: 0, position: null, label: null, chapter: null };

let saveTimer = 0;
let lastSavedJson = '';
let readyToSave = false;
let sliderDragging = false;
let lastKnownServerUpdatedAt = typeof info.saved?.updated_at === 'string' ? info.saved.updated_at : null;
let pendingRemoteProgress = null;
let syncCheckInFlight = false;

let onReportCb = () => {};
let onJumpToCb = async () => {};

export function setReadyToSave(ready) {
    readyToSave = Boolean(ready);
}

export function setSliderDragging(dragging) {
    sliderDragging = Boolean(dragging);
}

export function currentPercentNumber() {
    return Math.round(clamp(state.fraction, 0, 1) * 10000) / 100;
}

export function currentLocationLabel() {
    const parts = [];
    if (state.chapter) parts.push(state.chapter);
    if (state.label && state.label !== state.chapter) parts.push(state.label);
    if (parts.length === 0) parts.push(percentText(state.fraction));
    return parts.join(' \u00b7 ');
}

export function report({ fraction, position, label, chapter, tocKey, where }) {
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
    onReportCb();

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

export async function checkRemoteProgress() {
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

let saveSeq = 0;

export function saveProgress(useBeacon, force = false) {
    window.clearTimeout(saveTimer);
    if (!state.position) return;
    const payload = savePayload(force);
    const json = JSON.stringify(payload);
    if (!force && json === lastSavedJson) return;
    lastSavedJson = json;
    const reqSeq = ++saveSeq;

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
        const queued = navigator.sendBeacon(url, new Blob([json], { type: 'application/json' }));
        if (!queued) {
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
        }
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
        if (reqSeq !== saveSeq) return; // Ignore stale out-of-order response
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
        if (response.ok) {
            if (typeof data?.updated_at === 'string') {
                lastKnownServerUpdatedAt = data.updated_at;
            }
            return;
        }
        if (response.status >= 500) {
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
        }
    }).catch(() => {
        if (reqSeq !== saveSeq) return;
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

export function markActivity() {
    session.lastActivityAt = Date.now();
    window.__mythosMarkActivity?.();
}

export async function startReadingSession() {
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

let lastBeaconFlushAt = 0;

export function flushReadingSession(useBeacon) {
    if (!session.id) return;
    const now = Date.now();
    if (useBeacon && (now - lastBeaconFlushAt) < 1000 && session.activeSeconds === session.lastSentSeconds) {
        return;
    }
    if (session.activeSeconds === session.lastSentSeconds && !useBeacon) return;
    const sendingSeconds = session.activeSeconds;
    if (useBeacon) lastBeaconFlushAt = now;

    const payload = {
        _csrf: csrfToken,
        duration_seconds: sendingSeconds,
        progress_end: currentPercentNumber(),
    };
    const json = JSON.stringify(payload);
    const url = `/api/books/${info.bookId}/sessions/${session.id}`;

    if (useBeacon && typeof navigator.sendBeacon === 'function') {
        if (navigator.sendBeacon(url, new Blob([json], { type: 'application/json' }))) {
            session.lastSentSeconds = sendingSeconds;
        }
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
    }).then((response) => {
        if (response.ok) {
            session.lastSentSeconds = Math.max(session.lastSentSeconds, sendingSeconds);
        }
    }).catch(() => {});
}

export function initProgress({ onReport, onJumpTo } = {}) {
    if (typeof onReport === 'function') onReportCb = onReport;
    if (typeof onJumpTo === 'function') onJumpToCb = onJumpTo;

    $('reader-sync-jump')?.addEventListener('click', async () => {
        const remote = pendingRemoteProgress;
        hideSyncBanner();
        if (!remote || !remote.position) return;
        lastKnownServerUpdatedAt = remote.updated_at || lastKnownServerUpdatedAt;
        lastSavedJson = '';
        await onJumpToCb(remote.position);
        showToast('Jumped to latest device position');
    });

    $('reader-sync-keep')?.addEventListener('click', () => {
        hideSyncBanner();
        lastSavedJson = '';
        saveProgress(false, true);
        showToast('Kept this device position');
    });

    ['pointerdown', 'keydown', 'wheel', 'touchstart'].forEach((evt) => {
        window.addEventListener(evt, markActivity, { passive: true });
    });

    // Save progress & reading session right before the page is hidden or closed
    // (capture listener runs before session-guard.js locks the session)
    const flushOnExit = (useBeacon) => {
        saveProgress(useBeacon);
        flushReadingSession(useBeacon);
    };

    // Single document visibilitychange listener (avoids duplicate beacons fired on both window & document)
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') {
            flushOnExit(true);
        } else {
            markActivity();
            checkRemoteProgress();
        }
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
    window.addEventListener('pagehide', () => {
        flushOnExit(true);
        if (session.tickTimer) {
            window.clearInterval(session.tickTimer);
            session.tickTimer = 0;
        }
        if (session.flushTimer) {
            window.clearInterval(session.flushTimer);
            session.flushTimer = 0;
        }
    }, true);
    $('reader-exit').addEventListener('click', () => flushOnExit(false));
    document.querySelectorAll('.rs-format').forEach((link) => {
        link.addEventListener('click', () => flushOnExit(false));
    });
}
