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

    // ---- Service worker (static assets only; never caches private pages or books) ------------
    if ('serviceWorker' in navigator && (window.isSecureContext || location.hostname === 'localhost' || location.hostname === '127.0.0.1')) {
        window.addEventListener('load', () => {
            navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {});
        });
    }
})();
