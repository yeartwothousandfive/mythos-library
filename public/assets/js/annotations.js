/* Mythos Library — Phase 5 Notebook & Book Details Annotations UI */

(() => {
    'use strict';

    // Book Detail annotation tabs (Highlights / Notes / Bookmarks)
    const tabButtons = document.querySelectorAll('[data-book-ann-tab]');
    const tabPanels = document.querySelectorAll('[data-book-ann-panel]');
    if (tabButtons.length > 0 && tabPanels.length > 0) {
        tabButtons.forEach((btn) => {
            btn.addEventListener('click', () => {
                const target = btn.getAttribute('data-book-ann-tab');
                tabButtons.forEach((b) => {
                    const active = b.getAttribute('data-book-ann-tab') === target;
                    b.classList.toggle('is-active', active);
                    b.setAttribute('aria-selected', active ? 'true' : 'false');
                });
                tabPanels.forEach((p) => {
                    p.hidden = p.getAttribute('data-book-ann-panel') !== target;
                });
            });
        });
    }

    // Notebook book filter auto-submit
    const bookFilter = document.getElementById('notebook-book-filter');
    if (bookFilter && bookFilter.form) {
        bookFilter.addEventListener('change', () => {
            window.__mythosMarkInternalNavigation?.();
            bookFilter.form.submit();
        });
    }

    // Shared dialog wiring for editing highlights, notes & bookmarks
    function openDialog(dialog) {
        if (!dialog) return;
        if (typeof dialog.showModal === 'function') {
            dialog.showModal();
        } else {
            dialog.setAttribute('open', 'open');
        }
    }

    function closeDialog(dialog) {
        if (!dialog) return;
        if (typeof dialog.close === 'function') {
            dialog.close();
        } else {
            dialog.removeAttribute('open');
        }
    }

    ['edit-highlight-dialog', 'edit-note-dialog', 'edit-bookmark-dialog'].forEach((id) => {
        const dialog = document.getElementById(id);
        if (!dialog) return;
        dialog.querySelectorAll('[data-dialog-close]').forEach((btn) => {
            btn.addEventListener('click', () => closeDialog(dialog));
        });
        dialog.addEventListener('click', (event) => {
            if (event.target === dialog) closeDialog(dialog);
        });
    });

    // Edit highlight
    const hlDialog = document.getElementById('edit-highlight-dialog');
    const hlForm = document.getElementById('edit-highlight-form');
    const hlQuote = document.getElementById('edit-hl-quote');
    const hlColor = document.getElementById('edit-hl-color');
    const hlNote = document.getElementById('edit-hl-note');
    const hlReturn = document.getElementById('edit-hl-return');

    document.querySelectorAll('[data-edit-highlight]').forEach((btn) => {
        btn.addEventListener('click', () => {
            if (!hlDialog || !hlForm) return;
            const bookId = encodeURIComponent(btn.getAttribute('data-book-id') || '');
            const itemId = encodeURIComponent(btn.getAttribute('data-item-id') || '');
            hlForm.action = `/api/books/${bookId}/highlights/${itemId}/update`;
            if (hlQuote) hlQuote.textContent = btn.getAttribute('data-quote') || '';
            if (hlColor) hlColor.value = btn.getAttribute('data-color') || 'amber';
            if (hlNote) hlNote.value = btn.getAttribute('data-note') || '';
            if (hlReturn) hlReturn.value = btn.getAttribute('data-return-to') || '/annotations';
            openDialog(hlDialog);
        });
    });

    // Edit note
    const noteDialog = document.getElementById('edit-note-dialog');
    const noteForm = document.getElementById('edit-note-form');
    const noteHeading = document.getElementById('edit-note-heading');
    const noteBody = document.getElementById('edit-note-body');
    const noteReturn = document.getElementById('edit-note-return');

    document.querySelectorAll('[data-edit-note]').forEach((btn) => {
        btn.addEventListener('click', () => {
            if (!noteDialog || !noteForm) return;
            const bookId = encodeURIComponent(btn.getAttribute('data-book-id') || '');
            const itemId = encodeURIComponent(btn.getAttribute('data-item-id') || '');
            noteForm.action = `/api/books/${bookId}/notes/${itemId}/update`;
            if (noteHeading) noteHeading.value = btn.getAttribute('data-title') || '';
            if (noteBody) noteBody.value = btn.getAttribute('data-body') || '';
            if (noteReturn) noteReturn.value = btn.getAttribute('data-return-to') || '/annotations';
            openDialog(noteDialog);
        });
    });

    // Rename bookmark
    const bmDialog = document.getElementById('edit-bookmark-dialog');
    const bmForm = document.getElementById('edit-bookmark-form');
    const bmLabel = document.getElementById('edit-bm-label');
    const bmReturn = document.getElementById('edit-bm-return');

    document.querySelectorAll('[data-edit-bookmark]').forEach((btn) => {
        btn.addEventListener('click', () => {
            if (!bmDialog || !bmForm) return;
            const bookId = encodeURIComponent(btn.getAttribute('data-book-id') || '');
            const itemId = encodeURIComponent(btn.getAttribute('data-item-id') || '');
            bmForm.action = `/api/books/${bookId}/bookmarks/${itemId}/update`;
            if (bmLabel) bmLabel.value = btn.getAttribute('data-label') || '';
            if (bmReturn) bmReturn.value = btn.getAttribute('data-return-to') || '/annotations';
            openDialog(bmDialog);
            bmLabel?.focus();
        });
    });
})();
