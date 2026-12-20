/* Mythos Library — reader themes, top/bottom chrome bars, bottom sheets, settings UI & TOC. */

import {
    $,
    THEMES,
    clamp,
    csrfToken,
    prefs,
    reader,
    readerRef,
    redirectToLock,
} from './dom.js';

let chromeTimer = 0;
let prefsSaveTimer = 0;
const pendingPrefs = {};
let tocItems = [];
let onHideSelectionCb = () => {};

/* ------------------------------------------------------------------ themes */

export function resolvedTheme() {
    if (prefs.theme === 'dark' || prefs.theme === 'light' || prefs.theme === 'sepia') {
        return prefs.theme;
    }
    return document.documentElement.getAttribute('data-theme') === 'light' ? 'light' : 'dark';
}

export function applyTheme() {
    const name = resolvedTheme();
    reader.dataset.readerTheme = name;
    document.querySelector('meta[name="theme-color"]')?.setAttribute('content', THEMES[name].bar);
    readerRef.controller?.applyTheme?.(name, THEMES[name]);
}

/* ------------------------------------------------------------------ chrome (bars) & errors */

export function showChrome(keep = false) {
    reader.classList.remove('chrome-hidden');
    window.clearTimeout(chromeTimer);
    if (!keep) scheduleHideChrome(4500);
}

export function scheduleHideChrome(delay) {
    window.clearTimeout(chromeTimer);
    chromeTimer = window.setTimeout(() => {
        if (!document.querySelector('.rs-root.is-open') && $('reader-error').hidden) {
            reader.classList.add('chrome-hidden');
        }
    }, delay);
}

export function toggleChrome() {
    if (reader.classList.contains('chrome-hidden')) {
        showChrome();
    } else {
        window.clearTimeout(chromeTimer);
        reader.classList.add('chrome-hidden');
    }
}

export function showError(title, text) {
    $('reader-loading').hidden = true;
    $('reader-error-title').textContent = title;
    $('reader-error-text').textContent = text;
    $('reader-error').hidden = false;
    showChrome(true);
}

/* ------------------------------------------------------------------ sheets */

const SHEET_FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';
const sheetLastTrigger = new WeakMap();

function getSheetFocusables(root) {
    return Array.from(root.querySelectorAll(SHEET_FOCUSABLE))
        .filter((el) => !el.closest('[hidden]') && el.offsetParent !== null);
}

export function openSheet(root) {
    if (!root) return;
    onHideSelectionCb();
    if (document.activeElement instanceof HTMLElement && !root.contains(document.activeElement)) {
        sheetLastTrigger.set(root, document.activeElement);
    }
    root.hidden = false;
    requestAnimationFrame(() => {
        root.classList.add('is-open');
        // Preserve focus if the caller already focused an input inside the sheet
        if (!root.contains(document.activeElement)) {
            const first = getSheetFocusables(root)[0];
            first?.focus({ preventScroll: true });
        }
    });
    showChrome(true);
}

export function closeSheet(root) {
    if (!root || root.hidden) return;
    root.classList.remove('is-open');
    window.setTimeout(() => {
        if (!root.classList.contains('is-open')) root.hidden = true;
    }, 240);
    const trigger = sheetLastTrigger.get(root);
    if (trigger && trigger.isConnected) {
        trigger.focus({ preventScroll: true });
    }
    scheduleHideChrome(2500);
}

/* ------------------------------------------------------------------ settings UI */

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

export function syncSettingsUi() {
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

export function setPref(key, value) {
    if (prefs[key] === value) return;
    prefs[key] = value;
    syncSettingsUi();
    if (key === 'theme') applyTheme();
    readerRef.controller?.applyPrefs?.(prefs, key);
    persistPref(key, value);
}

/* ------------------------------------------------------------------ table of contents */

export function renderToc(items) {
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
                await readerRef.controller?.goToToc?.(item);
            } catch (error) {
                console.error(error);
            }
            scheduleHideChrome(1200);
        });
        list.append(button);
    });
}

export function markCurrentToc(key) {
    if (key === undefined || key === null) return;
    let current = null;
    $('toc-list').querySelectorAll('.toc-item').forEach((el) => {
        const item = tocItems[Number(el.dataset.tocIndex)];
        const isCurrent = Boolean(item && item.key === key);
        el.classList.toggle('is-current', isCurrent);
        if (isCurrent) {
            el.dataset.current = '1';
            el.setAttribute('aria-current', 'location');
            current = el;
        } else {
            delete el.dataset.current;
            el.removeAttribute('aria-current');
        }
    });
    return current;
}

/* ------------------------------------------------------------------ wiring */

export function initChrome({ onHideSelection } = {}) {
    if (typeof onHideSelection === 'function') {
        onHideSelectionCb = onHideSelection;
    }

    // Follow the app theme while "Auto" is selected (theme.js flips data-theme on <html>)
    new MutationObserver(() => {
        if (prefs.theme === 'auto') applyTheme();
    }).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });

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
        const openSheets = document.querySelectorAll('.rs-root.is-open');
        const activeSheet = openSheets.length > 0 ? openSheets[openSheets.length - 1] : null;
        if (event.key === 'Escape') {
            if (activeSheet) {
                closeSheet(activeSheet);
            } else {
                onHideSelectionCb();
            }
            return;
        }
        if (event.key === 'Tab' && activeSheet) {
            const focusables = getSheetFocusables(activeSheet);
            if (focusables.length === 0) return;
            const first = focusables[0];
            const last = focusables[focusables.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        }
    });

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
            if (btn.dataset.action === 'zoom-in') readerRef.controller?.zoomIn?.();
            if (btn.dataset.action === 'zoom-out') readerRef.controller?.zoomOut?.();
        });
    });

    $('btn-settings').addEventListener('click', () => openSheet($('settings-sheet')));
    $('btn-toc').addEventListener('click', () => openSheet($('toc-sheet')));

    $('toc-sheet').addEventListener('transitionend', () => {
        if ($('toc-sheet').classList.contains('is-open')) {
            $('toc-list').querySelector('.is-current')?.scrollIntoView({ block: 'center' });
        }
    });
}
