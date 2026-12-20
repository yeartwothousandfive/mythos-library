/* Mythos Library — foliate-js reader engine (EPUB, MOBI/AZW3, CBZ comics)
   Phase 5: visual CFI highlights via Overlayer, text-selection toolbar hooks, & position jumping */

import { makeBook } from '../../vendor/foliate-js/view.js?v=2';
import { Overlayer } from '../../vendor/foliate-js/overlayer.js';

const FONT_STACKS = {
    serif: 'Georgia, "Palatino Linotype", "Book Antiqua", serif',
    sans: 'system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif',
    mono: 'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace',
};

const HIGHLIGHT_FILL = {
    amber: '#e0a938',
    sage: '#5ea878',
    sky: '#5698dc',
    rose: '#d96c85',
    violet: '#9c7ae0',
};

function ensureExtension(filename, format) {
    const clean = (filename || 'book').trim() || 'book';
    const ext = '.' + format.toLowerCase();
    return clean.toLowerCase().endsWith(ext) ? clean.slice(0, -ext.length) + ext : clean + ext;
}

function flattenToc(items, depth = 0, out = []) {
    if (!Array.isArray(items)) return out;
    for (const item of items) {
        if (!item) continue;
        out.push({
            label: (item.label || '').trim() || 'Section',
            depth,
            key: item.href ?? `toc-${out.length}`,
            href: item.href,
        });
        if (Array.isArray(item.subitems) && item.subitems.length > 0) {
            flattenToc(item.subitems, depth + 1, out);
        }
    }
    return out;
}

function buildReflowCss(prefs, themeName, colors) {
    const scale = Math.max(70, Math.min(260, Number(prefs.fontSize) || 100));
    const lineHeight = Math.max(1.1, Math.min(2.4, Number(prefs.lineHeight) || 1.6));
    const fontOverride = FONT_STACKS[prefs.fontFamily]
        ? `font-family: ${FONT_STACKS[prefs.fontFamily]} !important;`
        : '';
    const justify = prefs.justify ? 'justify' : 'start';
    const scrolledPadding = prefs.flow === 'scrolled'
        ? 'padding-top: 1.75rem !important; padding-bottom: 6rem !important;'
        : '';

    return `
        @namespace epub "http://www.idpf.org/2007/ops";
        :root {
            color-scheme: ${themeName === 'dark' ? 'dark' : 'light'};
            --overlayer-highlight-opacity: ${themeName === 'dark' ? '0.34' : '0.36'};
            /* Allow scroll chaining from the full-height non-scrolling iframe up to foliate-paginator #container */
            overscroll-behavior: auto !important;
        }
        html, body {
            background: ${colors.bg} !important;
            color: ${colors.fg} !important;
            font-size: ${scale}% !important;
            ${fontOverride}
        }
        body {
            ${scrolledPadding}
        }
        body, p, li, blockquote, dd, div {
            color: inherit !important;
            background-color: transparent !important;
        }
        p, li, blockquote, dd {
            line-height: ${lineHeight} !important;
            text-align: ${justify};
            ${fontOverride}
            -webkit-hyphens: ${prefs.justify ? 'auto' : 'manual'};
            hyphens: ${prefs.justify ? 'auto' : 'manual'};
            widows: 2;
            orphans: 2;
        }
        h1, h2, h3, h4, h5, h6 {
            color: ${colors.fg} !important;
            ${fontOverride}
        }
        a:link, a:visited {
            color: ${colors.link} !important;
        }
        img, svg, video {
            max-width: 100% !important;
            height: auto !important;
        }
        [align="left"] { text-align: left !important; }
        [align="right"] { text-align: right !important; }
        [align="center"] { text-align: center !important; }
        [align="justify"] { text-align: justify !important; }
        pre, code {
            font-family: ${FONT_STACKS.mono} !important;
            white-space: pre-wrap;
        }
        aside[epub|type~="rearnote"],
        aside[epub|type~="footnote"] {
            display: none;
        }
    `;
}

