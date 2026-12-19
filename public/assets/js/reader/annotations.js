/* Mythos Library — reader bookmarks, highlights, notes, selection bar & annotation editor. */

import {
    $,
    annotations,
    apiPost,
    clamp,
    formatShortDate,
    info,
    readerRef,
    showToast,
} from './dom.js';
import { closeSheet, openSheet, scheduleHideChrome } from './chrome.js';
import { currentLocationLabel, state } from './progress.js';

let activeSelection = null;
let editorContext = null;
let editorSelectedColor = 'amber';

/* ------------------------------------------------------------------ rendering & badges */

function updateAnnotationCounts() {
    const bmCount = annotations.bookmarks.length;
    const hlCount = annotations.highlights.length;
    const nCount = annotations.notes.length;
    const total = bmCount + hlCount + nCount;

    $('count-bookmarks').textContent = String(bmCount);
    $('count-highlights').textContent = String(hlCount);
    $('count-notes').textContent = String(nCount);

    const badge = $('annotations-badge');
    if (badge) {
        badge.hidden = total === 0;
        badge.textContent = total > 99 ? '99+' : String(total);
    }
}

export function updateNoteAnchorPreview() {
    const el = $('note-anchor-preview');
    if (el) {
        el.textContent = state.position ? `Anchored to: ${currentLocationLabel()}` : 'Book-level note';
    }
}

function isNearBookmark(bm) {
    const pos = bm?.position;
    if (!pos || !state.position) return false;
    if (typeof pos.page === 'number' && typeof state.position.page === 'number') {
        return pos.page === state.position.page;
    }
    if (typeof pos.index === 'number' && typeof state.position.index === 'number') {
        return pos.index === state.position.index;
    }
    if (typeof pos.paraIndex === 'number' && typeof state.position.paraIndex === 'number') {
        return Math.abs(pos.paraIndex - state.position.paraIndex) <= 1;
    }
    if (typeof pos.cfi === 'string' && typeof state.position.cfi === 'string' && pos.cfi === state.position.cfi) {
        return true;
    }
    if (typeof pos.fraction === 'number') {
        return Math.abs(pos.fraction - state.fraction) < 0.005;
    }
    return false;
}

export function syncQuickBookmarkIcon() {
    const btn = $('btn-bookmark');
    if (!btn) return;
    const active = annotations.bookmarks.some(isNearBookmark);
    btn.classList.toggle('is-bookmarked', active);
    btn.setAttribute('aria-pressed', active ? 'true' : 'false');
}

function makeEmptyNotice(text) {
    const p = document.createElement('p');
    p.className = 'ra-empty';
    p.textContent = text;
    return p;
}

export async function jumpTo(position) {
    if (!position || typeof readerRef.controller?.goToPosition !== 'function') return;
    closeSheet($('annotations-sheet'));
    closeSheet($('annotation-editor-sheet'));
    try {
        await readerRef.controller.goToPosition(position);
    } catch (error) {
        console.error(error);
    }
    scheduleHideChrome(1400);
}

function renderBookmarksList() {
    const container = $('list-bookmarks');
    container.replaceChildren();
    if (annotations.bookmarks.length === 0) {
        container.append(makeEmptyNotice('No bookmarks yet. Tap the bookmark icon in the top bar anytime to save your place.'));
        return;
    }
    for (const bm of annotations.bookmarks) {
        const card = document.createElement('div');
        card.className = 'ra-card';

        const main = document.createElement('button');
        main.type = 'button';
        main.className = 'ra-card-main';
        main.addEventListener('click', () => jumpTo(bm.position));

        const title = document.createElement('div');
        title.className = 'ra-card-title';
        title.textContent = bm.label;

        const meta = document.createElement('div');
        meta.className = 'ra-card-meta';
        meta.textContent = [bm.location_label !== bm.label ? bm.location_label : null, formatShortDate(bm.created_at)]
            .filter(Boolean)
            .join(' \u00b7 ');

        main.append(title, meta);

        const actions = document.createElement('div');
        actions.className = 'ra-card-actions';

        const editBtn = document.createElement('button');
        editBtn.type = 'button';
        editBtn.className = 'ra-mini-btn';
        editBtn.textContent = 'Rename';
        editBtn.addEventListener('click', () => openBookmarkEditor(bm));

        const delBtn = document.createElement('button');
        delBtn.type = 'button';
        delBtn.className = 'ra-mini-btn ra-mini-danger';
        delBtn.textContent = 'Remove';
        delBtn.addEventListener('click', () => deleteBookmark(bm.id));

        actions.append(editBtn, delBtn);
        card.append(main, actions);
        container.append(card);
    }
}

