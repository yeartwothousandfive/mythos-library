/* Mythos Library — Mozilla PDF.js reader engine (lazy virtualized scroll + zoom + outline) */

import * as pdfjsLib from '../../vendor/pdfjs/pdf.min.js';

pdfjsLib.GlobalWorkerOptions.workerSrc = '/assets/vendor/pdfjs/pdf.worker.min.js';

const MIN_ZOOM = 0.6;
const MAX_ZOOM = 3.0;
const ZOOM_STEP = 0.2;
const MAX_RENDERED_PAGES = 9;

function flattenOutline(items, depth = 0, out = []) {
    if (!Array.isArray(items)) return out;
    for (const item of items) {
        if (!item) continue;
        out.push({
            label: (item.title || '').trim() || 'Section',
            depth,
            key: `outline-${out.length}`,
            dest: item.dest,
        });
        if (Array.isArray(item.items) && item.items.length > 0) {
            flattenOutline(item.items, depth + 1, out);
        }
    }
    return out;
}

export async function mount(ctx) {
    ctx.setKind('pdf');
    ctx.edgeButtons(false);

    const data = new Uint8Array(await ctx.blob.arrayBuffer());
    const loadingTask = pdfjsLib.getDocument({
        data,
        cMapUrl: '/assets/vendor/pdfjs/cmaps/',
        cMapPacked: true,
        standardFontDataUrl: '/assets/vendor/pdfjs/standard_fonts/',
        wasmUrl: '/assets/vendor/pdfjs/wasm/',
        iccUrl: '/assets/vendor/pdfjs/iccs/',
        useSystemFonts: true,
        isEvalSupported: false,
    });

    const pdf = await loadingTask.promise;
    const numPages = pdf.numPages;

    const scroller = document.createElement('div');
    scroller.className = 'pdf-scroll';
    const pagesWrap = document.createElement('div');
    pagesWrap.className = 'pdf-pages';
    scroller.append(pagesWrap);
    ctx.stage.replaceChildren(scroller);

    // Measure page 1 to set initial dimensions for every placeholder slot
    const firstPage = await pdf.getPage(1);
    const defaultVp = firstPage.getViewport({ scale: 1 });
    const startPos = ctx.initialTarget?.position || ctx.saved;
    let zoom = typeof startPos?.zoom === 'number'
        ? Math.max(MIN_ZOOM, Math.min(MAX_ZOOM, startPos.zoom))
        : (typeof ctx.saved?.zoom === 'number' ? Math.max(MIN_ZOOM, Math.min(MAX_ZOOM, ctx.saved.zoom)) : 1.0);

    let currentPage = typeof startPos?.page === 'number'
        ? Math.max(1, Math.min(numPages, Math.round(startPos.page)))
        : 1;

    const zoomOutput = document.getElementById('val-zoom');
    const updateZoomLabel = () => {
        if (zoomOutput) zoomOutput.textContent = `${Math.round(zoom * 100)}%`;
    };
    updateZoomLabel();

    /** @type {Array<{ num: number, el: HTMLDivElement, baseW: number, baseH: number, renderedZoom: number, task: any, pageProxy: any }>} */
    const slots = [];
    const renderedOrder = [];

    function baseScaleFor(baseW) {
        const available = Math.max(260, scroller.clientWidth - (window.innerWidth < 640 ? 8 : 32));
        const capped = Math.min(available, 980);
        return (capped / baseW) * zoom;
    }

    function sizeSlot(slot) {
        const scale = baseScaleFor(slot.baseW);
        slot.el.style.width = `${Math.round(slot.baseW * scale)}px`;
        slot.el.style.height = `${Math.round(slot.baseH * scale)}px`;
    }

    const fragment = document.createDocumentFragment();
    for (let i = 1; i <= numPages; i++) {
        const el = document.createElement('div');
        el.className = 'pdf-page';
        el.dataset.page = String(i);
        el.setAttribute('aria-label', `Page ${i}`);
        const slot = {
            num: i,
            el,
            baseW: defaultVp.width,
            baseH: defaultVp.height,
            renderedZoom: 0,
            task: null,
            pageProxy: i === 1 ? firstPage : null,
        };
        sizeSlot(slot);
        slots.push(slot);
        fragment.append(el);
    }
    pagesWrap.append(fragment);

    function releaseSlot(slot) {
        if (slot.task) {
            try { slot.task.cancel(); } catch {}
            slot.task = null;
        }
        const canvas = slot.el.querySelector('canvas');
        if (canvas) {
            canvas.width = 0;
            canvas.height = 0;
            canvas.remove();
        }
        if (slot.pageProxy) {
            try { slot.pageProxy.cleanup?.(); } catch {}
            slot.pageProxy = null;
        }
        slot.renderedZoom = 0;
    }

    function pruneDistantPages(anchorNum) {
        while (renderedOrder.length > MAX_RENDERED_PAGES) {
            let farthestIdx = 0;
            let farthestDist = -1;
            for (let i = 0; i < renderedOrder.length; i++) {
                const dist = Math.abs(renderedOrder[i].num - anchorNum);
                if (dist > farthestDist) {
                    farthestDist = dist;
                    farthestIdx = i;
                }
            }
            const [evicted] = renderedOrder.splice(farthestIdx, 1);
            if (evicted) releaseSlot(evicted);
        }
    }

    async function renderSlot(slot) {
        if (slot.renderedZoom === zoom && slot.el.querySelector('canvas')) return;
        if (slot.task) {
            try { slot.task.cancel(); } catch {}
            slot.task = null;
        }

        const targetZoom = zoom;
        try {
            const page = slot.pageProxy || await pdf.getPage(slot.num);
            slot.pageProxy = page;

            const unscaled = page.getViewport({ scale: 1 });
            if (Math.abs(unscaled.width - slot.baseW) > 1 || Math.abs(unscaled.height - slot.baseH) > 1) {
                slot.baseW = unscaled.width;
                slot.baseH = unscaled.height;
                sizeSlot(slot);
            }

            if (targetZoom !== zoom) return;

            const cssScale = baseScaleFor(slot.baseW);
            const dpr = Math.min(window.devicePixelRatio || 1, 2.5);
            const viewport = page.getViewport({ scale: cssScale * dpr });

            const canvas = document.createElement('canvas');
            canvas.width = Math.max(1, Math.floor(viewport.width));
            canvas.height = Math.max(1, Math.floor(viewport.height));

            const context = canvas.getContext('2d', { alpha: false });
            if (!context) return;

            const task = page.render({ canvasContext: context, viewport });
            slot.task = task;
            await task.promise;
            slot.task = null;

            if (targetZoom !== zoom) {
                canvas.width = 0;
                canvas.height = 0;
                return;
            }

            slot.el.replaceChildren(canvas);
            slot.renderedZoom = targetZoom;

            const idx = renderedOrder.indexOf(slot);
            if (idx !== -1) renderedOrder.splice(idx, 1);
            renderedOrder.push(slot);
            pruneDistantPages(currentPage);
        } catch (error) {
            slot.task = null;
            if (error?.name !== 'RenderingCancelledException') {
                console.warn(`PDF page ${slot.num} render error:`, error);
            }
        }
    }

    const observer = new IntersectionObserver((entries) => {
        for (const entry of entries) {
            if (!entry.isIntersecting) continue;
            const num = Number(entry.target.dataset.page);
            const slot = slots[num - 1];
            if (slot) renderSlot(slot);
        }
    }, { root: scroller, rootMargin: '700px 0px' });

    slots.forEach((slot) => observer.observe(slot.el));

    function detectCurrentPage() {
        const midpoint = scroller.scrollTop + scroller.clientHeight * 0.4;
        let lo = 0;
        let hi = slots.length - 1;
        let best = 0;
        while (lo <= hi) {
            const mid = (lo + hi) >> 1;
            const top = slots[mid].el.offsetTop;
            if (top <= midpoint) {
                best = mid;
                lo = mid + 1;
            } else {
                hi = mid - 1;
            }
        }
        return best + 1;
    }

    function reportCurrent() {
        currentPage = detectCurrentPage();
        const fraction = numPages > 1 ? (currentPage - 1) / (numPages - 1) : 1;
        ctx.report({
            fraction,
            position: { page: currentPage, zoom },
            label: `Page ${currentPage} of ${numPages}`,
            where: `Page ${currentPage} / ${numPages}`,
            chapter: `Page ${currentPage} of ${numPages}`,
        });
    }

    function scrollToPage(pageNum, smooth = false) {
        const clamped = Math.max(1, Math.min(numPages, Math.round(pageNum)));
        const slot = slots[clamped - 1];
        if (!slot) return;
        currentPage = clamped;
        scroller.scrollTo({
            top: Math.max(0, slot.el.offsetTop - 56),
            behavior: smooth ? 'smooth' : 'auto',
        });
        renderSlot(slot);
        if (slots[clamped]) renderSlot(slots[clamped]);
        if (slots[clamped - 2]) renderSlot(slots[clamped - 2]);
        reportCurrent();
    }

    function setZoom(nextZoom) {
        const clamped = Math.round(Math.max(MIN_ZOOM, Math.min(MAX_ZOOM, nextZoom)) * 100) / 100;
        if (clamped === zoom) return;
        const anchorPage = currentPage;
        zoom = clamped;
        updateZoomLabel();

        for (const slot of slots) {
            releaseSlot(slot);
            sizeSlot(slot);
        }
        renderedOrder.length = 0;

        // Re-center on the page the user was reading
        const slot = slots[anchorPage - 1];
        if (slot) {
            scroller.scrollTop = Math.max(0, slot.el.offsetTop - 56);
            renderSlot(slot);
            if (slots[anchorPage]) renderSlot(slots[anchorPage]);
            if (slots[anchorPage - 2]) renderSlot(slots[anchorPage - 2]);
        }
        reportCurrent();
    }

    // Load PDF outline for Table of Contents
    try {
        const outline = await pdf.getOutline();
        if (Array.isArray(outline) && outline.length > 0) {
            ctx.setToc(flattenOutline(outline));
        }
    } catch (error) {
        console.warn('Could not read PDF outline:', error);
    }

    // Scroll reporting
    let scrollRaf = 0;
    const onScroll = () => {
        ctx.markActivity?.();
        if (scrollRaf) return;
        scrollRaf = requestAnimationFrame(() => {
            scrollRaf = 0;
            reportCurrent();
        });
    };
    scroller.addEventListener('scroll', onScroll, { passive: true });

    // Single tap toggles chrome; double tap toggles 1.6x zoom on mobile
    let downX = 0;
    let downY = 0;
    let moved = false;
    let lastTapTime = 0;
    let tapTimer = 0;

    scroller.addEventListener('pointerdown', (event) => {
        ctx.markActivity?.();
        downX = event.clientX;
        downY = event.clientY;
        moved = false;
    }, { passive: true });

    scroller.addEventListener('pointermove', (event) => {
        if (Math.hypot(event.clientX - downX, event.clientY - downY) > 12) moved = true;
    }, { passive: true });

    const onClick = () => {
        if (moved) return;
        const now = Date.now();
        if (now - lastTapTime < 280) {
            window.clearTimeout(tapTimer);
            lastTapTime = 0;
            setZoom(zoom > 1.15 ? 1.0 : 1.6);
        } else {
            lastTapTime = now;
            tapTimer = window.setTimeout(() => {
                ctx.toggleChrome();
            }, 260);
        }
    };
    scroller.addEventListener('click', onClick);

    // Reflow widths on orientation change / resize
    let resizeTimer = 0;
    let lastWidth = scroller.clientWidth;
    const onResize = () => {
        window.clearTimeout(resizeTimer);
        resizeTimer = window.setTimeout(() => {
            if (Math.abs(scroller.clientWidth - lastWidth) < 16) return;
            lastWidth = scroller.clientWidth;
            const anchor = currentPage;
            for (const slot of slots) {
                releaseSlot(slot);
                sizeSlot(slot);
            }
            renderedOrder.length = 0;
            scrollToPage(anchor, false);
        }, 180);
    };
    window.addEventListener('resize', onResize, { passive: true });

    // Jump to restored page (or page 1) immediately
    scrollToPage(currentPage, false);

    return {
        prev: () => scrollToPage(currentPage - 1, true),
        next: () => scrollToPage(currentPage + 1, true),
        seek: (fraction) => {
            const target = 1 + Math.round(Math.max(0, Math.min(1, fraction)) * Math.max(0, numPages - 1));
            scrollToPage(target, false);
        },
        goToToc: async (item) => {
            if (!item?.dest) return;
            const dest = typeof item.dest === 'string' ? await pdf.getDestination(item.dest) : item.dest;
            if (!Array.isArray(dest) || !dest[0]) return;
            const pageIndex = await pdf.getPageIndex(dest[0]);
            scrollToPage(pageIndex + 1, false);
        },
        goToPosition: (pos) => {
            if (!pos || typeof pos !== 'object') return;
            if (typeof pos.page === 'number') {
                scrollToPage(pos.page, false);
            } else if (typeof pos.fraction === 'number') {
                const target = 1 + Math.round(Math.max(0, Math.min(1, pos.fraction)) * Math.max(0, numPages - 1));
                scrollToPage(target, false);
            }
        },
        zoomIn: () => setZoom(zoom + ZOOM_STEP),
        zoomOut: () => setZoom(zoom - ZOOM_STEP),
        destroy: () => {
            window.clearTimeout(tapTimer);
            window.clearTimeout(resizeTimer);
            cancelAnimationFrame(scrollRaf);
            window.removeEventListener('resize', onResize);
            scroller.removeEventListener('scroll', onScroll);
            scroller.removeEventListener('click', onClick);
            observer.disconnect();
            slots.forEach(releaseSlot);
            pdf.destroy();
        },
    };
}
