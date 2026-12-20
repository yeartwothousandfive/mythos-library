# Vendored Frontend Libraries & Supply-Chain Integrity

Mythos Library intentionally avoids a Node.js build pipeline so deployments stay zero-build, self-contained, and deterministic. Third-party browser reader libraries are committed under `public/assets/vendor/` with full license attributions in [`THIRD_PARTY_LICENSES.md`](THIRD_PARTY_LICENSES.md).

## 1. PDF.js (`public/assets/vendor/pdfjs/`)

- **Upstream:** https://github.com/mozilla/pdf.js (`pdfjs-dist`)
- **Version:** `5.5.207` (patched past CVE-2024-4367)
- **License:** Apache-2.0 (`public/assets/vendor/pdfjs/LICENSE`)
- **Used by:**
  - `public/assets/js/reader/engine-pdf.js` (built-in PDF reader, invoked with `isEvalSupported: false`)
  - `public/assets/js/uploader.js` (client-side page-1 cover thumbnail rendering on `/manage`)
- **Local patches:** None.
- **Upgrade checklist:**
  1. Replace `pdf.min.js`, `pdf.worker.min.js`, `cmaps/`, `iccs/`, `standard_fonts/`, and `wasm/` from the matching `pdfjs-dist` release.
  2. Verify CSP headers in `src/Core/Response.php` (`readerContentSecurityPolicy()` and `manageContentSecurityPolicy()`) still permit `worker-src 'self' blob:` and `script-src 'self' 'wasm-unsafe-eval'`.
  3. Recompute SHA-256 checksums below and test both reading a PDF and uploading a new PDF on `/manage`.

## 2. foliate-js (`public/assets/vendor/foliate-js/`)

- **Upstream:** https://github.com/johnfactotum/foliate-js
- **Snapshot:** Vendored upstream snapshot (2025-Q4 / main branch, including `vendor/zip.js` BSD-3-Clause and `vendor/fflate.js` MIT)
- **License:** MIT (`public/assets/vendor/foliate-js/LICENSE`) + `THIRD_PARTY_LICENSES.md`
- **Used by:** `public/assets/js/reader/engine-foliate.js` (EPUB, CBZ, MOBI reader)
- **Local patches (MUST preserve on upgrade):**
  - **`fixed-layout.js`:** Fetches `blob:` section URLs, sanitizes chapter HTML via `public/assets/js/reader/sanitize-html.js`, and loads via `iframe.srcdoc` to prevent untrusted EPUB script/iframe injection and Android/Chromium `blob:` iframe stalls.
  - **`paginator.js`:** Fetches `blob:` chapter URLs, sanitizes & normalizes XHTML to clean HTML5 via `public/assets/js/reader/sanitize-html.js`, loads via `this.#iframe.srcdoc`, and fixes scrolled-mode layout/container overscroll (`overscroll-behavior: contain` on `#container`, hiding `#header`/`#footer`, measuring cross-axis width before expanding, ignoring height-only container resizes in scrolled mode, and clearing `#justAnchored` when scroll offset does not change).
  - **`view.js`:** Cache-busts the dynamic `./paginator.js?v=2` import so returning browsers fetch patched `paginator.js`.
- **Upgrade checklist:**
  1. Diff upstream `fixed-layout.js` and `paginator.js` and re-apply the `sanitizeChapterHtml` + `srcdoc` patch above.
  2. Run `node --test tests/js/*.test.mjs` and verify EPUB, CBZ, and MOBI open and paginate cleanly on desktop and mobile.
  3. Update SHA-256 checksums below.

## 3. Verifiable SHA-256 Checksums

Verify vendored bundles at any time with:

```bash
sha256sum public/assets/vendor/pdfjs/pdf.min.js \
          public/assets/vendor/pdfjs/pdf.worker.min.js \
          public/assets/vendor/foliate-js/view.js \
          public/assets/vendor/foliate-js/paginator.js \
          public/assets/vendor/foliate-js/fixed-layout.js \
          public/assets/vendor/foliate-js/vendor/zip.js \
          public/assets/vendor/foliate-js/vendor/fflate.js
```

| File | SHA-256 |
|------|---------|
| `public/assets/vendor/pdfjs/pdf.min.js` | `cfc0e86f5e5a821d081c98d249123048590aa6d806372793c1e727baf82030cf` |
| `public/assets/vendor/pdfjs/pdf.worker.min.js` | `a8d200fdf60c66446a5ad28ee255400108a7cb57787d0a0d81a6063056824269` |
| `public/assets/vendor/foliate-js/view.js` | `aec8b4322e4622b822082a245499845620fdad8d92efb3e7963bd356c4bd7139` |
| `public/assets/vendor/foliate-js/paginator.js` | `7719f9e454e002076cb5a0eefaba4a1a21f91c6160a06d07749cc4479297e919` |
| `public/assets/vendor/foliate-js/fixed-layout.js` | `81f2dbf6f97ee517d2ea83be350f07364c2dac37c8f03b16ee78ddcd57deb252` |
| `public/assets/vendor/foliate-js/vendor/zip.js` | `2a0d43157e4a447c6e43351225758795b75a33e8dfec10c6767248df2182949a` |
| `public/assets/vendor/foliate-js/vendor/fflate.js` | `e63bcc21f83a43e5f71d5cbefd351ff4d4dbd57bef8b29ad65c8bd65752f6e6b` |
