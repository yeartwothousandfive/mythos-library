(() => {
    const csrfMeta = document.querySelector('meta[name="mythos-csrf"]');
    const csrfToken = csrfMeta ? csrfMeta.getAttribute('content') || '' : '';

    const ALLOWED_EXTS = ['epub', 'pdf', 'cbz', 'cbr', 'mobi', 'txt'];

    // --- Mobile-safe file picker guard (prevents false tab-switch lock on Android/iOS) ---
    let pickerResetTimer = null;

    function markFilePickerOpen() {
        window.__mythosFilePickerOpen = true;
        if (pickerResetTimer !== null) {
            window.clearTimeout(pickerResetTimer);
        }
        // Safety fallback: never leave the flag stuck open indefinitely
        pickerResetTimer = window.setTimeout(() => {
            window.__mythosFilePickerOpen = false;
            pickerResetTimer = null;
        }, 120000);
    }

    function markFilePickerClosed() {
        if (pickerResetTimer !== null) {
            window.clearTimeout(pickerResetTimer);
            pickerResetTimer = null;
        }
        window.setTimeout(() => {
            window.__mythosFilePickerOpen = false;
        }, 350);
    }

    window.addEventListener('focus', () => {
        if (window.__mythosFilePickerOpen === true) {
            markFilePickerClosed();
        }
    });

    // Expose helper so book-detail.js cover picker can reuse it too
    window.__mythosMarkFilePickerOpen = markFilePickerOpen;
    window.__mythosMarkFilePickerClosed = markFilePickerClosed;

    // --- Helpers ---
    function getExtension(filename) {
        const idx = filename.lastIndexOf('.');
        return idx >= 0 ? filename.slice(idx + 1).toLowerCase() : '';
    }

    function formatBytes(bytes) {
        if (bytes < 1024) return bytes + ' B';
        const units = ['KB', 'MB', 'GB', 'TB'];
        let val = bytes / 1024;
        for (const unit of units) {
            if (val < 1024 || unit === 'TB') {
                const digits = val >= 100 ? 0 : (val >= 10 ? 1 : 2);
                return val.toFixed(digits) + ' ' + unit;
            }
            val /= 1024;
        }
        return bytes + ' B';
    }

    function bytesToHex(buffer) {
        const view = new Uint8Array(buffer);
        let hex = '';
        for (let i = 0; i < view.length; i++) {
            hex += view[i].toString(16).padStart(2, '0');
        }
        return hex;
    }

    // Compact pure-JS streaming SHA-256 (FIPS 180-4) for large files (>40 MB) or non-HTTPS LAN
    class StreamingSha256 {
        constructor() {
            this.h = new Uint32Array([
                0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a,
                0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19,
            ]);
            this.k = new Uint32Array([
                0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
                0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
                0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
                0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
                0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
                0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
                0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
                0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2,
            ]);
            this.buffer = new Uint8Array(64);
            this.bufLen = 0;
            this.totalBytes = 0;
            this.w = new Uint32Array(64);
        }

        update(chunk) {
            this.totalBytes += chunk.length;
            let offset = 0;
            if (this.bufLen > 0) {
                const needed = 64 - this.bufLen;
                const copyLen = Math.min(needed, chunk.length);
                this.buffer.set(chunk.subarray(0, copyLen), this.bufLen);
                this.bufLen += copyLen;
                offset += copyLen;
                if (this.bufLen === 64) {
                    this.processBlock(this.buffer, 0);
                    this.bufLen = 0;
                }
            }
            while (offset + 64 <= chunk.length) {
                this.processBlock(chunk, offset);
                offset += 64;
            }
            if (offset < chunk.length) {
                this.buffer.set(chunk.subarray(offset), 0);
                this.bufLen = chunk.length - offset;
            }
        }

        digestHex() {
            const bitLenHi = Math.floor(this.totalBytes / 0x20000000);
            const bitLenLo = (this.totalBytes << 3) >>> 0;
            const padLen = (this.bufLen < 56 ? 56 : 120) - this.bufLen;
            const pad = new Uint8Array(padLen + 8);
            pad[0] = 0x80;
            const dv = new DataView(pad.buffer);
            dv.setUint32(padLen, bitLenHi, false);
            dv.setUint32(padLen + 4, bitLenLo, false);
            this.update(pad);

            let out = '';
            for (let i = 0; i < 8; i++) {
                out += this.h[i].toString(16).padStart(8, '0');
            }
            return out;
        }

        processBlock(data, offset) {
            const w = this.w;
            const k = this.k;
            const h = this.h;
            for (let i = 0; i < 16; i++) {
                const j = offset + i * 4;
                w[i] = ((data[j] << 24) | (data[j + 1] << 16) | (data[j + 2] << 8) | data[j + 3]) >>> 0;
            }
            for (let i = 16; i < 64; i++) {
                const s0 = ((w[i - 15] >>> 7) | (w[i - 15] << 25)) ^ ((w[i - 15] >>> 18) | (w[i - 15] << 14)) ^ (w[i - 15] >>> 3);
                const s1 = ((w[i - 2] >>> 17) | (w[i - 2] << 15)) ^ ((w[i - 2] >>> 19) | (w[i - 2] << 13)) ^ (w[i - 2] >>> 10);
                w[i] = (w[i - 16] + s0 + w[i - 7] + s1) >>> 0;
            }
            let a = h[0], b = h[1], c = h[2], d = h[3], e = h[4], f = h[5], g = h[6], hh = h[7];
            for (let i = 0; i < 64; i++) {
                const S1 = ((e >>> 6) | (e << 26)) ^ ((e >>> 11) | (e << 21)) ^ ((e >>> 25) | (e << 7));
                const ch = (e & f) ^ (~e & g);
                const temp1 = (hh + S1 + ch + k[i] + w[i]) >>> 0;
                const S0 = ((a >>> 2) | (a << 30)) ^ ((a >>> 13) | (a << 19)) ^ ((a >>> 22) | (a << 10));
                const maj = (a & b) ^ (a & c) ^ (b & c);
                const temp2 = (S0 + maj) >>> 0;
                hh = g; g = f; f = e; e = (d + temp1) >>> 0;
                d = c; c = b; b = a; a = (temp1 + temp2) >>> 0;
            }
            h[0] = (h[0] + a) >>> 0; h[1] = (h[1] + b) >>> 0; h[2] = (h[2] + c) >>> 0; h[3] = (h[3] + d) >>> 0;
            h[4] = (h[4] + e) >>> 0; h[5] = (h[5] + f) >>> 0; h[6] = (h[6] + g) >>> 0; h[7] = (h[7] + hh) >>> 0;
        }
    }

    async function computeFileSha256(file) {
        if (window.crypto && window.crypto.subtle && file.size <= 40 * 1024 * 1024) {
            const buf = await file.arrayBuffer();
            const digest = await window.crypto.subtle.digest('SHA-256', buf);
            return bytesToHex(digest);
        }

        const hasher = new StreamingSha256();
        const chunkSize = 2 * 1024 * 1024;
        for (let offset = 0; offset < file.size; offset += chunkSize) {
            const slice = file.slice(offset, Math.min(offset + chunkSize, file.size));
            const buf = await slice.arrayBuffer();
            hasher.update(new Uint8Array(buf));
        }
        return hasher.digestHex();
    }

    // Best-effort client-side PDF page-1 cover renderer using vendored Mozilla PDF.js (zero server binaries)
    let pdfjsPromise = null;
    async function generatePdfCoverBase64(file) {
        // Avoid decoding massive >60 MB PDFs in mobile browser RAM during upload
        if (!file || file.size > 60 * 1024 * 1024) return null;
        let pdf = null;
        try {
            if (!pdfjsPromise) {
                pdfjsPromise = import('/assets/vendor/pdfjs/pdf.min.js')
                    .then((lib) => {
                        lib.GlobalWorkerOptions.workerSrc = '/assets/vendor/pdfjs/pdf.worker.min.js';
                        return lib;
                    })
                    .catch((err) => {
                        pdfjsPromise = null;
                        throw err;
                    });
            }
            const pdfjsLib = await pdfjsPromise;
            const data = new Uint8Array(await file.arrayBuffer());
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
            pdf = await loadingTask.promise;
            const page = await pdf.getPage(1);
            const baseVp = page.getViewport({ scale: 1 });
            const targetWidth = 560;
            const scale = Math.min(2.0, Math.max(0.3, targetWidth / Math.max(1, baseVp.width)));
            const vp = page.getViewport({ scale });

            const canvas = document.createElement('canvas');
            canvas.width = Math.max(1, Math.round(vp.width));
            canvas.height = Math.max(1, Math.round(vp.height));
            const ctx = canvas.getContext('2d');
            if (!ctx) {
                return null;
            }
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(0, 0, canvas.width, canvas.height);

            await page.render({ canvasContext: ctx, viewport: vp }).promise;
            const dataUrl = canvas.toDataURL('image/jpeg', 0.84);
            return dataUrl && dataUrl.startsWith('data:image/jpeg;base64,') ? dataUrl : null;
        } catch {
            return null;
        } finally {
            if (pdf) {
                try { await pdf.destroy(); } catch {}
            }
        }
    }

    async function apiPost(url, payload) {
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'fetch',
                'X-CSRF-Token': csrfToken,
            },
            credentials: 'same-origin',
            body: JSON.stringify(payload),
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            throw new Error(data.error || 'Request failed (HTTP ' + response.status + ').');
        }
        return data;
    }

    function uploadDirectPut(url, headers, file, onProgress) {
        return new Promise((resolve, reject) => {
            const xhr = new XMLHttpRequest();
            xhr.open('PUT', url, true);
            for (const [k, v] of Object.entries(headers || {})) {
                xhr.setRequestHeader(k, v);
            }
            xhr.upload.addEventListener('progress', (event) => {
                if (event.lengthComputable && typeof onProgress === 'function') {
                    const pct = Math.min(100, Math.round((event.loaded / event.total) * 100));
                    onProgress(pct, event.loaded, event.total);
                }
            });
            xhr.addEventListener('load', () => {
                if (xhr.status >= 200 && xhr.status < 300) {
                    resolve();
                } else {
                    let detail = '';
                    try {
                        const raw = xhr.responseText || '';
                        const codeMatch = raw.match(/<Code>([^<]+)<\/Code>/i);
                        const msgMatch = raw.match(/<Message>([^<]+)<\/Message>/i);
                        const code = codeMatch ? codeMatch[1].trim() : '';
                        const msg = msgMatch ? msgMatch[1].trim() : '';
                        if (code && msg && code.toLowerCase() !== msg.toLowerCase()) {
                            detail = ' (' + code + ': ' + msg.slice(0, 140) + ')';
                        } else if (code) {
                            detail = ' (' + code + ')';
                        }
                    } catch (_) {
                        // Ignore parse errors
                    }
                    reject(new Error('Storage upload rejected (HTTP ' + xhr.status + ')' + detail + '. Check R2 credentials or run Storage Audit on /system.'));
                }
            });
            xhr.addEventListener('error', () => {
                reject(new Error('Upload blocked by R2 (CORS or R2 rejected the signed PUT). Verify R2 CORS, R2_ENDPOINT, and R2 credentials via /system Storage Audit.'));
            });
            xhr.addEventListener('abort', () => {
                reject(new Error('Upload cancelled.'));
            });
            xhr.send(file);
        });
    }

    async function runDirectUploadPipeline({ file, bookId, metadata, onStep, onProgress }) {
        const ext = getExtension(file.name);
        if (!ALLOWED_EXTS.includes(ext)) {
            throw new Error('Unsupported format ".' + (ext || '?') + '". Allowed: EPUB, PDF, CBZ, CBR, MOBI, TXT.');
        }

        onStep('Calculating SHA-256 checksum…');
        const sha256 = await computeFileSha256(file);

        onStep('Requesting private upload slot…');
        const initPayload = {
            filename: file.name,
            size: file.size,
            sha256,
        };
        if (bookId) {
            initPayload.book_id = bookId;
        }

        const initRes = await apiPost('/api/uploads/init', initPayload);
        const uploadId = initRes.upload_id;

        try {
            const dupNote = initRes.duplicate
                ? ' (Note: identical checksum already exists in "' + initRes.duplicate.title + '")'
                : '';
            onStep('Uploading directly to private storage…' + dupNote);
            await uploadDirectPut(initRes.upload_url, initRes.headers, file, onProgress);

            let coverDataBase64 = null;
            if (!bookId && ext === 'pdf') {
                onStep('Rendering PDF cover thumbnail…');
                coverDataBase64 = await generatePdfCoverBase64(file);
            }

            onStep('Validating file & extracting cover/metadata…');
            if (typeof onProgress === 'function') {
                onProgress(100, file.size, file.size);
            }

            const completePayload = Object.assign({
                upload_id: uploadId,
                sha256,
            }, metadata || {});
            if (coverDataBase64) {
                completePayload.cover_data_base64 = coverDataBase64;
            }

            return await apiPost('/api/uploads/complete', completePayload);
        } catch (err) {
            // Best-effort cleanup of any partial/rejected object
            apiPost('/api/uploads/abort', { upload_id: uploadId }).catch(() => {});
            throw err;
        }
    }

    // =========================================================================
    // 1. Main Upload Studio (/manage)
    // =========================================================================
    const studio = document.getElementById('upload-studio');
    if (studio) {
        const maxBytes = parseInt(studio.getAttribute('data-max-bytes') || '209715200', 10);
        const maxMb = studio.getAttribute('data-max-mb') || '200';
        const dropzone = document.getElementById('upload-dropzone');
        const fileInput = document.getElementById('book-file-input');
        const overridesBox = document.getElementById('single-upload-overrides');
        const queueWrap = document.getElementById('upload-queue-wrap');
        const queueEl = document.getElementById('upload-queue');
        const startBtn = document.getElementById('start-upload-btn');
        const clearBtn = document.getElementById('clear-queue-btn');

        const titleInput = document.getElementById('upload-title');
        const authorsInput = document.getElementById('upload-authors');
        const seriesInput = document.getElementById('upload-series');
        const statusSelect = document.getElementById('upload-status');

        let queuedFiles = [];
        let isUploading = false;

        function renderQueue() {
            if (!queueEl || !queueWrap) return;
            queueEl.textContent = '';

            if (queuedFiles.length === 0) {
                queueWrap.hidden = true;
                if (overridesBox) overridesBox.hidden = true;
                return;
            }

            queueWrap.hidden = false;
            if (overridesBox) {
                overridesBox.hidden = queuedFiles.length !== 1;
            }

            queuedFiles.forEach((item, index) => {
                const row = document.createElement('div');
                row.className = 'queue-item';
                row.setAttribute('data-queue-index', String(index));

                const top = document.createElement('div');
                top.className = 'queue-item-top';

                const nameSpan = document.createElement('span');
                nameSpan.className = 'queue-item-name';
                nameSpan.textContent = item.file.name;

                const sizeSpan = document.createElement('span');
                sizeSpan.className = 'queue-item-size';
                sizeSpan.textContent = formatBytes(item.file.size);

                top.appendChild(nameSpan);
                top.appendChild(sizeSpan);

                const progress = document.createElement('progress');
                progress.className = 'queue-progress';
                progress.max = 100;
                progress.value = item.progress || 0;

                const statusEl = document.createElement('div');
                statusEl.className = 'queue-item-status' + (item.state ? ' is-' + item.state : '');
                statusEl.textContent = item.statusText || 'Ready to upload';

                if (item.redirectUrl) {
                    const link = document.createElement('a');
                    link.href = item.redirectUrl;
                    link.className = 'queue-open-link';
                    link.textContent = 'Open Book →';
                    statusEl.appendChild(document.createTextNode(' '));
                    statusEl.appendChild(link);
                }

                row.appendChild(top);
                row.appendChild(progress);
                row.appendChild(statusEl);
                queueEl.appendChild(row);
            });
        }

        function addFiles(fileList) {
            if (isUploading) return;
            const incoming = Array.from(fileList || []);
            if (incoming.length === 0) return;

            for (const file of incoming) {
                const ext = getExtension(file.name);
                let state = 'ready';
                let statusText = 'Ready to upload';
                if (!ALLOWED_EXTS.includes(ext)) {
                    state = 'error';
                    statusText = 'Unsupported format (allowed: EPUB, PDF, CBZ, CBR, MOBI, TXT).';
                } else if (file.size <= 0) {
                    state = 'error';
                    statusText = 'File is empty.';
                } else if (file.size > maxBytes) {
                    state = 'error';
                    statusText = 'Exceeds maximum file size of ' + maxMb + ' MB.';
                }
                queuedFiles.push({
                    file,
                    state,
                    statusText,
                    progress: 0,
                    redirectUrl: null,
                });
            }
            renderQueue();
        }

        if (dropzone && fileInput) {
            dropzone.addEventListener('click', () => {
                if (fileInput.disabled || isUploading) return;
                markFilePickerOpen();
                fileInput.click();
            });

            dropzone.addEventListener('keydown', (event) => {
                if ((event.key === 'Enter' || event.key === ' ') && !fileInput.disabled && !isUploading) {
                    event.preventDefault();
                    markFilePickerOpen();
                    fileInput.click();
                }
            });

            fileInput.addEventListener('click', markFilePickerOpen);
            fileInput.addEventListener('cancel', markFilePickerClosed);
            fileInput.addEventListener('change', () => {
                markFilePickerClosed();
                addFiles(fileInput.files);
                fileInput.value = '';
            });

            dropzone.addEventListener('dragover', (event) => {
                event.preventDefault();
                if (!fileInput.disabled) {
                    dropzone.classList.add('is-dragover');
                }
            });

            dropzone.addEventListener('dragleave', () => {
                dropzone.classList.remove('is-dragover');
            });

            dropzone.addEventListener('drop', (event) => {
                event.preventDefault();
                dropzone.classList.remove('is-dragover');
                if (!fileInput.disabled && event.dataTransfer) {
                    addFiles(event.dataTransfer.files);
                }
            });
        }

        if (clearBtn) {
            clearBtn.addEventListener('click', () => {
                if (isUploading) return;
                queuedFiles = [];
                renderQueue();
            });
        }

        if (startBtn) {
            startBtn.addEventListener('click', async () => {
                if (isUploading || queuedFiles.length === 0) return;

                const readyItems = queuedFiles.filter((q) => q.state === 'ready' || q.state === 'error');
                if (readyItems.length === 0) return;

                isUploading = true;
                startBtn.disabled = true;
                if (clearBtn) clearBtn.disabled = true;

                const isSingle = queuedFiles.length === 1;
                let lastRedirect = null;
                let successCount = 0;

                for (const item of readyItems) {
                    const metadata = isSingle ? {
                        title: titleInput ? titleInput.value.trim() : '',
                        authors: authorsInput ? authorsInput.value.trim() : '',
                        series_name: seriesInput ? seriesInput.value.trim() : '',
                        reading_status: statusSelect ? statusSelect.value : 'not_started',
                    } : {};

                    item.state = 'uploading';
                    renderQueue();

                    try {
                        const result = await runDirectUploadPipeline({
                            file: item.file,
                            bookId: null,
                            metadata,
                            onStep: (text) => {
                                item.statusText = text;
                                renderQueue();
                            },
                            onProgress: (pct) => {
                                item.progress = pct;
                                window.__mythosMarkActivity?.();
                                const row = queueEl ? queueEl.querySelector('[data-queue-index="' + queuedFiles.indexOf(item) + '"] progress') : null;
                                if (row) {
                                    row.value = pct;
                                }
                            },
                        });

                        item.state = 'done';
                        item.progress = 100;
                        item.redirectUrl = result.redirect || null;
                        item.statusText = 'Saved "' + (result.title || item.file.name) + '"' + (result.has_cover ? ' (cover extracted)' : '') + '.';
                        lastRedirect = result.redirect || null;
                        successCount++;
                        renderQueue();
                    } catch (err) {
                        item.state = 'error';
                        item.statusText = err instanceof Error ? err.message : 'Upload failed.';
                        renderQueue();
                    }
                }

                isUploading = false;
                startBtn.disabled = false;
                if (clearBtn) clearBtn.disabled = false;

                if (isSingle && successCount === 1 && lastRedirect) {
                    window.setTimeout(() => {
                        window.__mythosMarkInternalNavigation?.();
                        window.location.href = lastRedirect;
                    }, 600);
                } else if (successCount > 0) {
                    // Refresh inventory table cleanly if all succeeded
                    const anyErrors = queuedFiles.some((q) => q.state === 'error');
                    if (!anyErrors) {
                        window.setTimeout(() => {
                            window.__mythosMarkInternalNavigation?.();
                            window.location.reload();
                        }, 900);
                    }
                }
            });
        }

        // PWA Web Share Target handoff: pick up files shared into Mythos from OS Share Sheet
        if (window.MythosOffline && window.MythosOffline.isSupported()) {
            const params = new URLSearchParams(window.location.search);
            if (params.get('shared') === '1') {
                window.MythosOffline.consumeSharedFiles().then((sharedFiles) => {
                    if (sharedFiles.length > 0) {
                        addFiles(sharedFiles);
                        studio.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    }
                    params.delete('shared');
                    const cleanUrl = window.location.pathname + (params.toString() ? '?' + params.toString() : '');
                    window.history.replaceState({}, '', cleanUrl);
                }).catch(() => {});
            }
        }
    }

    // =========================================================================
    // 2. Attach Additional Format Studio (/books/{id})
    // =========================================================================
    const attachBox = document.getElementById('attach-format-studio');
    if (attachBox) {
        const bookId = parseInt(attachBox.getAttribute('data-book-id') || '0', 10);
        const maxBytes = parseInt(attachBox.getAttribute('data-max-bytes') || '209715200', 10);
        const maxMb = attachBox.getAttribute('data-max-mb') || '200';
        const attachInput = document.getElementById('attach-file-input');
        const attachBtn = document.getElementById('attach-upload-btn');
        const attachStatus = document.getElementById('attach-status');

        if (attachInput && attachBtn && attachStatus) {
            attachInput.addEventListener('click', markFilePickerOpen);
            attachInput.addEventListener('cancel', markFilePickerClosed);
            attachInput.addEventListener('change', () => {
                markFilePickerClosed();
                const file = attachInput.files && attachInput.files[0];
                if (!file) {
                    attachBtn.disabled = true;
                    attachStatus.hidden = true;
                    return;
                }

                const ext = getExtension(file.name);
                if (!ALLOWED_EXTS.includes(ext)) {
                    attachBtn.disabled = true;
                    attachStatus.hidden = false;
                    attachStatus.className = 'attach-status is-error';
                    attachStatus.textContent = 'Unsupported format ".' + (ext || '?') + '". Allowed: EPUB, PDF, CBZ, CBR, MOBI, TXT.';
                    return;
                }
                if (file.size <= 0) {
                    attachBtn.disabled = true;
                    attachStatus.hidden = false;
                    attachStatus.className = 'attach-status is-error';
                    attachStatus.textContent = 'File is empty.';
                    return;
                }
                if (file.size > maxBytes) {
                    attachBtn.disabled = true;
                    attachStatus.hidden = false;
                    attachStatus.className = 'attach-status is-error';
                    attachStatus.textContent = 'File exceeds maximum upload size of ' + maxMb + ' MB.';
                    return;
                }

                attachBtn.disabled = false;
                attachStatus.hidden = true;
            });

            attachBtn.addEventListener('click', async () => {
                const file = attachInput.files && attachInput.files[0];
                if (!file || bookId <= 0) return;

                if (file.size > maxBytes) {
                    attachStatus.hidden = false;
                    attachStatus.className = 'attach-status is-error';
                    attachStatus.textContent = 'File exceeds maximum upload size of ' + maxMb + ' MB.';
                    return;
                }

                attachBtn.disabled = true;
                attachInput.disabled = true;
                attachStatus.hidden = false;
                attachStatus.className = 'attach-status';

                try {
                    await runDirectUploadPipeline({
                        file,
                        bookId,
                        metadata: {},
                        onStep: (text) => {
                            attachStatus.textContent = text;
                        },
                        onProgress: (pct) => {
                            attachStatus.textContent = 'Uploading directly to storage… ' + pct + '%';
                        },
                    });
                    attachStatus.className = 'attach-status is-done';
                    attachStatus.textContent = 'Format attached! Reloading…';
                    window.setTimeout(() => {
                        window.__mythosMarkInternalNavigation?.();
                        window.location.reload();
                    }, 500);
                } catch (err) {
                    attachStatus.className = 'attach-status is-error';
                    attachStatus.textContent = err instanceof Error ? err.message : 'Upload failed.';
                    attachBtn.disabled = false;
                    attachInput.disabled = false;
                }
            });
        }
    }
})();