export async function mount(ctx) {
    const isComic = ctx.info.format === 'cbz';
    const fileName = ensureExtension(ctx.filename, ctx.info.format);
    const file = new File([ctx.blob], fileName, {
        type: ctx.blob.type || (isComic ? 'application/vnd.comicbook+zip' : 'application/octet-stream'),
    });

    ctx.setLoading('1/4 Unpacking book\u2026');
    const book = await makeBook(file);
    if (isComic) {
        book.dir = ctx.prefs.mangaMode ? 'rtl' : 'ltr';
    }

    const view = document.createElement('foliate-view');
    ctx.stage.replaceChildren(view);

    let currentSectionIndex = 0;
    let currentFraction = 0;
    let currentThemeName = 'dark';
    let currentColors = ctx.colors();
    let currentPrefs = { ...ctx.prefs };

    /** @type {Array<any>} */
    let activeHighlights = [];
    /** @type {Map<string, any>} */
    const highlightByCfi = new Map();

    const isFixed = () => Boolean(view.isFixedLayout || isComic);

    /* ---------- Scrolled-mode seamless chapter transitions ---------- */
    const scrollNavEl = document.getElementById('scroll-chapter-nav');
    const scrollPrevBtn = document.getElementById('scroll-prev-chapter');
    const scrollNextBtn = document.getElementById('scroll-next-chapter');
    let chapterTransitioning = false;
    let lastChapterSwitchAt = 0;
    let atBottomSince = 0;
    let atTopSince = 0;
    let boundRendererForScroll = null;

    function getAdjacentLinearSection(dir) {
        const sections = book.sections || [];
        for (let i = currentSectionIndex + dir; i >= 0 && i < sections.length; i += dir) {
            if (sections[i]?.linear !== 'no') return i;
        }
        return -1;
    }

    function getScrollEdgeState() {
        const renderer = view.renderer;
        if (!renderer || isFixed() || currentPrefs.flow !== 'scrolled') {
            return { active: false, atTop: false, atBottom: false, hasPrev: false, hasNext: false };
        }
        const start = Number(renderer.start) || 0;
        const end = Number(renderer.end) || 0;
        const viewSize = Number(renderer.viewSize) || 0;
        const hasPrev = getAdjacentLinearSection(-1) >= 0;
        const hasNext = getAdjacentLinearSection(1) >= 0;
        const atTop = start <= 6;
        const atBottom = viewSize > 0 && (viewSize - end) <= 44;
        return { active: true, atTop, atBottom, hasPrev, hasNext };
    }

    function updateScrollNavBar(forceHide = false) {
        if (!scrollNavEl) return;
        if (forceHide || chapterTransitioning) {
            scrollNavEl.hidden = true;
            return;
        }
        const edge = getScrollEdgeState();
        const now = Date.now();
        if (edge.active && edge.atBottom) {
            if (!atBottomSince) atBottomSince = now;
        } else {
            atBottomSince = 0;
        }
        if (edge.active && edge.atTop) {
            if (!atTopSince) atTopSince = now;
        } else {
            atTopSince = 0;
        }

        if (!edge.active || !edge.atBottom || (!edge.hasNext && !edge.hasPrev)) {
            scrollNavEl.hidden = true;
            return;
        }

        if (scrollNextBtn) scrollNextBtn.hidden = !edge.hasNext;
        if (scrollPrevBtn) scrollPrevBtn.hidden = !(edge.hasPrev && (edge.atTop || !edge.hasNext));
        scrollNavEl.hidden = false;
    }

    async function goToChapterInScroll(dir) {
        if (chapterTransitioning || Date.now() - lastChapterSwitchAt < 450) return;
        const targetIdx = getAdjacentLinearSection(dir);
        if (targetIdx < 0) return;
        chapterTransitioning = true;
        lastChapterSwitchAt = Date.now();
        atBottomSince = 0;
        atTopSince = 0;
        updateScrollNavBar(true);
        try {
            if (view.renderer?.goTo) {
                await view.renderer.goTo({
                    index: targetIdx,
                    anchor: dir > 0 ? () => 0 : () => 1,
                });
            } else if (dir > 0) {
                await view.next();
            } else {
                await view.prev();
            }
        } catch (err) {
            console.warn('Could not load adjacent chapter in scroll mode:', err);
        } finally {
            chapterTransitioning = false;
            window.setTimeout(() => updateScrollNavBar(), 160);
        }
    }

    const onScrollPrevClick = () => { goToChapterInScroll(-1); };
    const onScrollNextClick = () => { goToChapterInScroll(1); };
    scrollPrevBtn?.addEventListener('click', onScrollPrevClick);
    scrollNextBtn?.addEventListener('click', onScrollNextClick);

    const onRendererScroll = () => {
        ctx.markActivity?.();
        updateScrollNavBar();
    };

    function bindRendererScrollListener() {
        if (boundRendererForScroll && boundRendererForScroll !== view.renderer) {
            boundRendererForScroll.removeEventListener('scroll', onRendererScroll);
            boundRendererForScroll = null;
        }
        if (view.renderer && boundRendererForScroll !== view.renderer) {
            view.renderer.addEventListener('scroll', onRendererScroll, { passive: true });
            boundRendererForScroll = view.renderer;
        }
    }

    let lastAppliedCss = '';
    let lastStyledDoc = null;

    function setAttrIfChanged(el, name, value) {
        if (el.getAttribute(name) !== value) {
            el.setAttribute(name, value);
        }
    }

    function applyRendererAttributes() {
        const renderer = view.renderer;
        if (!renderer) return;

        if (isFixed()) {
            setAttrIfChanged(renderer, 'zoom', currentPrefs.comicFit === 'width' ? 'fit-width' : 'fit-page');
        } else {
            const narrow = window.innerWidth < 640;
            setAttrIfChanged(renderer, 'flow', currentPrefs.flow === 'scrolled' ? 'scrolled' : 'paginated');
            setAttrIfChanged(renderer, 'margin', narrow ? '26px' : '44px');
            setAttrIfChanged(renderer, 'gap', narrow ? '4%' : '6%');
            setAttrIfChanged(renderer, 'max-inline-size', '720px');
            setAttrIfChanged(renderer, 'max-column-count', '2');
            const css = buildReflowCss(currentPrefs, currentThemeName, currentColors);
            const activeDoc = renderer.getContents?.()[0]?.doc || null;
            if (css !== lastAppliedCss || activeDoc !== lastStyledDoc) {
                lastAppliedCss = css;
                lastStyledDoc = activeDoc;
                renderer.setStyles?.(css);
            }
        }
    }

    function mapRectToViewport(doc, rect) {
        const frame = doc.defaultView?.frameElement;
        if (!frame) {
            return { left: rect.left, top: rect.top, right: rect.right, bottom: rect.bottom, width: rect.width, height: rect.height };
        }
        const fRect = frame.getBoundingClientRect();
        const scaleX = frame.offsetWidth ? fRect.width / frame.offsetWidth : 1;
        const scaleY = frame.offsetHeight ? fRect.height / frame.offsetHeight : 1;
        const left = fRect.left + rect.left * scaleX;
        const top = fRect.top + rect.top * scaleY;
        const width = rect.width * scaleX;
        const height = rect.height * scaleY;
        return { left, top, right: left + width, bottom: top + height, width, height };
    }

    let selTimer = 0;
    function inspectSelection(doc, sectionIdx) {
        if (isFixed()) return;
        const sel = doc.getSelection?.();
        if (!sel || sel.isCollapsed || sel.rangeCount === 0) {
            ctx.onTextSelect?.(null);
            return;
        }
        const text = sel.toString().replace(/\s+/g, ' ').trim();
        if (!text) {
            ctx.onTextSelect?.(null);
            return;
        }
        const range = sel.getRangeAt(0);
        let cfi = null;
        try {
            cfi = view.getCFI(sectionIdx, range);
        } catch (err) {
            console.warn('Could not compute CFI for selection:', err);
        }
        const rawRect = range.getBoundingClientRect();
        const rect = mapRectToViewport(doc, rawRect);
        ctx.onTextSelect?.({
            text,
            rect,
            position: {
                cfi,
                sectionIndex: sectionIdx,
                fraction: currentFraction,
            },
            clearSelection: () => {
                try {
                    sel.removeAllRanges();
                } catch {}
            },
        });
    }

    function attachDocumentInteractions(doc, sectionIdx) {
        if (!doc || doc.__mythosBound) return;
        doc.__mythosBound = true;

        let downX = 0;
        let downY = 0;
        let downTime = 0;
        let moved = false;

        doc.addEventListener('pointerdown', (event) => {
            ctx.markActivity?.();
            downX = event.clientX;
            downY = event.clientY;
            downTime = Date.now();
            moved = false;
        }, { passive: true });

        doc.addEventListener('pointermove', (event) => {
            if (Math.hypot(event.clientX - downX, event.clientY - downY) > 12) {
                moved = true;
            }
        }, { passive: true });

        if (!isFixed()) {
            const scheduleInspect = () => {
                window.clearTimeout(selTimer);
                selTimer = window.setTimeout(() => inspectSelection(doc, sectionIdx), 120);
            };
            doc.addEventListener('selectionchange', scheduleInspect);
            doc.addEventListener('pointerup', scheduleInspect, { passive: true });
            doc.addEventListener('touchend', scheduleInspect, { passive: true });

            // Scrolled mode: pull past bottom/top edge to advance/return chapters smoothly
            let scrollTouchStartX = 0;
            let scrollTouchStartY = 0;
            let scrollTouchTime = 0;
            let scrollTouchMulti = false;
            let atBottomAtStart = false;
            let atTopAtStart = false;

            doc.addEventListener('touchstart', (event) => {
                if (currentPrefs.flow !== 'scrolled') return;
                scrollTouchMulti = event.touches.length > 1;
                if (scrollTouchMulti || event.touches.length !== 1) return;
                const edge = getScrollEdgeState();
                scrollTouchStartX = event.touches[0].screenX;
                scrollTouchStartY = event.touches[0].screenY;
                scrollTouchTime = Date.now();
                atBottomAtStart = edge.atBottom && edge.hasNext;
                atTopAtStart = edge.atTop && edge.hasPrev;
            }, { passive: true });

            doc.addEventListener('touchend', (event) => {
                if (currentPrefs.flow !== 'scrolled' || scrollTouchMulti || event.changedTouches.length !== 1) return;
                if ((window.visualViewport?.scale ?? 1) > 1.05) return;
                const sel = doc.getSelection?.();
                if (sel && !sel.isCollapsed && sel.toString().trim().length > 0) return;

                const dx = event.changedTouches[0].screenX - scrollTouchStartX;
                const dy = event.changedTouches[0].screenY - scrollTouchStartY;
                const dt = Date.now() - scrollTouchTime;
                if (dt > 900 || Math.abs(dy) < 54 || Math.abs(dy) <= Math.abs(dx) * 1.35) return;

                const edge = getScrollEdgeState();
                if (dy < 0 && atBottomAtStart && edge.atBottom && edge.hasNext) {
                    goToChapterInScroll(1);
                } else if (dy > 0 && atTopAtStart && edge.atTop && edge.hasPrev) {
                    goToChapterInScroll(-1);
                }
            }, { passive: true });

            doc.addEventListener('wheel', (event) => {
                if (currentPrefs.flow !== 'scrolled') return;
                const edge = getScrollEdgeState();
                const now = Date.now();
                if (event.deltaY > 18 && edge.atBottom && edge.hasNext && atBottomSince > 0 && (now - atBottomSince) >= 350) {
                    goToChapterInScroll(1);
                } else if (event.deltaY < -18 && edge.atTop && edge.hasPrev && atTopSince > 0 && (now - atTopSince) >= 350) {
                    goToChapterInScroll(-1);
                }
            }, { passive: true });
        }

        doc.addEventListener('click', (event) => {
            if (event.defaultPrevented || moved || Date.now() - downTime > 500) return;
            const clickTarget = event.target;
            if (clickTarget && typeof clickTarget.closest === 'function'
                && clickTarget.closest('a[href], button, input, select, textarea, summary, details, video, audio')) {
                return;
            }
            const sel = doc.defaultView?.getSelection?.();
            if (sel && sel.toString().trim().length > 0) return;

            const frame = doc.defaultView?.frameElement;
            let viewportX = event.clientX;
            if (frame) {
                const rect = frame.getBoundingClientRect();
                const scaleX = frame.offsetWidth ? rect.width / frame.offsetWidth : 1;
                viewportX = rect.left + event.clientX * scaleX;
            }
            handleTapAt(viewportX);
        });

        // Keyboard shortcuts work even when focus is inside the iframe
        doc.addEventListener('keydown', (event) => {
            ctx.markActivity?.();
            if (event.defaultPrevented) return;
            if (event.key === 'ArrowRight' || event.key === 'PageDown') {
                event.preventDefault();
                view.goRight();
            } else if (event.key === 'ArrowLeft' || event.key === 'PageUp') {
                event.preventDefault();
                view.goLeft();
            } else if (event.key === 'Escape') {
                document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
            }
        });

        // Fixed-layout (comics) lacks built-in touch swiping in foliate-js — add clean horizontal swipe
        if (isFixed()) {
            let touchStartX = 0;
            let touchStartY = 0;
            let touchStartTime = 0;
            let multiTouch = false;

            doc.addEventListener('touchstart', (event) => {
                ctx.markActivity?.();
                multiTouch = event.touches.length > 1;
                if (multiTouch) return;
                touchStartX = event.touches[0].screenX;
                touchStartY = event.touches[0].screenY;
                touchStartTime = Date.now();
            }, { passive: true });

            doc.addEventListener('touchend', (event) => {
                if (multiTouch || event.changedTouches.length !== 1) return;
                if ((window.visualViewport?.scale ?? 1) > 1.05) return;
                const dx = event.changedTouches[0].screenX - touchStartX;
                const dy = event.changedTouches[0].screenY - touchStartY;
                const dt = Date.now() - touchStartTime;
                if (dt < 600 && Math.abs(dx) > 48 && Math.abs(dx) > Math.abs(dy) * 1.35) {
                    if (dx < 0) view.goRight();
                    else view.goLeft();
                }
            }, { passive: true });
        }
    }

    function handleTapAt(viewportX) {
        const width = window.innerWidth || 1;
        const ratio = viewportX / width;
        const scrolledMode = !isFixed() && currentPrefs.flow === 'scrolled';

        if (!scrolledMode && ratio < 0.25) {
            view.goLeft();
        } else if (!scrolledMode && ratio > 0.75) {
            view.goRight();
        } else {
            ctx.toggleChrome();
        }
    }

    // Tapping margins outside the iframe (e.g. letterbox around comic pages)
    const onStageClick = (event) => {
        if (event.target === ctx.stage || event.target === view) {
            handleTapAt(event.clientX);
        }
    };
    ctx.stage.addEventListener('click', onStageClick);

    // Scrolled mode swipe fallback for empty area below short chapters
    let stageTouchStartX = 0;
    let stageTouchStartY = 0;
    let stageTouchTime = 0;
    let stageAtBottom = false;
    let stageAtTop = false;
    const onStageTouchStart = (event) => {
        if (isFixed() || currentPrefs.flow !== 'scrolled' || event.touches.length !== 1) return;
        const edge = getScrollEdgeState();
        stageTouchStartX = event.touches[0].screenX;
        stageTouchStartY = event.touches[0].screenY;
        stageTouchTime = Date.now();
        stageAtBottom = edge.atBottom && edge.hasNext;
        stageAtTop = edge.atTop && edge.hasPrev;
    };
    const onStageTouchEnd = (event) => {
        if (isFixed() || currentPrefs.flow !== 'scrolled' || event.changedTouches.length !== 1) return;
        const dx = event.changedTouches[0].screenX - stageTouchStartX;
        const dy = event.changedTouches[0].screenY - stageTouchStartY;
        if (Date.now() - stageTouchTime > 900 || Math.abs(dy) < 54 || Math.abs(dy) <= Math.abs(dx) * 1.35) return;
        const edge = getScrollEdgeState();
        if (dy < 0 && stageAtBottom && edge.atBottom && edge.hasNext) {
            goToChapterInScroll(1);
        } else if (dy > 0 && stageAtTop && edge.atTop && edge.hasPrev) {
            goToChapterInScroll(-1);
        }
    };
    ctx.stage.addEventListener('touchstart', onStageTouchStart, { passive: true });
    ctx.stage.addEventListener('touchend', onStageTouchEnd, { passive: true });

    /* ---------- Highlight rendering via foliate-js Overlayer ---------- */

    function syncHighlightMap(list) {
        const oldCfis = new Set(highlightByCfi.keys());
        highlightByCfi.clear();
        activeHighlights = Array.isArray(list) ? list : [];

        for (const hl of activeHighlights) {
            const cfi = hl?.position?.cfi;
            if (typeof cfi === 'string' && cfi.length > 0) {
                highlightByCfi.set(cfi, hl);
            }
        }

        // Remove deleted annotations
        for (const oldCfi of oldCfis) {
            if (!highlightByCfi.has(oldCfi)) {
                view.deleteAnnotation({ value: oldCfi }).catch(() => {});
            }
        }
        // Add / refresh active annotations
        for (const [cfi, hl] of highlightByCfi.entries()) {
            view.addAnnotation({ value: cfi, color: hl.color, id: hl.id }).catch(() => {});
        }
    }

    const onCreateOverlay = ({ detail }) => {
        if (isFixed() || !detail) return;
        for (const [cfi, hl] of highlightByCfi.entries()) {
            const sec = hl?.position?.sectionIndex;
            if (sec === undefined || sec === null || sec === detail.index) {
                view.addAnnotation({ value: cfi, color: hl.color, id: hl.id }).catch(() => {});
            }
        }
    };

    const onDrawAnnotation = ({ detail }) => {
        if (!detail?.draw || !detail?.annotation) return;
        const colorKey = detail.annotation.color || 'amber';
        const fill = HIGHLIGHT_FILL[colorKey] || HIGHLIGHT_FILL.amber;
        detail.draw(Overlayer.highlight, { color: fill });
    };

    const onShowAnnotation = ({ detail }) => {
        if (!detail?.value) return;
        const hl = highlightByCfi.get(detail.value);
        if (hl) {
            ctx.onHighlightClick?.(hl.id);
        }
    };

    const onLoad = ({ detail }) => {
        if (detail?.doc) {
            attachDocumentInteractions(detail.doc, detail.index ?? currentSectionIndex);
            if (!isFixed()) {
                const css = buildReflowCss(currentPrefs, currentThemeName, currentColors);
                lastAppliedCss = css;
                lastStyledDoc = detail.doc;
                view.renderer?.setStyles?.(css);
                window.setTimeout(() => updateScrollNavBar(), 160);
            }
        }
    };

    const onRelocate = ({ detail }) => {
        if (!detail) return;
        ctx.onTextSelect?.(null);
        const totalSections = book.sections?.length || 1;
        const sectionIdx = detail.section?.current ?? currentSectionIndex;
        currentSectionIndex = sectionIdx;

        let fraction = typeof detail.fraction === 'number' && Number.isFinite(detail.fraction)
            ? detail.fraction
            : (totalSections > 1 ? sectionIdx / (totalSections - 1) : 0);

        // For comics / fixed layouts, page-based fraction is clearer than byte-size fraction
        if (isFixed() && totalSections > 1) {
            fraction = sectionIdx / (totalSections - 1);
        }
        currentFraction = fraction;

        const pageLabel = detail.pageItem?.label
            ? `Page ${detail.pageItem.label}`
            : isFixed()
                ? `Page ${sectionIdx + 1} / ${totalSections}`
                : detail.location?.total
                    ? `Loc ${detail.location.current} / ${detail.location.total}`
                    : `Section ${sectionIdx + 1} / ${totalSections}`;

        const chapterLabel = isFixed()
            ? `Page ${sectionIdx + 1} of ${totalSections}`
            : (detail.tocItem?.label || '').trim();

        const position = isFixed()
            ? { index: sectionIdx, fraction }
            : {
                cfi: detail.cfi || null,
                sectionIndex: sectionIdx,
                fraction,
            };

        ctx.report({
            fraction,
            position,
            label: chapterLabel || pageLabel,
            where: pageLabel,
            chapter: chapterLabel || undefined,
            tocKey: detail.tocItem?.href ?? null,
        });
        updateScrollNavBar();
    };

    view.addEventListener('load', onLoad);
    view.addEventListener('relocate', onRelocate);
    view.addEventListener('create-overlay', onCreateOverlay);
    view.addEventListener('draw-annotation', onDrawAnnotation);
    view.addEventListener('show-annotation', onShowAnnotation);

    // Swallow broken internal resource promises so one missing font/image never crashes the whole book
    book.transformTarget?.addEventListener('data', ({ detail }) => {
        detail.data = Promise.resolve(detail.data).catch((error) => {
            console.warn('Skipped unreadable resource in book:', detail.name, error);
            return '';
        });
    });

    ctx.setLoading('2/4 Preparing renderer\u2026');
    await view.open(book);
    bindRendererScrollListener();

    ctx.setLoading('3/4 Applying layout\u2026');
    const fixedLayout = isFixed();
    ctx.setKind(fixedLayout ? 'comic' : 'reflow');
    ctx.edgeButtons(true);
    applyRendererAttributes();

    // Update slider direction for RTL books / manga
    const slider = document.getElementById('reader-slider');
    if (slider) slider.dir = book.dir === 'rtl' ? 'rtl' : 'ltr';

    // Populate table of contents (skip noisy per-image file list for CBZ unless structured)
    if (!isComic && Array.isArray(book.toc) && book.toc.length > 0) {
        ctx.setToc(flattenToc(book.toc));
    } else if (isComic && book.sections?.length > 1) {
        ctx.setToc(book.sections.map((section, idx) => ({
            label: `Page ${idx + 1}`,
            depth: 0,
            key: section.id,
            index: idx,
        })));
    }

    function positionToTarget(pos) {
        if (!pos || typeof pos !== 'object') return null;
        if (fixedLayout && typeof pos.index === 'number') {
            return Math.max(0, Math.min((book.sections?.length || 1) - 1, pos.index));
        }
        if (typeof pos.cfi === 'string' && pos.cfi.length > 0) {
            return pos.cfi;
        }
        if (typeof pos.sectionIndex === 'number' && fixedLayout) {
            return Math.max(0, Math.min((book.sections?.length || 1) - 1, pos.sectionIndex));
        }
        if (typeof pos.fraction === 'number' && Number.isFinite(pos.fraction)) {
            return { fraction: Math.max(0, Math.min(1, pos.fraction)) };
        }
        if (typeof pos.sectionIndex === 'number') {
            return Math.max(0, Math.min((book.sections?.length || 1) - 1, pos.sectionIndex));
        }
        return null;
    }

    // Restore deep-linked annotation target or saved reading location
    const startPosition = ctx.initialTarget?.position || ctx.saved;
    const lastLocation = positionToTarget(startPosition);

    ctx.setLoading('4/4 Rendering first chapter\u2026');
    try {
        await view.init({ lastLocation, showTextStart: !lastLocation && !fixedLayout });
    } catch (error) {
        if (!lastLocation) throw error;
        console.warn('Could not restore saved position, starting from beginning:', error);
        await view.init({ showTextStart: !fixedLayout });
    }

    let lastInnerWidth = window.innerWidth;
    const onResize = () => {
        const nextWidth = window.innerWidth;
        const widthChanged = nextWidth !== lastInnerWidth;
        lastInnerWidth = nextWidth;
        // In scrolled mode, ignore viewport height-only resizes (e.g. mobile URL bar collapse while scrolling)
        if (!isFixed() && currentPrefs.flow === 'scrolled' && !widthChanged) return;
        applyRendererAttributes();
    };
    window.addEventListener('resize', onResize, { passive: true });

    let rebuildingDirection = false;
    async function rebuildForDirection() {
        if (rebuildingDirection) return;
        rebuildingDirection = true;
        try {
            const resumeIndex = currentSectionIndex;
            book.dir = currentPrefs.mangaMode ? 'rtl' : 'ltr';
            view.close();
            await view.open(book);
            bindRendererScrollListener();
            applyRendererAttributes();
            if (slider) slider.dir = book.dir === 'rtl' ? 'rtl' : 'ltr';
            await view.goTo(resumeIndex);
        } finally {
            rebuildingDirection = false;
        }
    }

    return {
        supportsSelection: !fixedLayout,
        prev: () => view.prev(),
        next: () => view.next(),
        left: () => view.goLeft(),
        right: () => view.goRight(),
        prevKey: () => view.goLeft(),
        nextKey: () => view.goRight(),
        seek: (fraction) => {
            if (isFixed()) {
                const total = Math.max(1, (book.sections?.length || 1) - 1);
                const target = Math.round(Math.max(0, Math.min(1, fraction)) * total);
                return view.goTo(target);
            }
            return view.goToFraction(Math.max(0, Math.min(1, fraction)));
        },
        goToToc: (item) => {
            if (typeof item.index === 'number') return view.goTo(item.index);
            if (item.href) return view.goTo(item.href);
        },
        goToPosition: async (pos) => {
            const target = positionToTarget(pos);
            if (target === null) return;
            if (typeof target === 'object' && typeof target.fraction === 'number') {
                await view.goToFraction(target.fraction);
            } else {
                await view.goTo(target);
            }
        },
        setHighlights: (list) => {
            if (!isFixed()) {
                syncHighlightMap(list);
            }
        },
        applyTheme: (name, colors) => {
            currentThemeName = name;
            currentColors = colors;
            applyRendererAttributes();
        },
        applyPrefs: (nextPrefs, changedKey) => {
            const mangaChanged = isComic && changedKey === 'mangaMode' && Boolean(nextPrefs.mangaMode) !== Boolean(currentPrefs.mangaMode);
            currentPrefs = { ...nextPrefs };
            if (mangaChanged) {
                rebuildForDirection().catch((error) => console.error(error));
                return;
            }
            applyRendererAttributes();
            window.setTimeout(() => updateScrollNavBar(), 120);
        },
        destroy: () => {
            window.clearTimeout(selTimer);
            window.removeEventListener('resize', onResize);
            ctx.stage.removeEventListener('click', onStageClick);
            ctx.stage.removeEventListener('touchstart', onStageTouchStart);
            ctx.stage.removeEventListener('touchend', onStageTouchEnd);
            if (boundRendererForScroll) {
                boundRendererForScroll.removeEventListener('scroll', onRendererScroll);
                boundRendererForScroll = null;
            }
            scrollPrevBtn?.removeEventListener('click', onScrollPrevClick);
            scrollNextBtn?.removeEventListener('click', onScrollNextClick);
            if (scrollNavEl) scrollNavEl.hidden = true;
            view.removeEventListener('load', onLoad);
            view.removeEventListener('relocate', onRelocate);
            view.removeEventListener('create-overlay', onCreateOverlay);
            view.removeEventListener('draw-annotation', onDrawAnnotation);
            view.removeEventListener('show-annotation', onShowAnnotation);
            view.close();
            book.destroy?.();
        },
    };
}
