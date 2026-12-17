(() => {
    const csrfMeta = document.querySelector('meta[name="mythos-csrf"]');
    const idleMeta = document.querySelector('meta[name="mythos-idle-minutes"]');
    const curtain = document.getElementById('privacy-curtain');

    const csrfToken = csrfMeta ? csrfMeta.getAttribute('content') || '' : '';
    const idleMinutes = Math.max(1, parseInt(idleMeta ? idleMeta.getAttribute('content') || '15' : '15', 10));

    // Timestamp until which a hide/unload is treated as in-app navigation (expires so a cancelled
    // navigation can never leave the lock-on-hide protection permanently disabled).
    let internalNavigationUntil = 0;
    let isLocked = false;

    // Reserved for Phase 2 mobile uploads so native file pickers don't falsely trigger tab-switch lock
    window.__mythosFilePickerOpen = false;

    // Lets scripts that navigate programmatically (e.g. the reader's exit button) avoid a false lock
    window.__mythosMarkInternalNavigation = () => {
        internalNavigationUntil = Date.now() + 3000;
    };

    function showCurtain() {
        if (curtain) {
            curtain.hidden = false;
        }
    }

    function redirectToLockScreen() {
        const currentPath = window.location.pathname + window.location.search;
        const target = currentPath && currentPath !== '/' && currentPath !== '/library'
            ? '/?locked=1&next=' + encodeURIComponent(currentPath)
            : '/?locked=1';
        window.location.replace(target);
    }

    function triggerServerLock() {
        if (isLocked) return;
        isLocked = true;
        showCurtain();

        const formData = new FormData();
        formData.append('_csrf', csrfToken);

        // sendBeacon reliably delivers the lock request even as the tab closes or backgrounds
        if (typeof navigator.sendBeacon === 'function') {
            navigator.sendBeacon('/lock', formData);
        } else {
            fetch('/lock', {
                method: 'POST',
                body: formData,
                keepalive: true,
                credentials: 'same-origin',
            }).catch(() => {});
        }
    }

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
            triggerServerLock();
        } else if (document.visibilityState === 'visible' && isLocked) {
            redirectToLockScreen();
        }
    });

    // Closing the tab or navigating away externally -> immediately lock on server
    window.addEventListener('pagehide', () => {
        if (Date.now() >= internalNavigationUntil) {
            triggerServerLock();
        }
    });

    // If browser restores a snapshot from Back/Forward cache, never expose private content
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            showCurtain();
            redirectToLockScreen();
        }
    });

    // Lightweight heartbeat ONLY while tab is actively visible (keeps long reading sessions alive)
    const heartbeatMs = Math.max(60000, Math.floor((idleMinutes * 60 * 1000) / 3));
    window.setInterval(async () => {
        if (isLocked || document.visibilityState !== 'visible') {
            return;
        }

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
                showCurtain();
                redirectToLockScreen();
            }
        } catch {
            // Transient offline drop; server idle timeout remains as fallback
        }
    }, heartbeatMs);
})();
