/* Mythos Library — mobile app shell behaviour (bottom sheet, back navigation, PWA bits) */
(() => {
    const root = document.documentElement;

    // Installed (home-screen) app: the CSS uses this to add native-style spacing
    const standaloneQuery = window.matchMedia('(display-mode: standalone)');
    const applyStandalone = () => {
        root.classList.toggle('is-standalone', standaloneQuery.matches || window.navigator.standalone === true);
    };
    applyStandalone();
    standaloneQuery.addEventListener?.('change', applyStandalone);

    // ---- "More" bottom sheet ----------------------------------------------------------------
    const sheetRoot = document.getElementById('more-sheet');
    const openButton = document.getElementById('more-open');
    const sheet = sheetRoot ? sheetRoot.querySelector('.sheet') : null;

    function openSheet() {
        if (!sheetRoot) return;
        sheetRoot.hidden = false;
        // next frame so the CSS transition runs
        requestAnimationFrame(() => sheetRoot.classList.add('is-open'));
        openButton?.setAttribute('aria-expanded', 'true');
        const first = sheetRoot.querySelector('.sheet-item:not(.is-disabled)');
        first?.focus({ preventScroll: true });
    }

    function closeSheet() {
        if (!sheetRoot || sheetRoot.hidden) return;
        sheetRoot.classList.remove('is-open');
        if (sheet) sheet.style.transform = '';
        openButton?.setAttribute('aria-expanded', 'false');
        window.setTimeout(() => {
            if (!sheetRoot.classList.contains('is-open')) sheetRoot.hidden = true;
        }, 220);
        openButton?.focus({ preventScroll: true });
    }

    openButton?.addEventListener('click', openSheet);
    sheetRoot?.querySelectorAll('[data-sheet-close]').forEach((el) => el.addEventListener('click', closeSheet));
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') closeSheet();
    });

    // Swipe the sheet down to dismiss
    if (sheet) {
        let startY = 0;
        let delta = 0;
        let dragging = false;

        sheet.addEventListener('touchstart', (event) => {
            if (event.touches.length !== 1) return;
            startY = event.touches[0].clientY;
            delta = 0;
            dragging = true;
            sheet.style.transition = 'none';
        }, { passive: true });

        sheet.addEventListener('touchmove', (event) => {
            if (!dragging) return;
            delta = Math.max(0, event.touches[0].clientY - startY);
            sheet.style.transform = `translateY(${delta}px)`;
        }, { passive: true });

        const endDrag = () => {
            if (!dragging) return;
            dragging = false;
            sheet.style.transition = '';
            if (delta > 90) {
                closeSheet();
            } else {
                sheet.style.transform = '';
            }
        };
        sheet.addEventListener('touchend', endDrag);
        sheet.addEventListener('touchcancel', endDrag);
    }

    // ---- Back buttons: use browser history only when returning to the exact referrer ---------
    // Prevents navigation loops (e.g. Edit -> Save -> Detail -> Back bouncing back into Edit)
    // while still preserving scroll position when going Shelf -> Detail -> Back to Shelf.
    document.querySelectorAll('[data-back]').forEach((link) => {
        link.addEventListener('click', (event) => {
            if (event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey) return;
            let matchesReferrer = false;
            try {
                if (document.referrer !== '') {
                    const refUrl = new URL(document.referrer);
                    const targetUrl = new URL(link.getAttribute('href') || '', window.location.origin);
                    matchesReferrer = refUrl.origin === window.location.origin && refUrl.pathname === targetUrl.pathname;
                }
            } catch {
                matchesReferrer = false;
            }
            if (matchesReferrer && window.history.length > 1) {
                event.preventDefault();
                window.__mythosMarkInternalNavigation?.();
                window.history.back();
            }
        });
    });

    // ---- Keep bottom tab bar visible when Firefox/mobile dynamic toolbar shifts viewport -----
    const tabbar = document.querySelector('.tabbar');
    if (tabbar && window.visualViewport) {
        let rafId = 0;
        const syncTabbarViewport = () => {
            rafId = 0;
            if (window.getComputedStyle(tabbar).display === 'none') {
                if (tabbar.dataset.vvOffset && tabbar.dataset.vvOffset !== '0') {
                    tabbar.style.bottom = '';
                    tabbar.dataset.vvOffset = '0';
                }
                return;
            }
            const vv = window.visualViewport;
            if (!vv || vv.scale > 1.05) {
                tabbar.style.bottom = '';
                tabbar.dataset.vvOffset = '0';
                return;
            }
            const currentOffset = parseFloat(tabbar.dataset.vvOffset || '0') || 0;
            const rect = tabbar.getBoundingClientRect();
            const naturalBottom = rect.bottom + currentOffset;
            const visibleBottom = vv.offsetTop + vv.height;
            const hiddenBelow = Math.round(naturalBottom - visibleBottom);

            // Offset only for browser dynamic toolbars (1–140px), never for on-screen keyboards
            if (hiddenBelow > 1 && hiddenBelow <= 140) {
                if (hiddenBelow !== currentOffset) {
                    tabbar.style.bottom = `${hiddenBelow}px`;
                    tabbar.dataset.vvOffset = String(hiddenBelow);
                }
            } else if (currentOffset !== 0) {
                tabbar.style.bottom = '';
                tabbar.dataset.vvOffset = '0';
            }
        };

        const scheduleTabbarSync = () => {
            if (!rafId) rafId = requestAnimationFrame(syncTabbarViewport);
        };

        window.visualViewport.addEventListener('resize', scheduleTabbarSync, { passive: true });
        window.visualViewport.addEventListener('scroll', scheduleTabbarSync, { passive: true });
        window.addEventListener('scroll', scheduleTabbarSync, { passive: true });
        window.addEventListener('pageshow', scheduleTabbarSync);
        scheduleTabbarSync();
    }

    // ---- Service worker (static assets only; never caches private pages or books) ------------
    if ('serviceWorker' in navigator && (window.isSecureContext || location.hostname === 'localhost' || location.hostname === '127.0.0.1')) {
        window.addEventListener('load', () => {
            navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {});
        });
    }

    // ---- Sync any queued offline reading progress once back online ---------------------------
    const csrfToken = document.querySelector('meta[name="mythos-csrf"]')?.getAttribute('content') || '';
    if (window.MythosOffline && csrfToken) {
        const tryFlush = () => {
            if (!navigator.onLine) return;
            window.MythosOffline.flushPendingProgress(csrfToken).catch(() => {});
        };
        window.addEventListener('online', tryFlush);
        window.addEventListener('load', tryFlush);
    }
})();
