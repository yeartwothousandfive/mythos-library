/**
 * Defense-in-depth HTML sanitizer for untrusted EPUB / MOBI / FB2 chapter srcdoc documents.
 * Strips executable elements (<script>, <iframe>, <object>, <embed>, <applet>, <base>, <form>,
 * <meta http-equiv="refresh">), inline on* event handlers, and javascript:/vbscript:/data:text/html URLs
 * while preserving book typography, CSS, SVG, MathML, footnotes, and internal anchors.
 */

const BLOCKED_TAGS = new Set([
    'script',
    'iframe',
    'frame',
    'frameset',
    'object',
    'embed',
    'applet',
    'base',
    'form',
]);

const URL_ATTRS = new Set([
    'href',
    'src',
    'xlink:href',
    'action',
    'formaction',
    'poster',
    'data',
]);

export function isDangerousUrl(value) {
    if (typeof value !== 'string') return false;
    // Strip ASCII control characters & whitespace before protocol check (blocks "java\tscript:")
    const normalized = value.replace(/[\u0000-\u0020]+/g, '').toLowerCase();
    return (
        normalized.startsWith('javascript:')
        || normalized.startsWith('vbscript:')
        || normalized.startsWith('data:text/html')
        || normalized.startsWith('data:application/xhtml')
    );
}

/**
 * Fallback string sanitizer (also used when running unit tests in Node without a DOMParser).
 */
export function sanitizeChapterHtmlString(raw) {
    if (typeof raw !== 'string' || raw === '') return '';
    let html = raw
        .replace(/^\s*<\?xml[^?]*\?>\s*/i, '')
        // Strip blocked container tags + contents
        .replace(/<\s*(script|iframe|frame|frameset|object|embed|applet)\b[^>]*>[\s\S]*?<\s*\/\s*\1\s*>/gi, '')
        // Strip self-closing or unclosed blocked tags
        .replace(/<\s*(script|iframe|frame|frameset|object|embed|applet|base)\b[^>]*\/?>/gi, '')
        // Strip form opening/closing tags while keeping inner readable text
        .replace(/<\s*\/?\s*form\b[^>]*>/gi, '')
        // Strip meta refresh redirects
        .replace(/<\s*meta\b[^>]*http-equiv\s*=\s*["']?\s*refresh\b[^>]*>/gi, '')
        // Strip inline event handlers (onclick=..., onerror=..., onload=...)
        .replace(/\s+on[a-z]+\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]+)/gi, '')
        // Strip dangerous URL protocols in attributes
        .replace(/\b(href|src|xlink:href|action|formaction|poster)\s*=\s*(?:"([^"]*)"|'([^']*)')/gi, (match, attr, dq, sq) => {
            const val = dq !== undefined ? dq : (sq !== undefined ? sq : '');
            return isDangerousUrl(val) ? '' : match;
        });

    return html;
}

/**
 * Primary browser sanitizer using DOMParser (falls back cleanly to string sanitizer if DOMParser unavailable).
 */
export function sanitizeChapterHtml(raw) {
    if (typeof raw !== 'string' || raw === '') return '';

    const cleanedXhtml = raw
        .replace(/^\s*<\?xml[^?]*\?>\s*/i, '')
        .replace(/<((?:a|div|span|p|section|article|aside|header|footer|nav|main|blockquote|pre|code|em|strong|i|b|u|s|sup|sub|small|li|ul|ol|dl|dt|dd|table|thead|tbody|tr|th|td|figure|figcaption|h[1-6]|title|style)\b[^>]*?)\s*\/>/gi, (_, open) => {
            const tag = open.match(/^([a-z0-9]+)/i)[1];
            return `<${open}></${tag}>`;
        });

    if (typeof DOMParser === 'undefined') {
        return sanitizeChapterHtmlString(cleanedXhtml);
    }

    try {
        const parser = new DOMParser();
        const doc = parser.parseFromString(cleanedXhtml, 'text/html');
        if (!doc || !doc.documentElement) {
            return sanitizeChapterHtmlString(cleanedXhtml);
        }

        const elements = Array.from(doc.querySelectorAll('*'));
        for (const el of elements) {
            const tag = el.tagName ? el.tagName.toLowerCase() : '';
            if (BLOCKED_TAGS.has(tag)) {
                if (tag === 'form') {
                    // Unwrap <form> so any legitimate book text inside remains readable
                    const parent = el.parentNode;
                    if (parent) {
                        while (el.firstChild) parent.insertBefore(el.firstChild, el);
                        parent.removeChild(el);
                    }
                } else {
                    el.remove();
                }
                continue;
            }

            if (tag === 'meta') {
                const equiv = (el.getAttribute('http-equiv') || '').trim().toLowerCase();
                if (equiv === 'refresh' || equiv === 'set-cookie') {
                    el.remove();
                    continue;
                }
            }

            if (el.attributes) {
                for (const attr of Array.from(el.attributes)) {
                    const name = attr.name.toLowerCase();
                    if (name.startsWith('on')) {
                        el.removeAttribute(attr.name);
                        continue;
                    }
                    if (URL_ATTRS.has(name) && isDangerousUrl(attr.value)) {
                        el.removeAttribute(attr.name);
                    }
                }
            }
        }

        return '<!DOCTYPE html>' + doc.documentElement.outerHTML;
    } catch {
        return sanitizeChapterHtmlString(cleanedXhtml);
    }
}
