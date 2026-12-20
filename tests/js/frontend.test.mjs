import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

import {
    sanitizeChapterHtml,
    sanitizeChapterHtmlString,
    isDangerousUrl,
} from '../../public/assets/js/reader/sanitize-html.js';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

test('isDangerousUrl blocks javascript:, obfuscated javascript, vbscript, and data:text/html', () => {
    assert.equal(isDangerousUrl('javascript:alert(1)'), true);
    assert.equal(isDangerousUrl('  JaVa\tScRiPt:alert(1)'), true);
    assert.equal(isDangerousUrl('vbscript:msgbox(1)'), true);
    assert.equal(isDangerousUrl('data:text/html,<script>alert(1)</script>'), true);
    assert.equal(isDangerousUrl('#chapter-2'), false);
    assert.equal(isDangerousUrl('images/cover.png'), false);
    assert.equal(isDangerousUrl('https://example.org/notes'), false);
});

test('sanitizeChapterHtml strips scripts, iframes, object/embed, base, forms, meta-refresh, on* handlers & js URLs', () => {
    const hostile = `<?xml version="1.0" encoding="UTF-8"?>
<html xmlns="http://www.w3.org/1999/xhtml">
<head>
  <base href="https://evil.example/" />
  <meta http-equiv="refresh" content="0;url=https://evil.example" />
  <style>p { line-height: 1.6; }</style>
  <script src="/assets/js/app-shell.js"></script>
  <script>alert('xss')</script>
</head>
<body onload="steal()">
  <h1 onclick="pwn()">Chapter 1</h1>
  <p>Safe <em>prose</em> with <a href="javascript:alert(1)">bad link</a> and <a href="#fn1">good footnote</a>.</p>
  <img src="blob:https://lib.example/img1" onerror="alert(2)" alt="illustration" />
  <iframe src="/system"></iframe>
  <object data="/books/1/cover"></object>
  <form action="/logout" method="post"><p>Wrapped prose stays readable</p></form>
</body>
</html>`;

    const clean = sanitizeChapterHtml(hostile);
    assert.equal(/<script\b/i.test(clean), false, 'removes <script>');
    assert.equal(/<iframe\b/i.test(clean), false, 'removes <iframe>');
    assert.equal(/<object\b/i.test(clean), false, 'removes <object>');
    assert.equal(/<base\b/i.test(clean), false, 'removes <base>');
    assert.equal(/<form\b/i.test(clean), false, 'unwraps <form>');
    assert.equal(/http-equiv\s*=\s*["']?refresh/i.test(clean), false, 'removes meta refresh');
    assert.equal(/\son(?:load|click|error)\s*=/i.test(clean), false, 'removes on* event handlers');
    assert.equal(/javascript:/i.test(clean), false, 'removes javascript: URLs');

    // Preserves legitimate book content & CSS
    assert.equal(clean.includes('Chapter 1'), true);
    assert.equal(clean.includes('line-height: 1.6'), true);
    assert.equal(clean.includes('href="#fn1"'), true);
    assert.equal(clean.includes('Wrapped prose stays readable'), true);
});

test('sanitizeChapterHtmlString handles empty or non-string safely', () => {
    assert.equal(sanitizeChapterHtmlString(''), '');
    assert.equal(sanitizeChapterHtmlString(null), '');
});

test('Smart Shelf templates use matching #delete-entity-dialog IDs expected by organization.js', () => {
    for (const rel of ['templates/organization/smart_shelves.php', 'templates/organization/smart_shelf_show.php']) {
        const content = fs.readFileSync(path.join(ROOT, rel), 'utf8');
        assert.equal(content.includes('id="delete-entity-dialog"'), true, `${rel} must define #delete-entity-dialog`);
        assert.equal(content.includes('id="delete-entity-form"'), true, `${rel} must define #delete-entity-form`);
        assert.equal(content.includes('id="org-delete-dialog"'), false, `${rel} must not use mismatched #org-delete-dialog`);
    }
});

test('Programmatic form.submit() calls mark internal navigation to prevent Safari/Firefox false lockouts', () => {
    const files = [
        'public/assets/js/book-detail.js',
        'public/assets/js/library.js',
        'public/assets/js/organization.js',
        'public/assets/js/annotations.js',
        'public/assets/js/app-shell.js',
    ];
    for (const rel of files) {
        const src = fs.readFileSync(path.join(ROOT, rel), 'utf8');
        const lines = src.split('\n');
        lines.forEach((line, idx) => {
            if (line.includes('.submit()')) {
                const prevWindow = lines.slice(Math.max(0, idx - 3), idx + 1).join('\n');
                assert.equal(
                    prevWindow.includes('__mythosMarkInternalNavigation'),
                    true,
                    `${rel}:${idx + 1} calls .submit() without marking internal navigation`
                );
            }
        });
    }
});

test('Reader engine dispatches Escape on document (matching chrome.js listener) and disables PDF.js eval', () => {
    const foliate = fs.readFileSync(path.join(ROOT, 'public/assets/js/reader/engine-foliate.js'), 'utf8');
    assert.equal(foliate.includes("document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape'"), true);

    const pdfEngine = fs.readFileSync(path.join(ROOT, 'public/assets/js/reader/engine-pdf.js'), 'utf8');
    assert.equal(pdfEngine.includes('isEvalSupported: false'), true);

    const uploader = fs.readFileSync(path.join(ROOT, 'public/assets/js/uploader.js'), 'utf8');
    assert.equal(uploader.includes('isEvalSupported: false'), true);
});

test('Reader CSS does not reference undefined --r-bar-bg variable', () => {
    const readerCss = fs.readFileSync(path.join(ROOT, 'public/assets/css/reader.css'), 'utf8');
    assert.equal(readerCss.includes('--r-bar-bg'), false);
});

test('Bulk select overlays stay hidden until Select mode and do not overlap cover format badges', () => {
    const coreCss = fs.readFileSync(path.join(ROOT, 'public/assets/css/parts/core.css'), 'utf8');
    assert.match(coreCss, /\[hidden\]\s*\{[^}]*display:\s*none\s*!important;/s);

    const cloudCss = fs.readFileSync(path.join(ROOT, 'public/assets/css/parts/cloud-pwa.css'), 'utf8');
    assert.match(cloudCss, /\.book-select-overlay\[hidden\]\s*\{[^}]*display:\s*none;/s);
    assert.match(cloudCss, /body\.is-bulk-mode\s+\.book-card\s+\.cover-format-tag\s*\{[^}]*left:/s);

    const libraryTpl = fs.readFileSync(path.join(ROOT, 'templates/library/index.php'), 'utf8');
    assert.equal(libraryTpl.includes('<label class="book-select-overlay" hidden>'), true);
});

test('All PHP templates maintain strict CSP & zero inline event handlers (on*=)', () => {
    const walk = (dir) => {
        const out = [];
        for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
            const full = path.join(dir, entry.name);
            if (entry.isDirectory()) out.push(...walk(full));
            else if (entry.name.endsWith('.php')) out.push(full);
        }
        return out;
    };

    for (const file of walk(path.join(ROOT, 'templates'))) {
        const raw = fs.readFileSync(file, 'utf8');
        const stripped = raw.replace(/<\?(?:php|=)[\s\S]*?\?>/g, '');
        assert.equal(/<style\b/i.test(stripped), false, `${file} contains inline <style>`);
        assert.equal(/\sstyle\s*=/i.test(stripped), false, `${file} contains inline style=`);
        assert.equal(/\son[a-z]+\s*=/i.test(stripped), false, `${file} contains inline on*= handler`);
    }
});

test('Mythos design toolkit palette tokens, SVG brand mark & PWA manifest stay consistent and CSP-safe', () => {
    const themeCss = fs.readFileSync(path.join(ROOT, 'public/assets/css/theme.css'), 'utf8').toLowerCase();
    for (const hex of ['#d8a164', '#9f5437', '#25424b', '#141e25', '#6b7280', '#e5d5b8']) {
        assert.equal(themeCss.includes(hex), true, `theme.css should include toolkit color ${hex}`);
    }

    const iconsPhp = fs.readFileSync(path.join(ROOT, 'src/Core/Icons.php'), 'utf8');
    assert.equal(iconsPhp.includes('function brandMark('), true, 'Icons::brandMark() should exist');
    assert.equal(iconsPhp.includes('url(#'), false, 'Inline SVG brandMark must avoid url(#id) defs collisions');
    assert.equal(fs.existsSync(path.join(ROOT, 'public/icons/mythos-mark.svg')), true, 'SVG brand mark favicon exists');

    const manifest = JSON.parse(fs.readFileSync(path.join(ROOT, 'public/manifest.webmanifest'), 'utf8'));
    assert.equal(manifest.theme_color, '#141e25');
});

test('sanitizeChapterHtml blocks <noscript> mXSS, <template>, SVG data URLs, entity protocols, unquoted URLs & slash handlers', () => {
    assert.equal(isDangerousUrl('data:image/svg+xml,<svg onload=alert(1)>'), true);
    assert.equal(isDangerousUrl('&#106;avascript:alert(1)'), true);
    assert.equal(isDangerousUrl('&#x6a;avascript:alert(1)'), true);

    const mxss = `<noscript><p title="</noscript><script src='/assets/js/app-shell.js'></script>"></p></noscript>`
        + `<template><img src=x onerror=alert(1)></template>`
        + `<img/onerror=alert(2) src="ok.png">`
        + `<a href=javascript:alert(3)>unquoted</a>`
        + `<a href="&#106;avascript:alert(4)">entity</a>`
        + `<meta http-equiv="set-cookie" content="a=b">`;
    const clean = sanitizeChapterHtml(mxss);
    assert.equal(/<noscript\b/i.test(clean), false, 'removes <noscript>');
    assert.equal(/<template\b/i.test(clean), false, 'removes <template>');
    assert.equal(/onerror\s*=/i.test(clean), false, 'removes slash-separated onerror');
    assert.equal(/javascript:/i.test(clean), false, 'removes unquoted/entity javascript URLs');
    assert.equal(/set-cookie/i.test(clean), false, 'removes meta set-cookie');
});

test('Frontend regressions: confirm dialog reset, list-view pagination, cross-realm click & WCAG danger tokens', () => {
    const appShell = fs.readFileSync(path.join(ROOT, 'public/assets/js/app-shell.js'), 'utf8');
    assert.equal(appShell.includes("confirmDialog.addEventListener('cancel', clearPendingConfirm)"), true);
    assert.equal(appShell.includes("confirmDialog.addEventListener('close', clearPendingConfirm)"), true);

    const libraryTpl = fs.readFileSync(path.join(ROOT, 'templates/library/index.php'), 'utf8');
    const gridEnd = libraryTpl.indexOf('</section>\n<?php endif; ?>');
    const paginationPos = libraryTpl.indexOf('class="pagination-bar"');
    assert.equal(gridEnd > 0 && paginationPos > gridEnd, true, 'Pagination must render outside Grid View else branch so List View paginates');

    const foliate = fs.readFileSync(path.join(ROOT, 'public/assets/js/reader/engine-foliate.js'), 'utf8');
    assert.equal(foliate.includes('event.target instanceof Element'), false, 'Avoid cross-realm instanceof Element inside chapter iframe');
    assert.equal(foliate.includes('doc.defaultView?.getSelection?.()'), true, 'Use iframe window getSelection to resist DOM clobbering');

    const readerCss = fs.readFileSync(path.join(ROOT, 'public/assets/css/reader.css'), 'utf8');
    assert.equal(readerCss.includes('--r-danger: #a42626'), true, 'Light reader theme defines WCAG AA danger color');
});

test('Scroll mode allows scroll chaining out of chapter iframe and prevents resize/anchor snap-backs', () => {
    const foliate = fs.readFileSync(path.join(ROOT, 'public/assets/js/reader/engine-foliate.js'), 'utf8');
    assert.equal(
        /overscroll-behavior(?:-y)?\s*:\s*(?:contain|none)/i.test(foliate),
        false,
        'Chapter iframe stylesheet must never set overscroll-behavior contain/none (it blocks scroll chaining to #container)'
    );
    assert.equal(
        foliate.includes('overscroll-behavior: auto !important;'),
        true,
        'Chapter iframe :root enforces overscroll-behavior: auto so EPUB styles cannot trap scrolling'
    );
    assert.equal(
        foliate.includes('setAttrIfChanged('),
        true,
        'engine-foliate should avoid rewriting unchanged renderer attributes'
    );

    const paginator = fs.readFileSync(path.join(ROOT, 'public/assets/vendor/foliate-js/paginator.js'), 'utf8');
    assert.match(
        paginator,
        /:host\(\[flow="scrolled"\]\)\s+#container\s*\{[^}]*overflow:\s*auto;[^}]*overscroll-behavior:\s*contain;/s,
        'foliate-paginator #container owns scroll and overscroll containment in scrolled mode'
    );
    assert.equal(
        paginator.includes('if (oldValue === value) return'),
        true,
        'attributeChangedCallback ignores no-op attribute writes'
    );
    assert.equal(
        paginator.includes('if (this.scrolled && this.#lastInlineSize === inlineSize)'),
        true,
        'ResizeObserver ignores viewport height-only resizes in scrolled mode (mobile URL bar show/hide)'
    );
    const resetIdx = paginator.indexOf("this.#iframe.style[otherSide] = '100%'", paginator.indexOf('} else {'));
    const measureIdx = paginator.indexOf('const contentSize = documentElement.getBoundingClientRect()[side]');
    assert.equal(
        resetIdx > 0 && measureIdx > resetIdx,
        true,
        'View.expand() resets cross-axis size to 100% before measuring scrolled contentSize'
    );

    const readerApp = fs.readFileSync(path.join(ROOT, 'public/assets/js/reader/app.js'), 'utf8');
    assert.equal(
        readerApp.includes('const ASSET_QUERY = new URL(import.meta.url).search;'),
        true,
        'Reader entry propagates cache-busting query string to dynamic engine imports'
    );
});
