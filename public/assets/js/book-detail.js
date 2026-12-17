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
            } finally {
                favBtn.disabled = false;
            }
        });
    }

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

        coverInput.addEventListener('change', () => {
            markClosed();
            const file = coverInput.files && coverInput.files[0];
            if (!file || !coverImg) return;
            const objectUrl = URL.createObjectURL(file);
            coverImg.src = objectUrl;
            coverImg.hidden = false;
            if (coverPlaceholder) {
                coverPlaceholder.hidden = true;
            }
        });
    }
})();
