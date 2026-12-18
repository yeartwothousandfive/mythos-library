/* Mythos Library — clean plain-text (TXT) reader engine
   Phase 5: inline <mark> highlights, text-selection hooks, & position jumping */

const FONT_STACKS = {
    publisher: 'Georgia, "Palatino Linotype", "Book Antiqua", serif',
    serif: 'Georgia, "Palatino Linotype", "Book Antiqua", serif',
    sans: 'system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif',
    mono: 'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace',
};

const CHAPTER_PATTERN = /^(?:#{1,3}\s+.+|(?:chapter|part|book|prologue|epilogue|section|act|volume)\b[^\n]{0,70})$/i;

function decodeText(buffer) {
    const bytes = new Uint8Array(buffer);
    if (bytes.length >= 2 && bytes[0] === 0xff && bytes[1] === 0xfe) {
        return new TextDecoder('utf-16le').decode(bytes.subarray(2));
    }
    if (bytes.length >= 2 && bytes[0] === 0xfe && bytes[1] === 0xff) {
        return new TextDecoder('utf-16be').decode(bytes.subarray(2));
    }
    const start = (bytes.length >= 3 && bytes[0] === 0xef && bytes[1] === 0xbb && bytes[2] === 0xbf) ? 3 : 0;
    return new TextDecoder('utf-8', { fatal: false }).decode(bytes.subarray(start));
}

function splitParagraphs(text) {
    const normalized = text.replace(/\r\n?/g, '\n');
    const rawBlocks = normalized.split(/\n{2,}/);
    const paragraphs = [];

    for (const block of rawBlocks) {
        const trimmed = block.trim();
        if (trimmed === '') continue;
        // Keep paragraphs reasonably sized so mobile rendering stays fluid
        if (trimmed.length <= 2400) {
            paragraphs.push(trimmed);
            continue;
        }
        const lines = trimmed.split('\n');
        let chunk = '';
        for (const line of lines) {
            if (chunk.length + line.length + 1 > 2000 && chunk.length > 0) {
                paragraphs.push(chunk);
                chunk = line;
            } else {
                chunk = chunk ? chunk + '\n' + line : line;
            }
        }
        if (chunk) paragraphs.push(chunk);
    }

    return paragraphs.length > 0 ? paragraphs : ['(Empty text file)'];
}

function charOffsetInParagraph(paragraphEl, targetNode, targetOffset) {
    const walker = document.createTreeWalker(paragraphEl, NodeFilter.SHOW_TEXT);
    let offset = 0;
    let node;
    while ((node = walker.nextNode())) {
        if (node === targetNode) {
            return offset + targetOffset;
        }
        offset += node.nodeValue?.length || 0;
    }
    return offset;
}

export async function mount(ctx) {
    ctx.setKind('reflow');
    ctx.edgeButtons(false);

    const buffer = await ctx.blob.arrayBuffer();
    const paragraphs = splitParagraphs(decodeText(buffer));

    const scroller = document.createElement('div');
    scroller.className = 'txt-scroll';
    const article = document.createElement('article');
    article.className = 'txt-content';
    scroller.append(article);
    ctx.stage.replaceChildren(scroller);

    const nodes = [];
    const toc = [];
    const fragment = document.createDocumentFragment();

    for (let i = 0; i < paragraphs.length; i++) {
        const text = paragraphs[i];
        const p = document.createElement('p');
        p.dataset.idx = String(i);
        p.textContent = text;
        nodes.push(p);
        fragment.append(p);

        const firstLine = text.split('\n', 1)[0].trim();
        if (firstLine.length > 0 && firstLine.length <= 80 && CHAPTER_PATTERN.test(firstLine)) {
            toc.push({
                label: firstLine.replace(/^#{1,3}\s+/, ''),
                depth: firstLine.startsWith('##') ? 1 : 0,
                key: `p-${i}`,
                paraIndex: i,
            });
        }
    }
    article.append(fragment);

    if (toc.length > 0) {
        ctx.setToc(toc);
    }

    /* ---------- Highlight rendering ---------- */

    function renderParagraphHighlights(paraIndex, spans) {
        const p = nodes[paraIndex];
        const raw = paragraphs[paraIndex];
        if (!p || typeof raw !== 'string') return;

        if (!spans || spans.length === 0) {
            p.textContent = raw;
            return;
        }

        const sorted = spans
            .map((s) => ({
                id: s.id,
                color: s.color || 'amber',
                start: Math.max(0, Math.min(raw.length, s.start)),
                end: Math.max(0, Math.min(raw.length, s.end)),
            }))
            .filter((s) => s.end > s.start)
            .sort((a, b) => a.start - b.start || (b.end - b.start) - (a.end - a.start));

        const frag = document.createDocumentFragment();
        let cursor = 0;
        for (const span of sorted) {
            const start = Math.max(cursor, span.start);
            if (start >= span.end) continue;
            if (start > cursor) {
                frag.append(document.createTextNode(raw.slice(cursor, start)));
            }
            const mark = document.createElement('mark');
            mark.className = `txt-hl txt-hl-${span.color}`;
            mark.dataset.hlId = String(span.id);
            mark.textContent = raw.slice(start, span.end);
            frag.append(mark);
            cursor = span.end;
        }
        if (cursor < raw.length) {
            frag.append(document.createTextNode(raw.slice(cursor)));
        }
        p.replaceChildren(frag);
    }

    const highlightedParas = new Set();

    function setHighlights(list) {
        const byPara = new Map();
        for (const hl of (Array.isArray(list) ? list : [])) {
            const pos = hl?.position;
            if (!pos || typeof pos.paraIndex !== 'number') continue;
            const raw = paragraphs[pos.paraIndex];
            if (typeof raw !== 'string') continue;

            let start = typeof pos.startOffset === 'number' ? pos.startOffset : -1;
            let end = typeof pos.endOffset === 'number' ? pos.endOffset : -1;
            if ((start < 0 || end <= start) && typeof hl.selected_text === 'string' && hl.selected_text.length > 0) {
                const idx = raw.indexOf(hl.selected_text);
                if (idx !== -1) {
                    start = idx;
                    end = idx + hl.selected_text.length;
                }
            }
            if (start >= 0 && end > start) {
                if (!byPara.has(pos.paraIndex)) byPara.set(pos.paraIndex, []);
                byPara.get(pos.paraIndex).push({ id: hl.id, color: hl.color, start, end });
            }
        }

        // Clear paragraphs that no longer have highlights
        for (const oldIdx of highlightedParas) {
            if (!byPara.has(oldIdx)) {
                renderParagraphHighlights(oldIdx, []);
                highlightedParas.delete(oldIdx);
            }
        }
        for (const [paraIdx, spans] of byPara.entries()) {
            renderParagraphHighlights(paraIdx, spans);
            highlightedParas.add(paraIdx);
        }
    }

    /* ---------- Typography & scroll tracking ---------- */

    function applyPrefs(prefs) {
        const anchor = findTopParagraphIndex();
        const scale = Math.max(70, Math.min(260, Number(prefs.fontSize) || 100)) / 100;
        const lineHeight = Math.max(1.1, Math.min(2.4, Number(prefs.lineHeight) || 1.6));
        article.style.setProperty('--txt-scale', String(scale));
        article.style.setProperty('--txt-line', String(lineHeight));
        article.style.setProperty('--txt-font', FONT_STACKS[prefs.fontFamily] || FONT_STACKS.serif);
        article.style.setProperty('--txt-align', prefs.justify ? 'justify' : 'left');

        if (anchor > 0 && nodes[anchor]) {
            scroller.scrollTop = Math.max(0, nodes[anchor].offsetTop - 72);
        }
    }

    function findTopParagraphIndex() {
        const topEdge = scroller.scrollTop + 72;
        let lo = 0;
        let hi = nodes.length - 1;
        let best = 0;
        while (lo <= hi) {
            const mid = (lo + hi) >> 1;
            if (nodes[mid].offsetTop <= topEdge) {
                best = mid;
                lo = mid + 1;
            } else {
                hi = mid - 1;
            }
        }
        return best;
    }

    function activeTocItem(paraIdx) {
        let active = null;
        for (const item of toc) {
            if (item.paraIndex <= paraIdx) active = item;
            else break;
        }
        return active;
    }

    function currentFraction() {
        const maxScroll = Math.max(0, scroller.scrollHeight - scroller.clientHeight);
        return maxScroll > 0 ? Math.max(0, Math.min(1, scroller.scrollTop / maxScroll)) : 1;
    }

    function reportPosition() {
        const fraction = currentFraction();
        const paraIndex = findTopParagraphIndex();
        const tocItem = activeTocItem(paraIndex);

        ctx.report({
            fraction,
            position: {
                paraIndex,
                fraction,
            },
            label: tocItem ? tocItem.label : `Paragraph ${paraIndex + 1} of ${nodes.length}`,
            where: `Para ${paraIndex + 1} / ${nodes.length}`,
            chapter: tocItem?.label || undefined,
            tocKey: tocItem?.key ?? null,
        });
    }

    function goToPosition(pos) {
        if (!pos || typeof pos !== 'object') return;
        if (typeof pos.paraIndex === 'number' && nodes[pos.paraIndex]) {
            const target = nodes[pos.paraIndex];
            scroller.scrollTop = Math.max(0, target.offsetTop - 84);
            target.classList.remove('txt-pulse');
            void target.offsetWidth;
            target.classList.add('txt-pulse');
            window.setTimeout(() => target.classList.remove('txt-pulse'), 1400);
            reportPosition();
        } else if (typeof pos.fraction === 'number') {
            const maxScroll = Math.max(0, scroller.scrollHeight - scroller.clientHeight);
            scroller.scrollTop = Math.round(Math.max(0, Math.min(1, pos.fraction)) * maxScroll);
            reportPosition();
        }
    }

    // Apply initial typography before restoring position
    applyPrefs(ctx.prefs);

    // Restore deep-linked annotation target or saved paragraph/fraction
    const startPosition = ctx.initialTarget?.position || ctx.saved;
    if (startPosition) {
        goToPosition(startPosition);
    } else {
        reportPosition();
    }

    let scrollRaf = 0;
    const onScroll = () => {
        ctx.markActivity?.();
        if (scrollRaf) return;
        scrollRaf = requestAnimationFrame(() => {
            scrollRaf = 0;
            reportPosition();
        });
    };
    scroller.addEventListener('scroll', onScroll, { passive: true });

    /* ---------- Text selection for highlights ---------- */

    let selTimer = 0;
    function inspectSelection() {
        const sel = window.getSelection?.();
        if (!sel || sel.isCollapsed || sel.rangeCount === 0) {
            ctx.onTextSelect?.(null);
            return;
        }
        const range = sel.getRangeAt(0);
        if (!article.contains(range.startContainer) || !article.contains(range.endContainer)) {
            ctx.onTextSelect?.(null);
            return;
        }
        const text = sel.toString().trim();
        if (!text) {
            ctx.onTextSelect?.(null);
            return;
        }

        const startEl = range.startContainer.nodeType === Node.ELEMENT_NODE
            ? range.startContainer
            : range.startContainer.parentElement;
        const p = startEl?.closest?.('p[data-idx]');
        if (!p) {
            ctx.onTextSelect?.(null);
            return;
        }

        const paraIndex = Number(p.dataset.idx);
        const rawText = paragraphs[paraIndex] || '';
        const startOffset = charOffsetInParagraph(p, range.startContainer, range.startOffset);
        let endOffset = p.contains(range.endContainer)
            ? charOffsetInParagraph(p, range.endContainer, range.endOffset)
            : rawText.length;
        if (endOffset <= startOffset) {
            endOffset = Math.min(rawText.length, startOffset + text.length);
        }

        const rect = range.getBoundingClientRect();
        ctx.onTextSelect?.({
            text: rawText.slice(startOffset, endOffset) || text,
            rect,
            position: {
                paraIndex,
                startOffset,
                endOffset,
                fraction: currentFraction(),
            },
            clearSelection: () => {
                try {
                    sel.removeAllRanges();
                } catch {}
            },
        });
    }

    const scheduleInspect = () => {
        window.clearTimeout(selTimer);
        selTimer = window.setTimeout(inspectSelection, 120);
    };
    document.addEventListener('selectionchange', scheduleInspect);

    let downX = 0;
    let downY = 0;
    let moved = false;
    scroller.addEventListener('pointerdown', (event) => {
        ctx.markActivity?.();
        downX = event.clientX;
        downY = event.clientY;
        moved = false;
    }, { passive: true });
    scroller.addEventListener('pointermove', (event) => {
        if (Math.hypot(event.clientX - downX, event.clientY - downY) > 12) moved = true;
    }, { passive: true });

    const onClick = (event) => {
        if (moved) return;
        const mark = event.target instanceof Element ? event.target.closest('mark[data-hl-id]') : null;
        if (mark) {
            const hlId = Number(mark.dataset.hlId);
            if (hlId > 0) {
                event.stopPropagation();
                ctx.onHighlightClick?.(hlId);
                return;
            }
        }
        const sel = window.getSelection?.();
        if (sel && sel.toString().trim().length > 0) return;
        ctx.toggleChrome();
    };
    scroller.addEventListener('click', onClick);

    return {
        supportsSelection: true,
        prev: () => scroller.scrollBy({ top: -Math.round(scroller.clientHeight * 0.85), behavior: 'smooth' }),
        next: () => scroller.scrollBy({ top: Math.round(scroller.clientHeight * 0.85), behavior: 'smooth' }),
        seek: (fraction) => {
            const maxScroll = Math.max(0, scroller.scrollHeight - scroller.clientHeight);
            scroller.scrollTop = Math.round(Math.max(0, Math.min(1, fraction)) * maxScroll);
            reportPosition();
        },
        goToToc: (item) => {
            goToPosition({ paraIndex: item.paraIndex });
        },
        goToPosition,
        setHighlights,
        applyPrefs: (nextPrefs) => {
            applyPrefs(nextPrefs);
            reportPosition();
        },
        destroy: () => {
            window.clearTimeout(selTimer);
            document.removeEventListener('selectionchange', scheduleInspect);
            cancelAnimationFrame(scrollRaf);
            scroller.removeEventListener('scroll', onScroll);
            scroller.removeEventListener('click', onClick);
        },
    };
}
