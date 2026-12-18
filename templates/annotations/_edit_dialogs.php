<?php

use Mythos\Repositories\AnnotationRepository;
?>
<!-- Edit Highlight Dialog -->
<dialog id="edit-highlight-dialog" class="confirm-dialog" aria-labelledby="edit-hl-title">
    <form method="post" action="" id="edit-highlight-form" class="dialog-inner">
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
        <input type="hidden" name="return_to" id="edit-hl-return" value="/annotations">
        <h2 id="edit-hl-title" class="dialog-title">Edit Highlight</h2>
        <blockquote id="edit-hl-quote" class="annotation-quote dialog-quote"></blockquote>

        <div class="form-field mt-1">
            <label for="edit-hl-color" class="field-label">Color</label>
            <select id="edit-hl-color" name="color" class="status-select">
                <?php foreach (AnnotationRepository::HIGHLIGHT_COLORS as $c): ?>
                    <option value="<?= $e($c) ?>"><?= $e(AnnotationRepository::colorLabel($c)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-field mt-1">
            <label for="edit-hl-note" class="field-label">Note (optional)</label>
            <textarea id="edit-hl-note" name="note" rows="4" maxlength="12000" placeholder="Add your reflection or commentary&hellip;"></textarea>
        </div>

        <div class="dialog-actions mt-1">
            <button type="button" class="btn btn-outline" data-dialog-close>Cancel</button>
            <button type="submit" class="btn btn-primary">Save Highlight</button>
        </div>
    </form>
</dialog>

<!-- Edit Note Dialog -->
<dialog id="edit-note-dialog" class="confirm-dialog" aria-labelledby="edit-note-title">
    <form method="post" action="" id="edit-note-form" class="dialog-inner">
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
        <input type="hidden" name="return_to" id="edit-note-return" value="/annotations">
        <h2 id="edit-note-title" class="dialog-title">Edit Note</h2>

        <div class="form-field">
            <label for="edit-note-heading" class="field-label">Title (optional)</label>
            <input type="text" id="edit-note-heading" name="title" maxlength="255" placeholder="Optional heading">
        </div>

        <div class="form-field mt-1">
            <label for="edit-note-body" class="field-label">Note</label>
            <textarea id="edit-note-body" name="body" rows="5" required maxlength="12000"></textarea>
        </div>

        <div class="dialog-actions mt-1">
            <button type="button" class="btn btn-outline" data-dialog-close>Cancel</button>
            <button type="submit" class="btn btn-primary">Save Note</button>
        </div>
    </form>
</dialog>

<!-- Rename Bookmark Dialog -->
<dialog id="edit-bookmark-dialog" class="confirm-dialog" aria-labelledby="edit-bm-title">
    <form method="post" action="" id="edit-bookmark-form" class="dialog-inner">
        <input type="hidden" name="_csrf" value="<?= $e($csrfToken ?? '') ?>">
        <input type="hidden" name="return_to" id="edit-bm-return" value="/annotations">
        <h2 id="edit-bm-title" class="dialog-title">Rename Bookmark</h2>

        <div class="form-field">
            <label for="edit-bm-label" class="field-label">Label</label>
            <input type="text" id="edit-bm-label" name="label" required maxlength="255">
        </div>

        <div class="dialog-actions mt-1">
            <button type="button" class="btn btn-outline" data-dialog-close>Cancel</button>
            <button type="submit" class="btn btn-primary">Save Label</button>
        </div>
    </form>
</dialog>
