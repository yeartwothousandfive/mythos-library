/* Mythos Library — Organization dialogs (Collections, Series, Authors, Genres, Tags) */
(() => {
    function openDialog(dialog) {
        if (!dialog) return;
        if (typeof dialog.showModal === 'function') {
            dialog.showModal();
        } else {
            dialog.setAttribute('open', '');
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

    // Wire generic [data-open-dialog="dialog-id"] triggers
    document.querySelectorAll('[data-open-dialog]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const id = btn.getAttribute('data-open-dialog');
            if (!id) return;
            const dlg = document.getElementById(id);
            openDialog(dlg);
            const firstInput = dlg?.querySelector('input[type="text"], textarea');
            firstInput?.focus();
        });
    });

    // Wire Edit Entity triggers
    const editDialog = document.getElementById('edit-entity-dialog');
    const editForm = document.getElementById('edit-entity-form');
    const editName = document.getElementById('edit-entity-name');
    const editDesc = document.getElementById('edit-entity-desc');
    const editSort = document.getElementById('edit-entity-sort');
    const editReturn = document.getElementById('edit-entity-return');

    if (editDialog && editForm) {
        document.querySelectorAll('[data-edit-entity]').forEach((btn) => {
            btn.addEventListener('click', () => {
                editForm.action = btn.getAttribute('data-action') || '';
                if (editName) editName.value = btn.getAttribute('data-name') || '';
                if (editDesc) editDesc.value = btn.getAttribute('data-description') || '';
                if (editSort) editSort.value = btn.getAttribute('data-sort-name') || '';
                if (editReturn) {
                    const ret = btn.getAttribute('data-return');
                    if (ret) editReturn.value = ret;
                }
                openDialog(editDialog);
                editName?.focus();
                editName?.select();
            });
        });
    }

    // Wire Delete Entity triggers
    const deleteDialog = document.getElementById('delete-entity-dialog');
    const deleteForm = document.getElementById('delete-entity-form');
    const deleteName = document.getElementById('delete-entity-name');
    const deleteNote = document.getElementById('delete-entity-note');

    if (deleteDialog && deleteForm) {
        document.querySelectorAll('[data-delete-entity]').forEach((btn) => {
            btn.addEventListener('click', () => {
                deleteForm.action = btn.getAttribute('data-action') || '';
                if (deleteName) deleteName.textContent = '"' + (btn.getAttribute('data-name') || 'this item') + '"';
                if (deleteNote && btn.getAttribute('data-note')) {
                    deleteNote.textContent = btn.getAttribute('data-note');
                }
                openDialog(deleteDialog);
            });
        });
    }

    // Wire close buttons & backdrop clicks on all dialogs on the page
    document.querySelectorAll('dialog.confirm-dialog').forEach((dlg) => {
        dlg.querySelectorAll('[data-dialog-close]').forEach((btn) => {
            btn.addEventListener('click', () => closeDialog(dlg));
        });
        dlg.addEventListener('click', (event) => {
            if (event.target === dlg) {
                closeDialog(dlg);
            }
        });
    });

    // Auto-submit sort selects on detail pages
    document.querySelectorAll('select[data-auto-submit]').forEach((sel) => {
        sel.addEventListener('change', () => {
            window.__mythosMarkInternalNavigation?.();
            sel.form?.submit();
        });
    });
})();
