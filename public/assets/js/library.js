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
})();
