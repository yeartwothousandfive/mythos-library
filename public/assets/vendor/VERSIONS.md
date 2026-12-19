# Vendored Frontend Libraries

Mythos Library intentionally avoids a Node.js build pipeline so deployments stay zero-build, self-contained, and deterministic. Third-party browser reader libraries are committed under `public/assets/vendor/`.

## 1. PDF.js (`public/assets/vendor/pdfjs/`)

- **Upstream:** https://github.com/mozilla/pdf.js (`pdfjs-dist`)
- **Version:** `5.5.207`
- **License:** Apache-2.0 (`public/assets/vendor/pdfjs/LICENSE`)
- **Used by:**
  - `public/assets/js/reader/engine-pdf.js` (built-in PDF reader)
  - `public/assets/js/uploader.js` (client-side page-1 cover thumbnail rendering on `/manage`)
- **Local patches:** None.
- **Upgrade checklist:**
  1. Replace `pdf.min.js`, `pdf.worker.min.js`, `cmaps/`, `iccs/`, `standard_fonts/`, and `wasm/` from the matching `pdfjs-dist` release.
  2. Verify CSP headers in `src/Core/Response.php` (`readerContentSecurityPolicy()` and `manageContentSecurityPolicy()`) still permit `worker-src 'self' blob:` and `script-src 'self' 'wasm-unsafe-eval'`.
  3. Test both reading a PDF and uploading a new PDF on `/manage` (cover generation).

## 2. foliate-js (`public/assets/vendor/foliate-js/`)

- **Upstream:** https://github.com/johnfactotum/foliate-js
- **License:** MIT (`public/assets/vendor/foliate-js/LICENSE`)
- **Used by:** `public/assets/js/reader/engine-foliate.js` (EPUB, CBZ, MOBI reader)
- **Local patches (MUST preserve on upgrade):**
  - **`fixed-layout.js` (lines ~91–116):** Fetches `blob:` section URLs and loads them via `iframe.srcdoc` instead of `iframe.src = blob:...` to avoid Android/Chromium `blob:` iframe stalls under strict CSP.
  - **`paginator.js` (lines ~255–309):** Fetches `blob:` chapter URLs, normalizes XHTML to clean HTML5, and loads via `this.#iframe.srcdoc` for Android/Chromium reliability.
- **Upgrade checklist:**
  1. Diff upstream `fixed-layout.js` and `paginator.js` and re-apply the `srcdoc` patch above.
  2. Verify EPUB (reflowable + fixed-layout), CBZ, and MOBI open and paginate cleanly on both desktop and Android Chrome/Firefox.