function renderHighlightsList() {
    const container = $('list-highlights');
    container.replaceChildren();
    if (annotations.highlights.length === 0) {
        container.append(makeEmptyNotice('No highlights yet. Select a passage on the page or tap "+ Quote" to save memorable lines.'));
        return;
    }
    for (const hl of annotations.highlights) {
        const card = document.createElement('div');
        card.className = `ra-card ra-hl-card ra-hl-${hl.color || 'amber'}`;

        const main = document.createElement('button');
        main.type = 'button';
        main.className = 'ra-card-main';
        main.addEventListener('click', () => {
            if (hl.position && !hl.position.manual) {
                jumpTo(hl.position);
            }
        });

        const quote = document.createElement('blockquote');
        quote.className = 'ra-card-quote';
        quote.textContent = hl.selected_text;
        main.append(quote);

        if (hl.note) {
            const noteEl = document.createElement('div');
            noteEl.className = 'ra-card-note';
            noteEl.textContent = hl.note;
            main.append(noteEl);
        }

        const meta = document.createElement('div');
        meta.className = 'ra-card-meta';
        meta.textContent = [hl.location_label, formatShortDate(hl.created_at)].filter(Boolean).join(' \u00b7 ');
        main.append(meta);

        const actions = document.createElement('div');
        actions.className = 'ra-card-actions';

        const editBtn = document.createElement('button');
        editBtn.type = 'button';
        editBtn.className = 'ra-mini-btn';
        editBtn.textContent = 'Edit';
        editBtn.addEventListener('click', () => openHighlightEditor(hl));

        const delBtn = document.createElement('button');
        delBtn.type = 'button';
        delBtn.className = 'ra-mini-btn ra-mini-danger';
        delBtn.textContent = 'Delete';
        delBtn.addEventListener('click', () => deleteHighlight(hl.id));

        actions.append(editBtn, delBtn);
        card.append(main, actions);
        container.append(card);
    }
}

function renderNotesList() {
    const container = $('list-notes');
    container.replaceChildren();
    if (annotations.notes.length === 0) {
        container.append(makeEmptyNotice('No notes yet. Capture chapter reflections or questions above.'));
        return;
    }
    for (const note of annotations.notes) {
        const card = document.createElement('div');
        card.className = 'ra-card';

        const main = document.createElement('button');
        main.type = 'button';
        main.className = 'ra-card-main';
        main.addEventListener('click', () => {
            if (note.position) jumpTo(note.position);
        });

        if (note.title) {
            const title = document.createElement('div');
            title.className = 'ra-card-title';
            title.textContent = note.title;
            main.append(title);
        }

        const body = document.createElement('div');
        body.className = 'ra-card-body';
        body.textContent = note.body;
        main.append(body);

        const meta = document.createElement('div');
        meta.className = 'ra-card-meta';
        meta.textContent = [note.location_label, formatShortDate(note.updated_at || note.created_at)].filter(Boolean).join(' \u00b7 ');
        main.append(meta);

        const actions = document.createElement('div');
        actions.className = 'ra-card-actions';

        const editBtn = document.createElement('button');
        editBtn.type = 'button';
        editBtn.className = 'ra-mini-btn';
        editBtn.textContent = 'Edit';
        editBtn.addEventListener('click', () => openNoteEditor(note));

        const delBtn = document.createElement('button');
        delBtn.type = 'button';
        delBtn.className = 'ra-mini-btn ra-mini-danger';
        delBtn.textContent = 'Delete';
        delBtn.addEventListener('click', () => deleteNote(note.id));

        actions.append(editBtn, delBtn);
        card.append(main, actions);
        container.append(card);
    }
}

