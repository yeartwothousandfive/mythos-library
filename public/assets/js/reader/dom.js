/* Mythos Library — shared reader DOM references, parsed bootstrap metadata & helpers. */

export const reader = document.getElementById('reader');
export const $ = (id) => document.getElementById(id);

export const csrfToken = document.querySelector('meta[name="mythos-csrf"]')?.getAttribute('content') || '';

export const parseJson = (raw, fallback) => {
    try {
        const value = JSON.parse(raw || '');
        return value ?? fallback;
    } catch {
        return fallback;
    }
};

export const info = {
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

export const prefs = Object.assign(
    { theme: 'auto', fontSize: 100, fontFamily: 'publisher', lineHeight: 1.6, flow: 'paginated', justify: true, comicFit: 'page', mangaMode: false },
    parseJson(reader.dataset.preferences, {}),
);

const initialAnnotations = parseJson(reader.dataset.annotations, { bookmarks: [], highlights: [], notes: [] });
export const annotations = {
    bookmarks: Array.isArray(initialAnnotations?.bookmarks) ? initialAnnotations.bookmarks : [],
    highlights: Array.isArray(initialAnnotations?.highlights) ? initialAnnotations.highlights : [],
    notes: Array.isArray(initialAnnotations?.notes) ? initialAnnotations.notes : [],
};

export const THEMES = {
    dark: { bg: '#10181e', fg: '#e5d5b8', link: '#d8a164', bar: '#141e25' },
    light: { bg: '#fbf7f0', fg: '#141e25', link: '#25424b', bar: '#fbf7f0' },
    sepia: { bg: '#f2e7cf', fg: '#34281d', link: '#9f5437', bar: '#f2e7cf' },
};

/** Mutable handle to the mounted reader engine controller. */
export const readerRef = {
    controller: null,
};

export const clamp = (value, min, max) => Math.min(max, Math.max(min, value));

export function percentText(fraction) {
    return `${Math.round(clamp(fraction, 0, 1) * 100)}%`;
}

export function redirectToLock() {
    window.__mythosMarkInternalNavigation?.();
    const next = window.location.pathname + window.location.search;
    window.location.replace('/?locked=1&next=' + encodeURIComponent(next));
}

let toastTimer = 0;
export function showToast(message) {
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

export async function apiPost(url, payload) {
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

export function formatShortDate(iso) {
    if (!iso || typeof iso !== 'string') return '';
    return iso.slice(0, 10);
}

let currentLoadingStep = 'Starting\u2026';

export function getLoadingStep() {
    return currentLoadingStep;
}

export function setLoading(text, percent) {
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

export function hideLoading() {
    $('reader-loading').hidden = true;
}
