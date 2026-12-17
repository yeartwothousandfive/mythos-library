/* Mythos Library — reader shell: loading, chrome, settings, progress saving.
   Engines (foliate-js / PDF.js / plain text) plug in through a small controller contract:

     mount(ctx) -> {
       prev(), next(),               // page turning
       seek(fraction),               // 0..1 seek from the slider
       applyPrefs(prefs, key),       // text size, font, flow, fit, ...
       applyTheme(name, colors),     // 'dark' | 'light' | 'sepia'
       toc: [{ label, depth, key }], // optional
       goToToc(item),                // optional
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
};

const prefs = Object.assign(
    { theme: 'auto', fontSize: 100, fontFamily: 'publisher', lineHeight: 1.6, flow: 'paginated', justify: true, comicFit: 'page', mangaMode: false },
    parseJson(reader.dataset.preferences, {}),
);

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
        const open = document.querySelector('.rs-root.is-open');
        if (open) closeSheet(open);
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

const state = { fraction: 0, position: null, label: null };
let saveTimer = 0;
let lastSavedJson = '';
let readyToSave = false;
let sliderDragging = false;

function percentText(fraction) {
    return `${Math.round(clamp(fraction, 0, 1) * 100)}%`;
}

function report({ fraction, position, label, chapter, tocKey, where }) {
    if (Number.isFinite(fraction)) state.fraction = clamp(fraction, 0, 1);
    if (position) state.position = position;
    state.label = label ?? where ?? state.label;

    if (!sliderDragging) $('reader-slider').value = String(Math.round(state.fraction * 1000));
    $('reader-percent').textContent = percentText(state.fraction);
    $('reader-position').textContent = where || label || '';
    if (chapter) $('reader-chapter').textContent = chapter;
    $('reader-mini').textContent = [percentText(state.fraction), where || label].filter(Boolean).join(' \u00b7 ');
    markCurrentToc(tocKey);

    if (readyToSave && position) scheduleSave();
}

function savePayload() {
    return {
        _csrf: csrfToken,
        format: info.format,
        file_id: Number(info.fileId),
        position: state.position,
        label: state.label,
        percent: Math.round(state.fraction * 10000) / 100,
    };
}

function scheduleSave() {
    window.clearTimeout(saveTimer);
    saveTimer = window.setTimeout(() => saveProgress(false), 1500);
}

function saveProgress(useBeacon) {
    window.clearTimeout(saveTimer);
    if (!state.position) return;
    const payload = savePayload();
    const json = JSON.stringify(payload);
    if (json === lastSavedJson) return;
    lastSavedJson = json;

    const url = `/api/books/${info.bookId}/progress`;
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
    }).then((response) => {
        if (response.status === 401) redirectToLock();
    }).catch(() => {
        lastSavedJson = ''; // retry on the next movement
    });
}

// Save right before the page is hidden or closed (listener on window/capture runs before the session guard's)
window.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'hidden') saveProgress(true);
}, true);
document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'hidden') saveProgress(true);
}, true);
window.addEventListener('pagehide', () => saveProgress(true), true);
$('reader-exit').addEventListener('click', () => saveProgress(false));
document.querySelectorAll('.rs-format').forEach((link) => {
    link.addEventListener('click', () => saveProgress(false));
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
    if (event.target instanceof HTMLInputElement || event.defaultPrevented) return;
    if (document.querySelector('.rs-root.is-open')) return;
    if (event.key === 'ArrowRight' || event.key === 'PageDown') controller?.nextKey?.() ?? controller?.next?.();
    else if (event.key === 'ArrowLeft' || event.key === 'PageUp') controller?.prevKey?.() ?? controller?.prev?.();
});
$('edge-left').addEventListener('click', () => controller?.left?.() ?? controller?.prev?.());
$('edge-right').addEventListener('click', () => controller?.right?.() ?? controller?.next?.());

/* ------------------------------------------------------------------ loading the book bytes */

async function fetchBookBlob() {
    setLoading('Preparing book\u2026');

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
    showChrome(true);

    if (!ENGINES[info.engine]) {
        $('btn-settings').hidden = true;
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
        $('reader-slider').disabled = typeof controller.seek !== 'function';

        hideLoading();
        readyToSave = true;
        scheduleHideChrome(2600);
    } catch (error) {
        if (error && error.message === 'locked') return;
        console.error(error);
        showError('This book could not be opened', error?.message || 'An unexpected error occurred while opening the file.');
    }
}

boot();
