/* Mythos Library — Bookshelf search, filter panel, clean URLs & instant quick search (Phase 4) */
(() => {
    const form = document.getElementById('library-filter-form');
    const searchInput = document.getElementById('shelf-search-input');
    const filterToggle = document.getElementById('filter-panel-toggle');
    const filterPanel = document.getElementById('library-filter-panel');
    const quickMenu = document.getElementById('quick-search-menu');
    const quickWrap = document.getElementById('quick-search-wrap');

    function submitCleanForm() {
        if (!form) return;
        const data = new FormData(form);
        const params = new URLSearchParams();
        for (const [key, value] of data.entries()) {
            const str = String(value).trim();
            if (str === '') continue;
            if (key === 'sort' && str === 'date_added_desc') continue;
            params.append(key, str);
        }
        const qs = params.toString();
        const target = '/library' + (qs !== '' ? '?' + qs : '');
        window.__mythosMarkInternalNavigation?.();
        window.location.assign(target);
    }

    if (form) {
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            closeQuickMenu();
            submitCleanForm();
        });

        form.querySelectorAll('[data-auto-submit]').forEach((el) => {
            el.addEventListener('change', () => {
                submitCleanForm();
            });
        });
    }

    // Expandable multi-facet filter panel
    if (filterToggle && filterPanel) {
        filterToggle.addEventListener('click', () => {
            const willOpen = filterPanel.hidden;
            filterPanel.hidden = !willOpen;
            filterToggle.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
            filterToggle.classList.toggle('is-open', willOpen);
        });
    }

    // Keyboard shortcut "/" focuses search input
    document.addEventListener('keydown', (event) => {
        if (event.key !== '/' || event.ctrlKey || event.metaKey || event.altKey) return;
        const tag = (document.activeElement?.tagName || '').toLowerCase();
        if (tag === 'input' || tag === 'textarea' || tag === 'select' || document.activeElement?.isContentEditable) {
            return;
        }
        if (searchInput) {
            event.preventDefault();
            searchInput.focus();
            searchInput.select();
        }
    });

    // ---- Instant Quick Search Popover (/api/search) -------------------------
    let debounceTimer = null;
    let activeAbort = null;

    function closeQuickMenu() {
        if (!quickMenu) return;
        quickMenu.hidden = true;
        quickMenu.replaceChildren();
        searchInput?.setAttribute('aria-expanded', 'false');
    }

    function buildSection(title, items, renderItem) {
        if (!Array.isArray(items) || items.length === 0) return null;
        const sec = document.createElement('div');
        sec.className = 'quick-search-section';

        const heading = document.createElement('div');
        heading.className = 'quick-search-heading';
        heading.textContent = title;
        sec.appendChild(heading);

        for (const item of items) {
            sec.appendChild(renderItem(item));
        }
        return sec;
    }

    function renderQuickResults(query, results) {
        if (!quickMenu) return;
        quickMenu.replaceChildren();

        const sections = [
            buildSection('Books', results.books, (book) => {
                const a = document.createElement('a');
                a.href = book.url;
                a.className = 'quick-search-item';
                a.setAttribute('role', 'option');

                const title = document.createElement('span');
                title.className = 'quick-search-item-title';
                title.textContent = book.title;
                a.appendChild(title);

                if (book.series_name) {
                    const sub = document.createElement('span');
                    sub.className = 'quick-search-item-sub';
                    sub.textContent = book.series_name;
                    a.appendChild(sub);
                }
                return a;
            }),
            buildSection('Authors', results.authors, (item) => {
                const a = document.createElement('a');
                a.href = item.url;
                a.className = 'quick-search-item';
                a.setAttribute('role', 'option');
                const label = document.createElement('span');
                label.className = 'quick-search-item-title';
                label.textContent = item.name;
                a.appendChild(label);
                return a;
            }),
            buildSection('Series', results.series, (item) => {
                const a = document.createElement('a');
                a.href = item.url;
                a.className = 'quick-search-item';
                a.setAttribute('role', 'option');
                const label = document.createElement('span');
                label.className = 'quick-search-item-title';
                label.textContent = item.name;
                a.appendChild(label);
                return a;
            }),
            buildSection('Collections', results.collections, (item) => {
                const a = document.createElement('a');
                a.href = item.url;
                a.className = 'quick-search-item';
                a.setAttribute('role', 'option');
                const label = document.createElement('span');
                label.className = 'quick-search-item-title';
                label.textContent = item.name;
                a.appendChild(label);
                return a;
            }),
            buildSection('Genres', results.genres, (item) => {
                const a = document.createElement('a');
                a.href = item.url;
                a.className = 'quick-search-item';
                a.setAttribute('role', 'option');
                const label = document.createElement('span');
                label.className = 'quick-search-item-title';
                label.textContent = item.name;
                a.appendChild(label);
                return a;
            }),
            buildSection('Tags', results.tags, (item) => {
                const a = document.createElement('a');
                a.href = item.url;
                a.className = 'quick-search-item';
                a.setAttribute('role', 'option');
                const label = document.createElement('span');
                label.className = 'quick-search-item-title';
                label.textContent = '#' + item.name;
                a.appendChild(label);
                return a;
            }),
        ].filter(Boolean);

        if (sections.length === 0) {
            const empty = document.createElement('div');
            empty.className = 'quick-search-empty';
            empty.textContent = 'No quick matches — press Enter to search full descriptions.';
            quickMenu.appendChild(empty);
        } else {
            for (const sec of sections) {
                quickMenu.appendChild(sec);
            }
            const footer = document.createElement('button');
            footer.type = 'button';
            footer.className = 'quick-search-footer';
            footer.textContent = `Search all books for "${query}" →`;
            footer.addEventListener('click', () => {
                closeQuickMenu();
                submitCleanForm();
            });
            quickMenu.appendChild(footer);
        }

        quickMenu.hidden = false;
        searchInput?.setAttribute('aria-expanded', 'true');
    }

    if (searchInput && quickMenu) {
        searchInput.addEventListener('input', () => {
            const q = searchInput.value.trim();
            if (debounceTimer) window.clearTimeout(debounceTimer);
            if (activeAbort) activeAbort.abort();

            if (q.length < 2) {
                closeQuickMenu();
                return;
            }

            debounceTimer = window.setTimeout(async () => {
                activeAbort = new AbortController();
                try {
                    const res = await fetch('/api/search?q=' + encodeURIComponent(q), {
                        headers: { 'Accept': 'application/json', 'X-Requested-With': 'fetch' },
                        credentials: 'same-origin',
                        signal: activeAbort.signal,
                    });
                    if (!res.ok) return;
                    const data = await res.json();
                    if (searchInput.value.trim() !== q) return;
                    renderQuickResults(q, data.results || {});
                } catch {
                    // Ignore aborted / offline requests
                }
            }, 180);
        });

        searchInput.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                closeQuickMenu();
            }
        });

        document.addEventListener('click', (event) => {
            if (quickWrap && !quickWrap.contains(event.target)) {
                closeQuickMenu();
            }
        });
    }

    // ---- Save Active Filters as Smart Shelf Dialog -------------------------
    const openSmartBtn = document.getElementById('open-save-smart-shelf');
    const closeSmartBtn = document.getElementById('close-save-smart-shelf');
    const smartDialog = document.getElementById('save-smart-shelf-dialog');
    if (openSmartBtn && smartDialog) {
        openSmartBtn.addEventListener('click', () => {
            if (typeof smartDialog.showModal === 'function') smartDialog.showModal();
            else smartDialog.setAttribute('open', '');
            document.getElementById('save-smart-name')?.focus();
        });
        closeSmartBtn?.addEventListener('click', () => {
            if (typeof smartDialog.close === 'function') smartDialog.close();
            else smartDialog.removeAttribute('open');
        });
        smartDialog.addEventListener('click', (event) => {
            if (event.target === smartDialog && typeof smartDialog.close === 'function') smartDialog.close();
        });
    }

    // ---- Bulk Selection & Batch Action Bar ---------------------------------
    const bulkToggleBtn = document.getElementById('bulk-mode-toggle');
    const bulkBar = document.getElementById('bulk-action-bar');
    const bulkForm = document.getElementById('bulk-action-form');
    const bulkHiddenIds = document.getElementById('bulk-hidden-ids');
    const bulkCountEl = document.getElementById('bulk-selected-count');
    const bulkSelectAllBtn = document.getElementById('bulk-select-all-btn');
    const bulkClearBtn = document.getElementById('bulk-clear-btn');
    const bulkActionSelect = document.getElementById('bulk-action-select');
    const bulkApplyBtn = document.getElementById('bulk-apply-btn');
    const bulkTableSelectAll = document.getElementById('bulk-select-all-table');
    const bulkDeleteDialog = document.getElementById('bulk-delete-dialog');
    const bulkDeleteCount = document.getElementById('bulk-delete-count');
    const bulkDeleteConfirm = document.getElementById('bulk-delete-confirm');
    const bulkDeleteCancel = document.getElementById('bulk-delete-cancel');

    if (bulkToggleBtn && bulkBar && bulkForm) {
        let bulkMode = false;
        let confirmedBulkDelete = false;
        const checkboxes = Array.from(document.querySelectorAll('.bulk-book-checkbox'));
        const bookItems = Array.from(document.querySelectorAll('[data-book-item]'));

        function selectedIds() {
            return checkboxes.filter((cb) => cb.checked).map((cb) => cb.value);
        }

        function syncBulkParamFields() {
            const action = bulkActionSelect ? bulkActionSelect.value : '';
            document.querySelectorAll('.bulk-param').forEach((el) => {
                el.hidden = true;
            });
            if (action === 'status') {
                const el = document.getElementById('bulk-param-status');
                if (el) el.hidden = false;
            } else if (action === 'collection_add' || action === 'collection_remove') {
                const el = document.getElementById('bulk-param-collection');
                if (el) el.hidden = false;
            } else if (action === 'series_set') {
                const el = document.getElementById('bulk-param-series');
                if (el) el.hidden = false;
            } else if (action === 'tag_add') {
                const el = document.getElementById('bulk-param-tags');
                if (el) el.hidden = false;
            } else if (action === 'genre_add') {
                const el = document.getElementById('bulk-param-genres');
                if (el) el.hidden = false;
            }
            updateBulkUi();
        }

        function updateBulkUi() {
            const ids = selectedIds();
            if (bulkCountEl) bulkCountEl.textContent = ids.length + ' selected';
            if (bulkHiddenIds) {
                bulkHiddenIds.replaceChildren();
                for (const id of ids) {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = 'book_ids[]';
                    input.value = id;
                    bulkHiddenIds.appendChild(input);
                }
            }
            if (bulkApplyBtn) {
                const action = bulkActionSelect ? bulkActionSelect.value : '';
                bulkApplyBtn.disabled = ids.length === 0 || action === '';
                bulkApplyBtn.classList.toggle('btn-danger', action === 'delete');
                bulkApplyBtn.classList.toggle('btn-primary', action !== 'delete');
            }
            if (bulkTableSelectAll) {
                bulkTableSelectAll.checked = checkboxes.length > 0 && ids.length === checkboxes.length;
            }
            for (const item of bookItems) {
                const cb = item.querySelector('.bulk-book-checkbox');
                item.classList.toggle('is-bulk-selected', Boolean(cb && cb.checked));
            }
        }

        function setBulkMode(enabled) {
            bulkMode = enabled;
            document.body.classList.toggle('is-bulk-mode', enabled);
            bulkToggleBtn.setAttribute('aria-pressed', enabled ? 'true' : 'false');
            bulkToggleBtn.classList.toggle('btn-primary', enabled);
            bulkToggleBtn.classList.toggle('btn-outline', !enabled);
            bulkBar.hidden = !enabled;

            document.querySelectorAll('.book-select-overlay, .bulk-col').forEach((el) => {
                el.hidden = !enabled;
            });

            if (!enabled) {
                checkboxes.forEach((cb) => { cb.checked = false; });
                if (bulkActionSelect) bulkActionSelect.value = '';
                syncBulkParamFields();
            } else {
                updateBulkUi();
            }
        }

        bulkToggleBtn.addEventListener('click', () => setBulkMode(!bulkMode));

        checkboxes.forEach((cb) => {
            cb.addEventListener('change', updateBulkUi);
        });

        // In bulk mode, clicking anywhere on a book card toggles its selection
        bookItems.forEach((item) => {
            const link = item.querySelector('.book-card-link');
            if (!link) return;
            link.addEventListener('click', (event) => {
                if (!bulkMode) return;
                event.preventDefault();
                const cb = item.querySelector('.bulk-book-checkbox');
                if (cb) {
                    cb.checked = !cb.checked;
                    updateBulkUi();
                }
            });
        });

        bulkSelectAllBtn?.addEventListener('click', () => {
            checkboxes.forEach((cb) => { cb.checked = true; });
            updateBulkUi();
        });

        bulkClearBtn?.addEventListener('click', () => {
            checkboxes.forEach((cb) => { cb.checked = false; });
            updateBulkUi();
        });

        bulkTableSelectAll?.addEventListener('change', () => {
            const checked = bulkTableSelectAll.checked;
            checkboxes.forEach((cb) => { cb.checked = checked; });
            updateBulkUi();
        });

        bulkActionSelect?.addEventListener('change', syncBulkParamFields);

        bulkForm.addEventListener('submit', (event) => {
            const ids = selectedIds();
            const action = bulkActionSelect ? bulkActionSelect.value : '';
            if (ids.length === 0 || action === '') {
                event.preventDefault();
                return;
            }
            if (action === 'delete' && !confirmedBulkDelete && bulkDeleteDialog) {
                event.preventDefault();
                if (bulkDeleteCount) {
                    bulkDeleteCount.textContent = ids.length + ' book' + (ids.length === 1 ? '' : 's');
                }
                if (typeof bulkDeleteDialog.showModal === 'function') bulkDeleteDialog.showModal();
                else bulkDeleteDialog.setAttribute('open', '');
            }
        });

        bulkDeleteDialog?.addEventListener('click', (event) => {
            if (event.target === bulkDeleteDialog) {
                if (typeof bulkDeleteDialog.close === 'function') bulkDeleteDialog.close();
                else bulkDeleteDialog.removeAttribute('open');
            }
        });

        bulkDeleteCancel?.addEventListener('click', () => {
            if (typeof bulkDeleteDialog?.close === 'function') bulkDeleteDialog.close();
            else bulkDeleteDialog?.removeAttribute('open');
        });

        bulkDeleteConfirm?.addEventListener('click', () => {
            confirmedBulkDelete = true;
            if (typeof bulkDeleteDialog?.close === 'function') bulkDeleteDialog.close();
            window.__mythosMarkInternalNavigation?.();
            bulkForm.submit();
        });
    }

    // ---- Show "Offline" badges on books pinned in this browser's IndexedDB ---
    if (window.MythosOffline && window.MythosOffline.isSupported()) {
        window.MythosOffline.getPinnedBookIds().then((pinnedIds) => {
            if (!pinnedIds || pinnedIds.size === 0) return;
            document.querySelectorAll('[data-offline-badge]').forEach((badge) => {
                const bid = Number(badge.getAttribute('data-offline-badge') || '0');
                if (pinnedIds.has(bid)) {
                    badge.hidden = false;
                }
            });
        }).catch(() => {});
    }
})();