export function renderAllAnnotations() {
    updateAnnotationCounts();
    renderBookmarksList();
    renderHighlightsList();
    renderNotesList();
    syncQuickBookmarkIcon();
    readerRef.controller?.setHighlights?.(annotations.highlights);
}

/* ------------------------------------------------------------------ selection action bar */

function isTouchSelectionLayout() {
    return (
        window.matchMedia?.('(pointer: coarse)').matches ||
        window.matchMedia?.('(hover: none)').matches ||
        (window.innerWidth || 360) <= 768
    );
}

export function hideSelectionBar() {
    const bar = $('selection-bar');
    if (bar) {
        bar.hidden = true;
        bar.classList.remove('is-docked', 'is-docked-bottom', 'is-docked-top');
    }
    activeSelection = null;
}

export function handleTextSelect(selection) {
    const bar = $('selection-bar');
    if (!bar) return;
    if (!selection || !selection.text) {
        hideSelectionBar();
        return;
    }
    activeSelection = selection;
    bar.hidden = false;

    const vw = window.innerWidth || 360;
    const vh = window.innerHeight || 640;
    const rect = selection.rect || { left: vw / 2, top: vh / 2, right: vw / 2, bottom: vh / 2, width: 0, height: 0 };

    // On phones/tablets, Android and iOS render an OS text-selection toolbar directly above/below
    // the highlighted words that cannot be covered by web z-index. Dock our highlight bar cleanly
    // at the opposite viewport edge (bottom by default, top when selection is in the lower third).
    if (isTouchSelectionLayout()) {
        bar.style.left = '';
        bar.style.top = '';
        const nearBottom = (rect.bottom || rect.top || 0) > vh * 0.65;
        bar.classList.add('is-docked');
        bar.classList.toggle('is-docked-top', nearBottom);
        bar.classList.toggle('is-docked-bottom', !nearBottom);
        return;
    }

    bar.classList.remove('is-docked', 'is-docked-bottom', 'is-docked-top');

    // Desktop: position floating popover nicely above or below the selected text within viewport bounds
    const barW = bar.offsetWidth || 280;
    const barH = bar.offsetHeight || 46;

    const centerX = rect.left + (rect.width || 0) / 2;
    const left = clamp(centerX - barW / 2, 12, Math.max(12, vw - barW - 12));
    let top = rect.top - barH - 12;
    if (top < 64) {
        top = Math.min(vh - barH - 72, (rect.bottom || rect.top) + 12);
    }
    top = clamp(top, 60, Math.max(60, vh - barH - 60));

    bar.style.left = `${Math.round(left)}px`;
    bar.style.top = `${Math.round(top)}px`;
}

function switchNotebookTab(tabName) {
    document.querySelectorAll('.ra-tab').forEach((tab) => {
        const active = tab.dataset.raTab === tabName;
        tab.classList.toggle('is-active', active);
        tab.setAttribute('aria-selected', active ? 'true' : 'false');
    });
    ['bookmarks', 'highlights', 'notes'].forEach((name) => {
        const panel = $(`ra-panel-${name}`);
        if (panel) panel.hidden = name !== tabName;
    });
}

/* ------------------------------------------------------------------ CRUD operations */

async function createBookmark(customLabel) {
    if (!state.position) return false;
    try {
        const loc = currentLocationLabel();
        const data = await apiPost(`/api/books/${info.bookId}/bookmarks`, {
            format: info.format,
            file_id: Number(info.fileId),
            label: customLabel || loc,
            location_label: loc,
            position: state.position,
        });
        if (data.bookmark) {
            annotations.bookmarks.unshift(data.bookmark);
            renderAllAnnotations();
            showToast(`Bookmarked: ${data.bookmark.label}`);
            return true;
        }
    } catch (error) {
        if (error?.message !== 'locked') showToast(error.message || 'Could not save bookmark');
    }
    return false;
}

