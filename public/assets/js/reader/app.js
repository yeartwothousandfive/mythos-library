/* Mythos Library — reader entry point & orchestrator.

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

import {
    $,
    THEMES,
    annotations,
    getLoadingStep,
    hideLoading,
    info,
    percentText,
    prefs,
    reader,
    readerRef,
    redirectToLock,
    setLoading,
    showToast,
} from './dom.js';
import {
    applyTheme,
    initChrome,
    renderToc,
    resolvedTheme,
    scheduleHideChrome,
    showChrome,
    showError,
    syncSettingsUi,
    toggleChrome,
} from './chrome.js';
import {
    initProgress,
    markActivity,
    report,
    setReadyToSave,
    setSliderDragging,
    startReadingSession,
} from './progress.js';
import {
    handleTextSelect,
    hideSelectionBar,
    initAnnotations,
    jumpTo,
    openHighlightEditor,
    renderAllAnnotations,
    syncQuickBookmarkIcon,
    updateNoteAnchorPreview,
} from './annotations.js';

/* ------------------------------------------------------------------ wiring */

initChrome({ onHideSelection: hideSelectionBar });
initProgress({
    onReport: () => {
        updateNoteAnchorPreview();
        syncQuickBookmarkIcon();
    },
    onJumpTo: jumpTo,
});
initAnnotations();

/* ------------------------------------------------------------------ seek slider */

let seekFrame = 0;
$('reader-slider').addEventListener('input', (event) => {
    setSliderDragging(true);
    const fraction = Number(event.target.value) / 1000;
    $('reader-percent').textContent = percentText(fraction);
    cancelAnimationFrame(seekFrame);
    seekFrame = requestAnimationFrame(() => readerRef.controller?.seek?.(fraction));
});
$('reader-slider').addEventListener('change', () => {
    setSliderDragging(false);
    window.setTimeout(() => scheduleHideChrome(2500), 0);
});

/* ------------------------------------------------------------------ keyboard & edge buttons */

document.addEventListener('keydown', (event) => {
    if (event.target instanceof HTMLInputElement || event.target instanceof HTMLTextAreaElement || event.defaultPrevented) return;
    if (document.querySelector('.rs-root.is-open')) return;
    if (event.key === 'ArrowRight' || event.key === 'PageDown') readerRef.controller?.nextKey?.() ?? readerRef.controller?.next?.();
    else if (event.key === 'ArrowLeft' || event.key === 'PageUp') readerRef.controller?.prevKey?.() ?? readerRef.controller?.prev?.();
});
$('edge-left').addEventListener('click', () => readerRef.controller?.left?.() ?? readerRef.controller?.prev?.());
$('edge-right').addEventListener('click', () => readerRef.controller?.right?.() ?? readerRef.controller?.next?.());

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

const ASSET_QUERY = new URL(import.meta.url).search;

const ENGINES = {
    foliate: () => import(`./engine-foliate.js${ASSET_QUERY}`),
    pdf: () => import(`./engine-pdf.js${ASSET_QUERY}`),
    txt: () => import(`./engine-txt.js${ASSET_QUERY}`),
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
        let timedOut = false;
        let timeoutId = 0;
        const timeoutPromise = new Promise((_, reject) => {
            timeoutId = window.setTimeout(() => {
                timedOut = true;
                reject(new Error(`Timed out during "${getLoadingStep()}". Try reloading or downloading the file.`));
            }, 15000);
        });
        mountPromise.then((ctrl) => {
            if (timedOut) {
                try { ctrl?.destroy?.(); } catch {}
            }
        }).catch(() => {});
        try {
            readerRef.controller = await Promise.race([mountPromise, timeoutPromise]);
        } finally {
            window.clearTimeout(timeoutId);
        }
        applyTheme();
        readerRef.controller.applyPrefs?.(prefs, '*');
        readerRef.controller.setHighlights?.(annotations.highlights);
        $('reader-slider').disabled = typeof readerRef.controller.seek !== 'function';

        const hlHint = $('hl-hint-text');
        if (hlHint && !readerRef.controller.supportsSelection) {
            hlHint.textContent = 'Save memorable passages anchored to the current page.';
        }

        hideLoading();
        setReadyToSave(true);
        startReadingSession();
        scheduleHideChrome(2600);
    } catch (error) {
        if (error && error.message === 'locked') return;
        console.error(error);
        showError('This book could not be opened', error?.message || 'An unexpected error occurred while opening the file.');
    }
}

boot();
