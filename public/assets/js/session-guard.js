(() => {
    const csrfMeta = document.querySelector('meta[name="mythos-csrf"]');
    const idleMeta = document.querySelector('meta[name="mythos-idle-minutes"]');
    const curtain = document.getElementById('privacy-curtain');
    const curtainSub = curtain ? curtain.querySelector('.privacy-curtain-sub') : null;

    const csrfToken = csrfMeta ? csrfMeta.getAttribute('content') || '' : '';
    const idleMinutes = Math.max(1, parseInt(idleMeta ? idleMeta.getAttribute('content') || '15' : '15', 10));
    const idleMs = idleMinutes * 60 * 1000;
    // Keep heartbeats well inside the idle window (20s–5m) so active sessions never race expiry
    const heartbeatMs = Math.min(300000, Math.max(20000, Math.floor(idleMs / 3)));

    const CHANNEL_NAME = 'mythos-session-guard';
    const STORAGE_LOCK_KEY = 'mythos_lock_event';
    const tabId = Math.random().toString(36).slice(2) + '-' + Date.now().toString(36);

    // Timestamp until which a hide/unload is treated as in-app navigation (expires so a cancelled
    // navigation can never leave the lock-on-hide protection permanently disabled).
    let internalNavigationUntil = 0;
    let isLocked = false;
    let lockConfirmed = false;
    let lockReason = 'hidden';
    let inFlightLockPromise = null;
    let redirectScheduled = false;

    // Foregrounded-idle tracking: only active user interaction keeps the session alive
    let lastActivityAt = Date.now();
    let lastHeartbeatAt = Date.now();
    let lastActivityBroadcastAt = 0;
    let heartbeatInFlight = false;
    let idleTimer = null;

    // Reserved for mobile uploads so native file pickers don't falsely trigger tab-switch lock
    window.__mythosFilePickerOpen = false;

    // Lets scripts that navigate programmatically (e.g. the reader's exit button) avoid a false lock
    window.__mythosMarkInternalNavigation = () => {
        internalNavigationUntil = Date.now() + 3000;
    };

    // Cross-tab coordination channel (with localStorage fallback for browsers without BroadcastChannel)
    let channel = null;
    try {
        if (typeof BroadcastChannel === 'function') {
            channel = new BroadcastChannel(CHANNEL_NAME);
        }
    } catch {
        channel = null;
    }

    function broadcastLock(reason) {
        const payload = { type: 'lock', tabId, reason: reason || 'hidden', ts: Date.now() };
        if (channel) {
            try {
                channel.postMessage(payload);
            } catch {
                // Ignore closed/blocked channel
            }
        }
        try {
            window.localStorage.setItem(STORAGE_LOCK_KEY, JSON.stringify(payload));
        } catch {
            // Ignore private-mode / quota errors
        }
    }

    function broadcastActivity(ts) {
        if (!channel || ts - lastActivityBroadcastAt < 15000) return;
        lastActivityBroadcastAt = ts;
        try {
            channel.postMessage({ type: 'activity', tabId, ts });
        } catch {
            // Ignore closed/blocked channel
        }
    }

    let heartbeatTimer = null;

    function clearIdleTimer() {
        if (idleTimer !== null) {
            window.clearTimeout(idleTimer);
            idleTimer = null;
        }
        if (heartbeatTimer !== null && isLocked) {
            window.clearInterval(heartbeatTimer);
            heartbeatTimer = null;
        }
    }

    function showCurtain() {
        if (curtain) {
            curtain.hidden = false;
            curtain.setAttribute('aria-hidden', 'false');
        }
    }

    function updateCurtainSubtext(text) {
        if (curtainSub) {
            curtainSub.textContent = text;
        }
    }

    function buildLockFormData() {
        const formData = new FormData();
        formData.append('_csrf', csrfToken);
        return formData;
    }

    function redirectToLockScreen() {
        const currentPath = window.location.pathname + window.location.search;
        const lockedParam = lockReason === 'idle' ? 'idle' : '1';
        const target = currentPath && currentPath !== '/' && currentPath !== '/library'
            ? '/?locked=' + lockedParam + '&next=' + encodeURIComponent(currentPath)
            : '/?locked=' + lockedParam;
        window.location.replace(target);
    }

    function sendServerLockRequest() {
        if (lockConfirmed) {
            return Promise.resolve(true);
        }
        if (inFlightLockPromise) {
            return inFlightLockPromise;
        }

        const promise = fetch('/lock', {
            method: 'POST',
            body: buildLockFormData(),
            keepalive: true,
            credentials: 'same-origin',
        })
            .then((response) => {
                if (response.ok || response.status === 204 || response.status === 401 || response.status === 403) {
                    lockConfirmed = true;
                    return true;
                }
                return false;
            })
            .catch(() => false)
            .finally(() => {
                if (inFlightLockPromise === promise) {
                    inFlightLockPromise = null;
                }
            });

        inFlightLockPromise = promise;
        return promise;
    }

    function triggerServerLock(reason = 'hidden', broadcast = true) {
        if (!isLocked) {
            isLocked = true;
            lockReason = reason;
            clearIdleTimer();
            showCurtain();
            if (broadcast) {
                broadcastLock(reason);
            }
        }

        return sendServerLockRequest();
    }

    // Fail-closed return: wait for server-side session destruction before navigating to /?locked=...,
    // preventing a dropped or slow lock beacon from bouncing straight back into /library unlocked.
    async function ensureLockedAndRedirect() {
        showCurtain();
        if (redirectScheduled) return;
        redirectScheduled = true;

        try {
            let confirmed = lockConfirmed;
            if (!confirmed) {
                confirmed = await sendServerLockRequest();
                if (!confirmed) {
                    confirmed = await sendServerLockRequest();
                }
            }

            if (confirmed) {
                redirectToLockScreen();
                return;
            }
        } finally {
            if (!lockConfirmed) {
                redirectScheduled = false;
            }
        }

        updateCurtainSubtext(
            navigator.onLine === false
                ? 'Offline — waiting for connection to finish locking. Tap to retry.'
                : 'Could not reach server to finish locking. Tap to retry.'
        );
    }

    function handleExternalLock(reason) {
        if (isLocked) return;
        isLocked = true;
        lockReason = reason || 'other-tab';
        clearIdleTimer();
        showCurtain();

        if (document.visibilityState === 'visible') {
            ensureLockedAndRedirect();
        }
    }

    function handleCrossTabMessage(msg) {
        if (!msg || typeof msg !== 'object' || msg.tabId === tabId) return;
        if (msg.type === 'lock') {
            handleExternalLock(msg.reason);
        } else if (msg.type === 'activity' && !isLocked && typeof msg.ts === 'number') {
            if (msg.ts > lastActivityAt) {
                lastActivityAt = msg.ts;
            }
        }
    }

    if (channel) {
        channel.addEventListener('message', (event) => {
            handleCrossTabMessage(event.data);
        });
    }

    window.addEventListener('storage', (event) => {
        if (event.key !== STORAGE_LOCK_KEY || !event.newValue) return;
        try {
            handleCrossTabMessage(JSON.parse(event.newValue));
        } catch {
            // Ignore malformed storage payload
        }
    });

    async function sendHeartbeat() {
        if (isLocked || heartbeatInFlight || document.visibilityState !== 'visible') {
            return;
        }

        const now = Date.now();
        if (now - lastActivityAt >= idleMs) {
            triggerServerLock('idle');
            ensureLockedAndRedirect();
            return;
        }

        // Only extend the server session if real user activity occurred since the last heartbeat
        if (lastActivityAt <= lastHeartbeatAt) {
            return;
        }

        heartbeatInFlight = true;
        try {
            const response = await fetch('/heartbeat', {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'fetch',
                    'X-CSRF-Token': csrfToken,
                },
                credentials: 'same-origin',
            });

            if (response.status === 401 || response.status === 403) {
                isLocked = true;
                lockConfirmed = true;
                lockReason = 'idle';
                clearIdleTimer();
                showCurtain();
                broadcastLock('idle');
                redirectToLockScreen();
                return;
            }

            if (response.ok) {
                lastHeartbeatAt = Date.now();
            }
        } catch {
            // Transient offline drop; client & server idle timeouts remain as fallback
        } finally {
            heartbeatInFlight = false;
        }
    }

    function scheduleIdleTimer() {
        clearIdleTimer();
        if (isLocked) return;

        const remaining = Math.max(0, idleMs - (Date.now() - lastActivityAt));
        idleTimer = window.setTimeout(() => {
            idleTimer = null;
            if (isLocked) return;

            if (window.__mythosFilePickerOpen === true) {
                idleTimer = window.setTimeout(scheduleIdleTimer, 5000);
                return;
            }

            const elapsed = Date.now() - lastActivityAt;
            if (elapsed >= idleMs) {
                triggerServerLock('idle');
                if (document.visibilityState === 'visible') {
                    ensureLockedAndRedirect();
                }
            } else {
                scheduleIdleTimer();
            }
        }, remaining + 50);
    }

    function markUserActivity() {
        if (isLocked || document.visibilityState !== 'visible') return;
        const now = Date.now();
        lastActivityAt = now;
        broadcastActivity(now);

        // If user resumes interacting after a long quiet spell, refresh the server session right away
        if (now - lastHeartbeatAt >= heartbeatMs) {
            sendHeartbeat();
        }
    }

    // Exposed so reader iframes (foliate-js, PDF.js, TXT) report real reading activity
    window.__mythosMarkActivity = markUserActivity;

    // Bounded OS file-picker guard so opening file pickers on mobile (/manage, /books/edit, /system)
    // does not trigger false tab-switch lockouts while never leaving auto-lock disabled indefinitely.
    let filePickerResetTimer = 0;
    function markFilePickerOpen() {
        window.__mythosFilePickerOpen = true;
        window.clearTimeout(filePickerResetTimer);
        filePickerResetTimer = window.setTimeout(() => {
            window.__mythosFilePickerOpen = false;
            if (!isLocked && document.visibilityState === 'hidden') {
                triggerServerLock('hidden');
            }
        }, 90000);
    }
    window.__mythosMarkFilePickerOpen = markFilePickerOpen;

    document.addEventListener('click', (event) => {
        const target = event.target;
        if (target instanceof HTMLInputElement && target.type === 'file') {
            markFilePickerOpen();
        }
    }, true);

    window.addEventListener('focus', () => {
        if (window.__mythosFilePickerOpen === true) {
            window.setTimeout(() => {
                window.__mythosFilePickerOpen = false;
                window.clearTimeout(filePickerResetTimer);
            }, 600);
        }
    });

    ['pointerdown', 'keydown', 'wheel', 'touchstart', 'scroll'].forEach((evt) => {
        window.addEventListener(evt, markUserActivity, { passive: true, capture: true });
    });

    // Track intentional in-app navigation so pagehide doesn't lock during normal link clicks
    document.addEventListener('click', (event) => {
        const target = event.target;
        if (!(target instanceof Element)) return;
        const link = target.closest('a[href]');
        if (!link) return;

        if (
            link.getAttribute('target') === '_blank' ||
            link.hasAttribute('download') ||
            event.metaKey ||
            event.ctrlKey ||
            event.shiftKey ||
            event.altKey
        ) {
            return;
        }

        try {
            const url = new URL(link.getAttribute('href') || '', window.location.origin);
            if (url.origin === window.location.origin) {
                internalNavigationUntil = Date.now() + 3000;
            }
        } catch {
            // Ignore malformed URLs
        }
    }, true);

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        try {
            const url = new URL(form.action || window.location.href, window.location.origin);
            if (url.origin === window.location.origin) {
                internalNavigationUntil = Date.now() + 3000;
                if (url.pathname === '/logout') {
                    isLocked = true;
                    clearIdleTimer();
                    showCurtain();
                    broadcastLock('logout');
                }
            }
        } catch {
            // Ignore malformed URLs
        }
    }, true);

    // Back/forward, reload and the Android system back gesture are same-origin navigations that never
    // pass through a link click. The Navigation API reports them, so they do not trigger a false lock.
    // (Closing the tab, or leaving for another site, does not fire a same-origin navigate event.)
    if (window.navigation && typeof window.navigation.addEventListener === 'function') {
        window.navigation.addEventListener('navigate', (event) => {
            try {
                const destination = new URL(event.destination.url);
                if (destination.origin === window.location.origin) {
                    internalNavigationUntil = Date.now() + 3000;
                }
            } catch {
                // Ignore malformed URLs
            }
        });
    }

    // Switching tabs, switching apps, minimizing, or locking screen -> immediately lock on server
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') {
            if (window.__mythosFilePickerOpen === true) {
                return;
            }
            // Browsers also report "hidden" while a same-site page is being replaced; that is not a tab switch.
            if (Date.now() < internalNavigationUntil) {
                return;
            }
            triggerServerLock('hidden');
        } else if (document.visibilityState === 'visible') {
            if (isLocked) {
                ensureLockedAndRedirect();
            } else if (Date.now() - lastActivityAt >= idleMs) {
                triggerServerLock('idle');
                ensureLockedAndRedirect();
            }
        }
    });

    // Closing the tab or navigating away externally -> immediately lock on server
    window.addEventListener('pagehide', () => {
        if (Date.now() >= internalNavigationUntil) {
            if (!isLocked) {
                triggerServerLock('pagehide');
            }
            if (!lockConfirmed && typeof navigator.sendBeacon === 'function') {
                navigator.sendBeacon('/lock', buildLockFormData());
            }
        }
    });

    // If browser restores a snapshot from Back/Forward cache, destroy session and never expose private content
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            triggerServerLock('bfcache');
            ensureLockedAndRedirect();
        }
    });

    // Automatically finish locking once connectivity returns if the device was offline on return
    window.addEventListener('online', () => {
        if (isLocked && !lockConfirmed && document.visibilityState === 'visible') {
            ensureLockedAndRedirect();
        }
    });

    if (curtain) {
        curtain.addEventListener('click', () => {
            if (isLocked && !lockConfirmed) {
                ensureLockedAndRedirect();
            }
        });
    }

    scheduleIdleTimer();
    heartbeatTimer = window.setInterval(sendHeartbeat, heartbeatMs);
})();
