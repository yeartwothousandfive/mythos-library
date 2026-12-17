/* Mythos Library — clean plain-text (TXT) reader engine */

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

    function reportPosition() {
        const maxScroll = Math.max(0, scroller.scrollHeight - scroller.clientHeight);
        const fraction = maxScroll > 0 ? Math.max(0, Math.min(1, scroller.scrollTop / maxScroll)) : 1;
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

    // Apply initial typography before restoring position
    applyPrefs(ctx.prefs);

    // Restore saved paragraph or fraction
    if (ctx.saved) {
        if (typeof ctx.saved.paraIndex === 'number' && nodes[ctx.saved.paraIndex]) {
            scroller.scrollTop = Math.max(0, nodes[ctx.saved.paraIndex].offsetTop - 72);
        } else if (typeof ctx.saved.fraction === 'number') {
            const maxScroll = Math.max(0, scroller.scrollHeight - scroller.clientHeight);
            scroller.scrollTop = Math.round(Math.max(0, Math.min(1, ctx.saved.fraction)) * maxScroll);
        }
    }

    reportPosition();

    let scrollRaf = 0;
    const onScroll = () => {
        if (scrollRaf) return;
        scrollRaf = requestAnimationFrame(() => {
            scrollRaf = 0;
            reportPosition();
        });
    };
    scroller.addEventListener('scroll', onScroll, { passive: true });

    let downX = 0;
    let downY = 0;
    let moved = false;
    scroller.addEventListener('pointerdown', (event) => {
        downX = event.clientX;
        downY = event.clientY;
        moved = false;
    }, { passive: true });
    scroller.addEventListener('pointermove', (event) => {
        if (Math.hypot(event.clientX - downX, event.clientY - downY) > 12) moved = true;
    }, { passive: true });

    const onClick = () => {
        if (moved) return;
        const sel = window.getSelection?.();
        if (sel && sel.toString().trim().length > 0) return;
        ctx.toggleChrome();
    };
    scroller.addEventListener('click', onClick);

    return {
        prev: () => scroller.scrollBy({ top: -Math.round(scroller.clientHeight * 0.85), behavior: 'smooth' }),
        next: () => scroller.scrollBy({ top: Math.round(scroller.clientHeight * 0.85), behavior: 'smooth' }),
        seek: (fraction) => {
            const maxScroll = Math.max(0, scroller.scrollHeight - scroller.clientHeight);
            scroller.scrollTop = Math.round(Math.max(0, Math.min(1, fraction)) * maxScroll);
            reportPosition();
        },
        goToToc: (item) => {
            const node = nodes[item.paraIndex];
            if (node) {
                scroller.scrollTop = Math.max(0, node.offsetTop - 72);
                reportPosition();
            }
        },
        applyPrefs: (nextPrefs) => {
            applyPrefs(nextPrefs);
            reportPosition();
        },
        destroy: () => {
            cancelAnimationFrame(scrollRaf);
            scroller.removeEventListener('scroll', onScroll);
            scroller.removeEventListener('click', onClick);
        },
    };
}