async function deleteBookmark(id) {
    try {
        await apiPost(`/api/books/${info.bookId}/bookmarks/${id}/delete`, {});
        annotations.bookmarks = annotations.bookmarks.filter((b) => b.id !== id);
        renderAllAnnotations();
        showToast('Bookmark removed');
    } catch (error) {
        if (error?.message !== 'locked') showToast(error.message || 'Could not delete bookmark');
    }
}

async function createHighlight(text, color, note, position) {
    try {
        const data = await apiPost(`/api/books/${info.bookId}/highlights`, {
            format: info.format,
            file_id: Number(info.fileId),
            selected_text: text,
            color,
            note,
            location_label: currentLocationLabel(),
            position: position || state.position || { manual: true },
        });
        if (data.highlight) {
            annotations.highlights.unshift(data.highlight);
            renderAllAnnotations();
            showToast('Highlight saved');
            return true;
        }
    } catch (error) {
        if (error?.message !== 'locked') showToast(error.message || 'Could not save highlight');
    }
    return false;
}

async function deleteHighlight(id) {
    try {
        await apiPost(`/api/books/${info.bookId}/highlights/${id}/delete`, {});
        annotations.highlights = annotations.highlights.filter((h) => h.id !== id);
        renderAllAnnotations();
        showToast('Highlight deleted');
    } catch (error) {
        if (error?.message !== 'locked') showToast(error.message || 'Could not delete highlight');
    }
}

async function createNote(title, body) {
    try {
        const data = await apiPost(`/api/books/${info.bookId}/notes`, {
            format: info.format,
            file_id: Number(info.fileId),
            title: title || null,
            body,
            location_label: state.position ? currentLocationLabel() : null,
            position: state.position || null,
        });
        if (data.note) {
            annotations.notes.unshift(data.note);
            renderAllAnnotations();
            showToast('Note saved');
            return true;
        }
    } catch (error) {
        if (error?.message !== 'locked') showToast(error.message || 'Could not save note');
    }
    return false;
}

async function deleteNote(id) {
    try {
        await apiPost(`/api/books/${info.bookId}/notes/${id}/delete`, {});
        annotations.notes = annotations.notes.filter((n) => n.id !== id);
        renderAllAnnotations();
        showToast('Note deleted');
    } catch (error) {
        if (error?.message !== 'locked') showToast(error.message || 'Could not delete note');
    }
}

/* ------------------------------------------------------------------ annotation editor sheet */

function setEditorColor(color) {
    editorSelectedColor = color || 'amber';
    document.querySelectorAll('[data-editor-color]').forEach((btn) => {
        btn.setAttribute('aria-checked', btn.dataset.editorColor === editorSelectedColor ? 'true' : 'false');
    });
}

function openNewHighlightEditor(quoteText, position) {
    editorContext = { mode: 'create-highlight', quoteText, position };
    $('editor-sheet-title').textContent = quoteText ? 'Highlight with Note' : 'Save Highlighted Quote';
    $('editor-quote-preview').hidden = !quoteText;
    $('editor-quote-preview').textContent = quoteText;
    $('editor-quote-input-wrap').hidden = Boolean(quoteText);
    $('editor-quote-input').value = '';
    $('editor-colors-wrap').hidden = false;
    setEditorColor('amber');
    $('editor-title-wrap').hidden = true;
    $('editor-body-wrap').hidden = false;
    $('editor-body-label').textContent = 'Note (optional)';
    $('editor-body-input').value = '';
    $('editor-delete-btn').hidden = true;
    openSheet($('annotation-editor-sheet'));
    (quoteText ? $('editor-body-input') : $('editor-quote-input')).focus();
}

