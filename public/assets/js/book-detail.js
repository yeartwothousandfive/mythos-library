(() => {
    const csrfMeta = document.querySelector('meta[name="mythos-csrf"]');
    const csrfToken = csrfMeta ? csrfMeta.getAttribute('content') || '' : '';

    // 1. Safe Delete Confirmation Dialog (Manage Books + Book Details)
    const deleteDialog = document.getElementById('delete-book-dialog');
    const deleteForm = document.getElementById('delete-book-form');
    const deleteBookName = document.getElementById('delete-dialog-book-name');
    const deleteReturnTo = document.getElementById('delete-return-to');

    if (deleteDialog && deleteForm) {
        document.querySelectorAll('[data-delete-book-id]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const id = btn.getAttribute('data-delete-book-id') || '';
                const title = btn.getAttribute('data-delete-book-title') || 'this book';
                const returnTo = btn.getAttribute('data-delete-return') || '/library';

                deleteForm.action = '/books/' + encodeURIComponent(id) + '/delete';
                if (deleteBookName) {
                    deleteBookName.textContent = '"' + title + '"';
                }
                if (deleteReturnTo) {
                    deleteReturnTo.value = returnTo;
                }

                if (typeof deleteDialog.showModal === 'function') {
                    deleteDialog.showModal();
                } else {
                    deleteDialog.setAttribute('open', '');
                }
            });
        });

        deleteDialog.querySelectorAll('[data-dialog-close]').forEach((closeBtn) => {
            closeBtn.addEventListener('click', () => {
                if (typeof deleteDialog.close === 'function') {
                    deleteDialog.close();
                } else {
                    deleteDialog.removeAttribute('open');
                }
            });
        });

        deleteDialog.addEventListener('click', (event) => {
            if (event.target === deleteDialog && typeof deleteDialog.close === 'function') {
                deleteDialog.close();
            }
        });
    }

    // 2. Quick Reading Status Selector on Book Detail page
    const statusSelect = document.getElementById('quick-status-select');
    const statusForm = document.getElementById('quick-status-form');
    if (statusSelect && statusForm) {
        statusSelect.addEventListener('change', () => {
            window.__mythosMarkInternalNavigation?.();
            statusForm.submit();
        });
    }

    // 3. Favorite Toggle Button (progressive AJAX enhancement)
    const favBtn = document.getElementById('favorite-toggle-btn');
    if (favBtn) {
        favBtn.addEventListener('click', async (event) => {
            event.preventDefault();
            const url = favBtn.getAttribute('data-favorite-url');
            if (!url) return;

            favBtn.disabled = true;
            try {
                const response = await fetch(url, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'fetch',
                        'X-CSRF-Token': csrfToken,
                    },
                    credentials: 'same-origin',
                });
                const data = await response.json().catch(() => ({}));
                if (response.ok && data.ok) {
                    const isFav = Boolean(data.is_favorite);
                    favBtn.setAttribute('aria-pressed', isFav ? 'true' : 'false');
                    favBtn.classList.toggle('btn-primary', isFav);
                    favBtn.classList.toggle('btn-outline', !isFav);
                    const icon = favBtn.querySelector('[data-fav-icon]');
                    const label = favBtn.querySelector('[data-fav-label]');
                    if (icon) icon.textContent = isFav ? '★' : '☆';
                    if (label) label.textContent = isFav ? 'Favorited' : 'Favorite';
                }
            } catch {
                // Non-fatal network error; allow user to retry without unhandled rejection
            } finally {
                favBtn.disabled = false;
            }
        });
    }

    // 3b. Play Store-style Interactive 5-Star Rating Slider (Book Detail & Edit Book)
    const RATING_LABELS = {
        1: '1 / 5 · Didn’t like it',
        2: '2 / 5 · It was okay',
        3: '3 / 5 · Liked it',
        4: '4 / 5 · Really liked it',
        5: '5 / 5 · Masterpiece',
    };

    document.querySelectorAll('[data-star-slider]').forEach((widget) => {
        const track = widget.querySelector('[data-star-track]');
        const stars = Array.from(widget.querySelectorAll('[data-star-value]'));
        const input = widget.querySelector('[data-rating-input]');
        const caption = widget.querySelector('[data-rating-caption]');
        const clearBtn = widget.querySelector('[data-rating-clear]');
        const statusEl = widget.querySelector('[data-rating-status]');
        const saveUrl = widget.getAttribute('data-rating-url') || '';
        const emptyLabel = widget.getAttribute('data-empty-label') || 'Slide or tap to rate';

        if (!track || stars.length === 0) return;

        let committedValue = Math.max(0, Math.min(5, Number(widget.getAttribute('data-rating-value') || '0') || 0));
        let previewValue = committedValue;
        let isDragging = false;
        let activePointerId = null;
        let requestSeq = 0;
        let statusTimer = null;

        function hapticTick() {
            try {
                if (typeof navigator !== 'undefined' && typeof navigator.vibrate === 'function') {
                    navigator.vibrate(8);
                }
            } catch {
                // Ignore vibration errors on unsupported browsers
            }
        }

        function labelFor(val) {
            return val >= 1 && val <= 5 ? RATING_LABELS[val] : emptyLabel;
        }

        function renderStars(displayVal, activeStar = 0, isPreview = false) {
            stars.forEach((starEl) => {
                const idx = Number(starEl.getAttribute('data-star-value') || '0');
                starEl.classList.toggle('is-filled', idx <= displayVal);
                starEl.classList.toggle('is-active-star', activeStar > 0 && idx === activeStar);
            });
            widget.classList.toggle('is-previewing', isPreview);
            if (caption) {
                caption.textContent = labelFor(displayVal);
                caption.classList.toggle('is-rated', displayVal > 0);
            }
            if (clearBtn) {
                clearBtn.hidden = committedValue === 0 && !isDragging;
            }
        }

        function triggerCommitPop(val) {
            stars.forEach((starEl) => {
                const idx = Number(starEl.getAttribute('data-star-value') || '0');
                starEl.classList.remove('is-popping');
                if (val > 0 && idx <= val) {
                    // Force reflow so rapid consecutive commits replay cleanly
                    void starEl.offsetWidth;
                    starEl.classList.add('is-popping');
                }
            });
        }

        function syncAttributes(val) {
            widget.setAttribute('data-rating-value', String(val));
            if (input) {
                input.value = val > 0 ? String(val) : '';
            }
            track.setAttribute('aria-valuenow', String(val));
            track.setAttribute('aria-valuetext', val > 0 ? val + ' out of 5 stars' : 'Unrated');
            if (clearBtn) {
                clearBtn.hidden = val === 0;
            }
        }

        function setStatus(text, isError = false) {
            if (!statusEl) return;
            if (statusTimer) {
                window.clearTimeout(statusTimer);
                statusTimer = null;
            }
            statusEl.textContent = text;
            statusEl.classList.toggle('is-error', isError);
            statusEl.classList.toggle('is-visible', Boolean(text));
            if (text && !isError) {
                statusTimer = window.setTimeout(() => {
                    statusEl.classList.remove('is-visible');
                }, 1800);
            }
        }

        function valueFromClientX(clientX, allowZero) {
            const rect = track.getBoundingClientRect();
            if (rect.width <= 0) return committedValue;
            const relX = clientX - rect.left;
            if (allowZero && relX < 4) {
                return 0;
            }
            const ratio = Math.max(0, Math.min(1, relX / rect.width));
            return Math.max(1, Math.min(5, Math.ceil(ratio * 5)));
        }

        async function commitRating(nextVal) {
            const normalized = Math.max(0, Math.min(5, Math.round(nextVal)));
            const previousVal = committedValue;
            committedValue = normalized;
            previewValue = normalized;

            syncAttributes(normalized);
            renderStars(normalized, 0, false);
            if (normalized > 0) {
                triggerCommitPop(normalized);
            }

            if (!saveUrl || normalized === previousVal) {
                return;
            }

            const seq = ++requestSeq;
            setStatus('Saving…', false);

            try {
                const response = await fetch(saveUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-Requested-With': 'fetch',
                        'X-CSRF-Token': csrfToken,
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({ personal_rating: normalized > 0 ? normalized : null }),
                });
                const data = await response.json().catch(() => ({}));
                if (seq !== requestSeq) return;

                if (response.ok && data.ok) {
                    const serverVal = data.personal_rating ? Number(data.personal_rating) : 0;
                    committedValue = serverVal;
                    previewValue = serverVal;
                    syncAttributes(serverVal);
                    renderStars(serverVal, 0, false);
                    setStatus(serverVal > 0 ? 'Saved' : 'Cleared', false);
                } else {
                    throw new Error(data.error || 'Could not save rating.');
                }
            } catch {
                if (seq !== requestSeq) return;
                committedValue = previousVal;
                previewValue = previousVal;
                syncAttributes(previousVal);
                renderStars(previousVal, 0, false);
                setStatus('Could not save', true);
            }
        }

        track.addEventListener('pointerdown', (event) => {
            if (event.pointerType === 'mouse' && event.button !== 0) return;
            event.preventDefault();
            isDragging = true;
            activePointerId = event.pointerId;
            widget.classList.add('is-sliding');
            try {
                track.setPointerCapture(event.pointerId);
            } catch {
                // Ignore if capture is unsupported
            }

            const val = valueFromClientX(event.clientX, false);
            if (val !== previewValue) {
                hapticTick();
            }
            previewValue = val;
            renderStars(val, val, true);
        });

        track.addEventListener('pointermove', (event) => {
            if (isDragging && event.pointerId === activePointerId) {
                const val = valueFromClientX(event.clientX, true);
                if (val !== previewValue) {
                    previewValue = val;
                    hapticTick();
                }
                renderStars(val, val, true);
            } else if (!isDragging && event.pointerType === 'mouse') {
                const val = valueFromClientX(event.clientX, false);
                renderStars(val, val, true);
            }
        });

        function finishSlide(event) {
            if (!isDragging || event.pointerId !== activePointerId) return;
            isDragging = false;
            activePointerId = null;
            widget.classList.remove('is-sliding');
            try {
                if (track.hasPointerCapture(event.pointerId)) {
                    track.releasePointerCapture(event.pointerId);
                }
            } catch {
                // Ignore
            }
            commitRating(previewValue);
        }

        track.addEventListener('pointerup', finishSlide);

        track.addEventListener('pointercancel', (event) => {
            if (!isDragging || event.pointerId !== activePointerId) return;
            isDragging = false;
            activePointerId = null;
            widget.classList.remove('is-sliding');
            previewValue = committedValue;
            renderStars(committedValue, 0, false);
        });

        track.addEventListener('pointerleave', () => {
            if (!isDragging) {
                previewValue = committedValue;
                renderStars(committedValue, 0, false);
            }
        });

        track.addEventListener('keydown', (event) => {
            let next = null;
            if (event.key === 'ArrowRight' || event.key === 'ArrowUp') {
                next = Math.min(5, committedValue + 1);
            } else if (event.key === 'ArrowLeft' || event.key === 'ArrowDown') {
                next = Math.max(0, committedValue - 1);
            } else if (event.key === 'Home' || event.key === '0' || event.key === 'Backspace' || event.key === 'Delete') {
                next = 0;
            } else if (event.key === 'End') {
                next = 5;
            } else if (/^[1-5]$/.test(event.key)) {
                next = Number(event.key);
            }

            if (next !== null) {
                event.preventDefault();
                commitRating(next);
            }
        });

        if (clearBtn) {
            clearBtn.addEventListener('click', (event) => {
                event.preventDefault();
                commitRating(0);
            });
        }

        if (widget.tagName === 'FORM') {
            widget.addEventListener('submit', (event) => {
                event.preventDefault();
            });
        }
    });

    // 4. Custom Cover Image Live Preview on Edit Book page (with mobile picker lock guard)
    const coverInput = document.getElementById('field-cover-image');
    const coverImg = document.getElementById('cover-preview-img');
    const coverPlaceholder = document.getElementById('cover-preview-placeholder');

    if (coverInput) {
        const markOpen = () => {
            if (typeof window.__mythosMarkFilePickerOpen === 'function') {
                window.__mythosMarkFilePickerOpen();
            } else {
                window.__mythosFilePickerOpen = true;
            }
        };
        const markClosed = () => {
            if (typeof window.__mythosMarkFilePickerClosed === 'function') {
                window.__mythosMarkFilePickerClosed();
            } else {
                window.setTimeout(() => {
                    window.__mythosFilePickerOpen = false;
                }, 350);
            }
        };

        coverInput.addEventListener('click', markOpen);
        coverInput.addEventListener('cancel', markClosed);
        window.addEventListener('focus', () => {
            if (window.__mythosFilePickerOpen === true) {
                markClosed();
            }
        });

        let activeCoverObjectUrl = null;
        window.addEventListener('pagehide', () => {
            if (activeCoverObjectUrl) {
                URL.revokeObjectURL(activeCoverObjectUrl);
                activeCoverObjectUrl = null;
            }
        });

        coverInput.addEventListener('change', () => {
            markClosed();
            const file = coverInput.files && coverInput.files[0];
            if (!file || !coverImg) return;
            if (activeCoverObjectUrl) {
                URL.revokeObjectURL(activeCoverObjectUrl);
            }
            activeCoverObjectUrl = URL.createObjectURL(file);
            coverImg.src = activeCoverObjectUrl;
            coverImg.hidden = false;
            if (coverPlaceholder) {
                coverPlaceholder.hidden = true;
            }
            const remoteCoverInput = document.getElementById('field-remote-cover-url');
            const remoteCoverBadge = document.getElementById('remote-cover-badge');
            if (remoteCoverInput) remoteCoverInput.value = '';
            if (remoteCoverBadge) remoteCoverBadge.hidden = true;
        });
    }

    // 5. Online Metadata & Cover Lookup on Edit Book page (Open Library & Google Books)
    const lookupStudio = document.getElementById('metadata-lookup-studio');
    if (lookupStudio) {
        const queryInput = document.getElementById('metadata-lookup-query');
        const providerSelect = document.getElementById('metadata-lookup-provider');
        const searchBtn = document.getElementById('metadata-lookup-btn');
        const statusEl = document.getElementById('metadata-lookup-status');
        const resultsEl = document.getElementById('metadata-lookup-results');
        const remoteCoverInput = document.getElementById('field-remote-cover-url');
        const remoteCoverBadge = document.getElementById('remote-cover-badge');
        const clearRemoteCoverBtn = document.getElementById('clear-remote-cover-btn');
        const originalCoverSrc = coverImg ? coverImg.getAttribute('src') || '' : '';
        const originalCoverHidden = coverImg ? coverImg.hidden : true;

        function setLookupStatus(text, isError = false) {
            if (!statusEl) return;
            statusEl.textContent = text;
            statusEl.hidden = !text;
            statusEl.classList.toggle('is-error', isError);
        }

        function setFieldValue(id, value, onlyIfEmpty) {
            const el = document.getElementById(id);
            if (!el || !value) return;
            if (onlyIfEmpty && el.value.trim() !== '') return;
            el.value = value;
        }

        function applyCandidate(item, onlyMissing) {
            setFieldValue('field-title', item.title || '', onlyMissing);
            setFieldValue('field-subtitle', item.subtitle || '', onlyMissing);
            if (Array.isArray(item.authors) && item.authors.length > 0) {
                setFieldValue('field-authors', item.authors.join(', '), onlyMissing);
            }
            setFieldValue('field-publisher', item.publisher || '', onlyMissing);
            setFieldValue('field-pubdate', item.publication_date || '', onlyMissing);
            setFieldValue('field-language', item.language || '', onlyMissing);
            setFieldValue('field-isbn', item.isbn || '', onlyMissing);
            if (Array.isArray(item.genres) && item.genres.length > 0) {
                setFieldValue('field-genres', item.genres.join(', '), onlyMissing);
            }
            setFieldValue('field-description', item.description || '', onlyMissing);

            const hasExistingCover = !originalCoverHidden && originalCoverSrc !== '';
            if (item.cover_url && item.cover_preview_url && (!onlyMissing || !hasExistingCover)) {
                if (remoteCoverInput) remoteCoverInput.value = item.cover_url;
                if (coverImg) {
                    coverImg.src = item.cover_preview_url;
                    coverImg.hidden = false;
                }
                if (coverPlaceholder) coverPlaceholder.hidden = true;
                if (remoteCoverBadge) remoteCoverBadge.hidden = false;
                const removeCoverCheckbox = document.querySelector('input[name="remove_cover"]');
                if (removeCoverCheckbox) removeCoverCheckbox.checked = false;
            }

            setLookupStatus(
                (onlyMissing ? 'Filled missing fields' : 'Applied metadata')
                + ' from "' + (item.title || 'match') + '" (' + (item.source || 'Online') + '). Review and click Save Changes.'
            );
        }

        if (clearRemoteCoverBtn) {
            clearRemoteCoverBtn.addEventListener('click', () => {
                if (remoteCoverInput) remoteCoverInput.value = '';
                if (remoteCoverBadge) remoteCoverBadge.hidden = true;
                if (coverImg) {
                    coverImg.src = originalCoverSrc;
                    coverImg.hidden = originalCoverHidden;
                }
                if (coverPlaceholder && originalCoverHidden) {
                    coverPlaceholder.hidden = false;
                }
            });
        }

        let metadataAbortCtrl = null;

        async function runMetadataSearch() {
            const q = queryInput ? queryInput.value.trim() : '';
            const provider = providerSelect ? providerSelect.value : 'all';
            if (q.length < 2) {
                setLookupStatus('Enter at least 2 characters (ISBN, title, or author).', true);
                return;
            }

            if (metadataAbortCtrl) {
                metadataAbortCtrl.abort();
            }
            const currentCtrl = typeof AbortController !== 'undefined' ? new AbortController() : null;
            metadataAbortCtrl = currentCtrl;
            const signal = currentCtrl ? currentCtrl.signal : undefined;

            if (searchBtn) searchBtn.disabled = true;
            setLookupStatus('Searching Open Library & Google Books…');
            if (resultsEl) {
                resultsEl.replaceChildren();
                resultsEl.hidden = true;
            }

            try {
                const url = '/api/metadata/search?q=' + encodeURIComponent(q) + '&provider=' + encodeURIComponent(provider);
                const response = await fetch(url, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'fetch' },
                    credentials: 'same-origin',
                    signal,
                });
                const data = await response.json().catch(() => ({}));
                if (!response.ok) {
                    throw new Error(data.error || 'Metadata lookup failed (HTTP ' + response.status + ').');
                }

                const items = Array.isArray(data.results) ? data.results : [];
                if (items.length === 0) {
                    const warn = Array.isArray(data.warnings) && data.warnings.length > 0
                        ? ' (' + data.warnings.join('; ') + ')'
                        : '';
                    setLookupStatus('No matches found. Try searching with just the title or ISBN.' + warn);
                    return;
                }

                setLookupStatus('Found ' + items.length + ' match' + (items.length === 1 ? '' : 'es') + '. Choose one to fill this form:');

                if (resultsEl) {
                    for (const item of items) {
                        const card = document.createElement('article');
                        card.className = 'metadata-result-card';

                        const thumbWrap = document.createElement('div');
                        thumbWrap.className = 'metadata-result-thumb';
                        if (item.cover_preview_url) {
                            const img = document.createElement('img');
                            img.src = item.cover_preview_url;
                            img.alt = '';
                            img.loading = 'lazy';
                            img.addEventListener('error', () => {
                                img.remove();
                            });
                            thumbWrap.appendChild(img);
                        } else {
                            const fb = document.createElement('span');
                            fb.className = 'metadata-result-thumb-empty';
                            fb.textContent = (item.title || '?').slice(0, 1).toUpperCase();
                            thumbWrap.appendChild(fb);
                        }

                        const infoWrap = document.createElement('div');
                        infoWrap.className = 'metadata-result-info';

                        const titleEl = document.createElement('h3');
                        titleEl.className = 'metadata-result-title';
                        titleEl.textContent = item.title || 'Untitled';
                        infoWrap.appendChild(titleEl);

                        const metaParts = [];
                        if (Array.isArray(item.authors) && item.authors.length > 0) metaParts.push(item.authors.join(', '));
                        if (item.publisher) metaParts.push(item.publisher);
                        if (item.publication_date) metaParts.push(item.publication_date);
                        if (item.isbn) metaParts.push('ISBN ' + item.isbn);

                        if (metaParts.length > 0) {
                            const metaEl = document.createElement('p');
                            metaEl.className = 'metadata-result-meta';
                            metaEl.textContent = metaParts.join(' · ');
                            infoWrap.appendChild(metaEl);
                        }

                        if (item.description) {
                            const descEl = document.createElement('p');
                            descEl.className = 'metadata-result-desc';
                            descEl.textContent = item.description.slice(0, 180) + (item.description.length > 180 ? '…' : '');
                            infoWrap.appendChild(descEl);
                        }

                        const actionsRow = document.createElement('div');
                        actionsRow.className = 'metadata-result-actions';

                        const sourceBadge = document.createElement('span');
                        sourceBadge.className = 'format-badge';
                        sourceBadge.textContent = item.source || 'Online';

                        const fillMissingBtn = document.createElement('button');
                        fillMissingBtn.type = 'button';
                        fillMissingBtn.className = 'btn btn-outline btn-sm';
                        fillMissingBtn.textContent = 'Fill Missing';
                        fillMissingBtn.addEventListener('click', () => applyCandidate(item, true));

                        const applyAllBtn = document.createElement('button');
                        applyAllBtn.type = 'button';
                        applyAllBtn.className = 'btn btn-primary btn-sm';
                        applyAllBtn.textContent = 'Apply All';
                        applyAllBtn.addEventListener('click', () => applyCandidate(item, false));

                        actionsRow.append(sourceBadge, fillMissingBtn, applyAllBtn);
                        infoWrap.appendChild(actionsRow);

                        card.append(thumbWrap, infoWrap);
                        resultsEl.appendChild(card);
                    }
                    resultsEl.hidden = false;
                }
            } catch (err) {
                if (err && err.name === 'AbortError') return;
                setLookupStatus(err instanceof Error ? err.message : 'Lookup failed.', true);
            } finally {
                if (searchBtn && metadataAbortCtrl === currentCtrl) {
                    searchBtn.disabled = false;
                }
            }
        }

        searchBtn?.addEventListener('click', runMetadataSearch);
        queryInput?.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') {
                event.preventDefault();
                runMetadataSearch();
            }
        });
    }

    // 6. Opt-In Offline Book Pinning on Book Detail page (IndexedDB)
    const pinBtn = document.getElementById('offline-pin-btn');
    const pinStatus = document.getElementById('offline-pin-status');
    if (pinBtn && window.MythosOffline && window.MythosOffline.isSupported()) {
        const bookId = Number(pinBtn.getAttribute('data-book-id') || '0');
        const fileId = Number(pinBtn.getAttribute('data-file-id') || '0');
        const title = pinBtn.getAttribute('data-book-title') || 'Book';
        const format = pinBtn.getAttribute('data-book-format') || '';
        const filename = pinBtn.getAttribute('data-book-filename') || 'book';
        const labelEl = pinBtn.querySelector('[data-offline-label]');

        let pinned = false;
        let busy = false;

        function renderPinButton() {
            pinBtn.hidden = false;
            pinBtn.setAttribute('aria-pressed', pinned ? 'true' : 'false');
            pinBtn.classList.toggle('is-pinned', pinned);
            if (labelEl) {
                labelEl.textContent = pinned ? 'Pinned Offline ✓ (Remove)' : 'Pin Offline';
            }
        }

        function setPinStatus(text, isError = false) {
            if (!pinStatus) return;
            pinStatus.textContent = text;
            pinStatus.hidden = !text;
            pinStatus.classList.toggle('is-error', isError);
        }

        window.MythosOffline.isPinned(bookId, fileId).then((res) => {
            pinned = Boolean(res);
            renderPinButton();
            if (pinned) {
                setPinStatus('Saved in this browser for instant & offline reading.');
            }
        });

        pinBtn.addEventListener('click', async () => {
            if (busy || bookId <= 0 || fileId <= 0) return;
            busy = true;
            pinBtn.disabled = true;

            try {
                if (pinned) {
                    await window.MythosOffline.unpinBook(bookId, fileId);
                    pinned = false;
                    renderPinButton();
                    setPinStatus('Removed from offline storage on this device.');
                } else {
                    if (labelEl) labelEl.textContent = 'Downloading… 0%';
                    setPinStatus('Caching book privately in this browser…');
                    await window.MythosOffline.pinBook({
                        bookId,
                        fileId,
                        title,
                        format,
                        filename,
                        onProgress: (pct) => {
                            if (labelEl) labelEl.textContent = 'Downloading… ' + pct + '%';
                        },
                    });
                    pinned = true;
                    renderPinButton();
                    setPinStatus('Pinned offline! Opens instantly and works if your connection drops.');
                }
            } catch (err) {
                renderPinButton();
                setPinStatus(err instanceof Error ? err.message : 'Offline cache failed.', true);
            } finally {
                busy = false;
                pinBtn.disabled = false;
            }
        });
    }
})();