export function openHighlightEditor(hl) {
    editorContext = { mode: 'edit-highlight', item: hl };
    $('editor-sheet-title').textContent = 'Edit Highlight';
    $('editor-quote-preview').hidden = false;
    $('editor-quote-preview').textContent = hl.selected_text;
    $('editor-quote-input-wrap').hidden = true;
    $('editor-colors-wrap').hidden = false;
    setEditorColor(hl.color || 'amber');
    $('editor-title-wrap').hidden = true;
    $('editor-body-wrap').hidden = false;
    $('editor-body-label').textContent = 'Note (optional)';
    $('editor-body-input').value = hl.note || '';
    $('editor-delete-btn').hidden = false;
    openSheet($('annotation-editor-sheet'));
}

function openNoteEditor(note) {
    editorContext = { mode: 'edit-note', item: note };
    $('editor-sheet-title').textContent = 'Edit Note';
    $('editor-quote-preview').hidden = true;
    $('editor-quote-input-wrap').hidden = true;
    $('editor-colors-wrap').hidden = true;
    $('editor-title-wrap').hidden = false;
    $('editor-title-label').textContent = 'Title (optional)';
    $('editor-title-input').value = note.title || '';
    $('editor-body-wrap').hidden = false;
    $('editor-body-label').textContent = 'Note';
    $('editor-body-input').value = note.body || '';
    $('editor-delete-btn').hidden = false;
    openSheet($('annotation-editor-sheet'));
}

function openBookmarkEditor(bm) {
    editorContext = { mode: 'edit-bookmark', item: bm };
    $('editor-sheet-title').textContent = 'Rename Bookmark';
    $('editor-quote-preview').hidden = true;
    $('editor-quote-input-wrap').hidden = true;
    $('editor-colors-wrap').hidden = true;
    $('editor-title-wrap').hidden = false;
    $('editor-title-label').textContent = 'Bookmark label';
    $('editor-title-input').value = bm.label || '';
    $('editor-body-wrap').hidden = true;
    $('editor-delete-btn').hidden = false;
    openSheet($('annotation-editor-sheet'));
    $('editor-title-input').focus();
}

/* ------------------------------------------------------------------ wiring */

export function initAnnotations() {
    // Keep active iframe/page text selection intact while clicking toolbar buttons
    $('selection-bar')?.addEventListener('mousedown', (event) => {
        event.preventDefault();
    });

    document.querySelectorAll('#selection-bar [data-hl-color]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            if (!activeSelection) return;
            const sel = activeSelection;
            const color = btn.dataset.hlColor || 'amber';
            hideSelectionBar();
            sel.clearSelection?.();
            await createHighlight(sel.text, color, null, sel.position);
        });
    });

    $('sel-note-btn')?.addEventListener('click', () => {
        if (!activeSelection) return;
        const sel = activeSelection;
        hideSelectionBar();
        sel.clearSelection?.();
        openNewHighlightEditor(sel.text, sel.position);
    });

    $('sel-copy-btn')?.addEventListener('click', async () => {
        if (!activeSelection) return;
        const text = activeSelection.text;
        activeSelection.clearSelection?.();
        hideSelectionBar();
        try {
            await navigator.clipboard.writeText(text);
            showToast('Copied to clipboard');
        } catch {
            showToast('Could not copy automatically');
        }
    });

    document.querySelectorAll('.ra-tab').forEach((tab) => {
        tab.addEventListener('click', () => switchNotebookTab(tab.dataset.raTab));
    });

    $('btn-annotations')?.addEventListener('click', () => {
        updateNoteAnchorPreview();
        openSheet($('annotations-sheet'));
    });

    $('btn-bookmark')?.addEventListener('click', async () => {
        if (!state.position) {
            showToast('Wait for the book to finish loading');
            return;
        }
        const existing = annotations.bookmarks.find(isNearBookmark);
        if (existing) {
            switchNotebookTab('bookmarks');
            openSheet($('annotations-sheet'));
            return;
        }
        await createBookmark('');
    });

    $('form-add-bookmark')?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const input = $('input-bookmark-label');
        const label = input.value.trim();
        const ok = await createBookmark(label);
        if (ok) input.value = '';
    });

    $('btn-manual-highlight')?.addEventListener('click', () => {
        openNewHighlightEditor('', state.position || { manual: true });
    });

    $('form-add-note')?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const titleEl = $('input-note-title');
        const bodyEl = $('input-note-body');
        const body = bodyEl.value.trim();
        if (!body) return;
        const ok = await createNote(titleEl.value.trim(), body);
        if (ok) {
            titleEl.value = '';
            bodyEl.value = '';
        }
    });

    document.querySelectorAll('[data-editor-color]').forEach((btn) => {
        btn.addEventListener('click', () => setEditorColor(btn.dataset.editorColor));
    });

    $('editor-delete-btn')?.addEventListener('click', async () => {
        if (!editorContext?.item) return;
        const ctxMode = editorContext.mode;
        const itemId = editorContext.item.id;
        closeSheet($('annotation-editor-sheet'));
        if (ctxMode === 'edit-highlight') await deleteHighlight(itemId);
        else if (ctxMode === 'edit-note') await deleteNote(itemId);
        else if (ctxMode === 'edit-bookmark') await deleteBookmark(itemId);
    });

    $('annotation-editor-form')?.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!editorContext) return;

        try {
            if (editorContext.mode === 'create-highlight') {
                const quote = editorContext.quoteText || $('editor-quote-input').value.trim();
                if (!quote) {
                    showToast('Please enter a passage to highlight');
                    return;
                }
                const note = $('editor-body-input').value.trim() || null;
                const ok = await createHighlight(quote, editorSelectedColor, note, editorContext.position);
                if (ok) closeSheet($('annotation-editor-sheet'));
            } else if (editorContext.mode === 'edit-highlight') {
                const hl = editorContext.item;
                const data = await apiPost(`/api/books/${info.bookId}/highlights/${hl.id}/update`, {
                    color: editorSelectedColor,
                    note: $('editor-body-input').value.trim(),
                });
                if (data.highlight) {
                    const idx = annotations.highlights.findIndex((h) => h.id === hl.id);
                    if (idx !== -1) annotations.highlights[idx] = data.highlight;
                    renderAllAnnotations();
                    showToast('Highlight updated');
                }
                closeSheet($('annotation-editor-sheet'));
            } else if (editorContext.mode === 'edit-note') {
                const note = editorContext.item;
                const body = $('editor-body-input').value.trim();
                if (!body) {
                    showToast('Note text cannot be empty');
                    return;
                }
                const data = await apiPost(`/api/books/${info.bookId}/notes/${note.id}/update`, {
                    title: $('editor-title-input').value.trim() || null,
                    body,
                });
                if (data.note) {
                    const idx = annotations.notes.findIndex((n) => n.id === note.id);
                    if (idx !== -1) annotations.notes[idx] = data.note;
                    renderAllAnnotations();
                    showToast('Note updated');
                }
                closeSheet($('annotation-editor-sheet'));
            } else if (editorContext.mode === 'edit-bookmark') {
                const bm = editorContext.item;
                const label = $('editor-title-input').value.trim();
                if (!label) {
                    showToast('Label cannot be empty');
                    return;
                }
                const data = await apiPost(`/api/books/${info.bookId}/bookmarks/${bm.id}/update`, { label });
                if (data.bookmark) {
                    const idx = annotations.bookmarks.findIndex((b) => b.id === bm.id);
                    if (idx !== -1) annotations.bookmarks[idx] = data.bookmark;
                    renderAllAnnotations();
                    showToast('Bookmark renamed');
                }
                closeSheet($('annotation-editor-sheet'));
            }
        } catch (error) {
            if (error?.message !== 'locked') showToast(error.message || 'Could not save changes');
        }
    });
}
