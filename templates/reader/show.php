<?php

use Mythos\Core\Icons;
use Mythos\Repositories\AnnotationRepository;

/** @var array<string, mixed> $book */
/** @var array<string, mixed> $file */
/** @var string $engine */
/** @var string $format */
/** @var array<string, mixed>|null $progress */
/** @var array<string, mixed> $preferences */
/** @var array{bookmarks: list<array<string, mixed>>, highlights: list<array<string, mixed>>, notes: list<array<string, mixed>>} $annotations */
/** @var array<string, mixed>|null $initialTarget */
/** @var list<array<string, mixed>> $readableFiles */

$bookId = (int) $book['id'];
$authors = $book['authors'] ?? [];
$annotations = $annotations ?? ['bookmarks' => [], 'highlights' => [], 'notes' => []];
$initialTarget = $initialTarget ?? null;
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
?>
<div class="reader"
     id="reader"
     data-engine="<?= $e($engine) ?>"
     data-format="<?= $e($format) ?>"
     data-kind="<?= $e($engine === 'foliate' ? ($format === 'cbz' ? 'comic' : 'reflow') : ($engine === 'pdf' ? 'pdf' : 'reflow')) ?>"
     data-book-id="<?= $e((string) $bookId) ?>"
     data-file-id="<?= $e((string) $file['id']) ?>"
     data-filename="<?= $e((string) $file['original_filename']) ?>"
     data-title="<?= $e((string) $book['title']) ?>"
     data-exit-url="/books/<?= $e((string) $bookId) ?>"
     data-progress="<?= $e((string) json_encode($progress, $jsonFlags)) ?>"
     data-preferences="<?= $e((string) json_encode($preferences, $jsonFlags)) ?>"
     data-annotations="<?= $e((string) json_encode($annotations, $jsonFlags)) ?>"
     data-initial-target="<?= $e((string) json_encode($initialTarget, $jsonFlags)) ?>"
     data-reader-theme="dark">

    <!-- Top bar (tap the middle of the page to show/hide) -->
    <header class="reader-bar reader-top" id="reader-top">
        <a href="/books/<?= $e((string) $bookId) ?>" class="reader-btn" id="reader-exit" aria-label="Back to book details">
            <?= Icons::svg('chevron-left') ?>
        </a>
        <div class="reader-heading">
            <div class="reader-title"><?= $e((string) $book['title']) ?></div>
            <div class="reader-sub" id="reader-chapter"><?= $e($authors !== [] ? implode(', ', $authors) : strtoupper($format)) ?></div>
        </div>
        <button type="button" class="reader-btn" id="btn-bookmark" aria-label="Bookmark this place" aria-pressed="false" title="Bookmark this place">
            <?= Icons::svg('bookmark') ?>
        </button>
        <button type="button" class="reader-btn reader-btn-has-badge" id="btn-annotations" aria-label="Bookmarks, highlights and notes" aria-haspopup="dialog" aria-controls="annotations-sheet" title="Notebook">
            <?= Icons::svg('notebook') ?>
            <span class="reader-btn-badge" id="annotations-badge" hidden></span>
        </button>
        <button type="button" class="reader-btn" id="btn-toc" aria-label="Table of contents" aria-haspopup="dialog" aria-controls="toc-sheet" hidden>
            <?= Icons::svg('list') ?>
        </button>
        <button type="button" class="reader-btn" id="btn-settings" aria-label="Reading settings" aria-haspopup="dialog" aria-controls="settings-sheet">
            <?= Icons::svg('type') ?>
        </button>
    </header>

    <!-- Reading surface -->
    <main class="reader-stage" id="reader-stage" aria-label="Book content"></main>

    <!-- Scrolled-mode chapter boundary navigation (EPUB/MOBI) -->
    <div class="scroll-chapter-nav" id="scroll-chapter-nav" hidden>
        <button type="button" class="scroll-chapter-btn" id="scroll-prev-chapter" hidden>
            &larr; Prev Chapter
        </button>
        <button type="button" class="scroll-chapter-btn scroll-chapter-btn-primary" id="scroll-next-chapter" hidden>
            Next Chapter &rarr;
        </button>
    </div>

    <!-- Floating text selection highlight popover (EPUB/MOBI & TXT) -->
    <div class="sel-bar" id="selection-bar" role="toolbar" aria-label="Highlight selected text" hidden>
        <div class="sel-colors" role="group" aria-label="Highlight color">
            <?php foreach (AnnotationRepository::HIGHLIGHT_COLORS as $hlColor): ?>
                <button type="button"
                        class="sel-swatch hl-swatch-<?= $e($hlColor) ?>"
                        data-hl-color="<?= $e($hlColor) ?>"
                        aria-label="Highlight <?= $e(AnnotationRepository::colorLabel($hlColor)) ?>"
                        title="<?= $e(AnnotationRepository::colorLabel($hlColor)) ?>"></button>
            <?php endforeach; ?>
        </div>
        <span class="sel-divider" aria-hidden="true"></span>
        <button type="button" class="sel-action" id="sel-note-btn" aria-label="Highlight with note">
            <?= Icons::svg('edit', 'icon icon-xs') ?>
            <span>Note</span>
        </button>
        <button type="button" class="sel-action" id="sel-copy-btn" aria-label="Copy selected text">
            <?= Icons::svg('copy', 'icon icon-xs') ?>
            <span>Copy</span>
        </button>
    </div>

    <!-- Subtle transient toast feedback -->
    <div class="reader-toast" id="reader-toast" role="status" aria-live="polite" hidden></div>

    <!-- Cross-device resume banner (shown when another device saved a newer position) -->
    <div class="reader-sync-banner" id="reader-sync-banner" role="status" aria-live="polite" hidden>
        <div class="reader-sync-text">
            <strong>Newer position from another device</strong>
            <span id="reader-sync-detail"></span>
        </div>
        <div class="reader-sync-actions">
            <button type="button" class="reader-pill reader-pill-primary" id="reader-sync-jump">Jump to Latest</button>
            <button type="button" class="reader-pill" id="reader-sync-keep">Keep Here</button>
        </div>
    </div>

    <!-- Loading / error states -->
    <div class="reader-status" id="reader-loading" role="status" aria-live="polite">
        <div class="reader-spinner" aria-hidden="true"></div>
        <p class="reader-status-title" id="reader-loading-text">Opening book&hellip;</p>
        <progress class="reader-loading-bar" id="reader-loading-bar" max="100" value="0" aria-label="Book download progress" hidden></progress>
    </div>

    <div class="reader-status" id="reader-error" role="alert" hidden>
        <p class="reader-status-title" id="reader-error-title">This book could not be opened</p>
        <p class="reader-status-text" id="reader-error-text"></p>
        <div class="reader-status-actions">
            <a class="reader-pill" href="/books/<?= $e((string) $bookId) ?>">Back to book</a>
            <a class="reader-pill reader-pill-primary" href="/books/<?= $e((string) $bookId) ?>/files/<?= $e((string) $file['id']) ?>/download" download>Download file</a>
        </div>
    </div>

    <!-- Page turn hints for comics and fixed layouts -->
    <button type="button" class="reader-edge reader-edge-left" id="edge-left" aria-label="Previous page" hidden>
        <?= Icons::svg('chevron-left') ?>
    </button>
    <button type="button" class="reader-edge reader-edge-right" id="edge-right" aria-label="Next page" hidden>
        <?= Icons::svg('chevron-right') ?>
    </button>

    <!-- Bottom bar: position + seek -->
    <footer class="reader-bar reader-bottom" id="reader-bottom">
        <div class="reader-seek">
            <span class="reader-seek-label" id="reader-position">&nbsp;</span>
            <input type="range" id="reader-slider" class="reader-slider" min="0" max="1000" value="0" step="1"
                   aria-label="Reading position" disabled>
            <span class="reader-seek-percent" id="reader-percent">0%</span>
        </div>
    </footer>

    <!-- Subtle footer status shown when bars are hidden -->
    <div class="reader-mini" id="reader-mini" aria-hidden="true"></div>

    <!-- Table of contents sheet -->
    <div class="rs-root" id="toc-sheet" hidden>
        <div class="rs-scrim" data-rs-close></div>
        <section class="rs-sheet rs-sheet-tall" role="dialog" aria-modal="true" aria-labelledby="toc-title">
            <div class="rs-handle" aria-hidden="true"></div>
            <div class="rs-head">
                <h2 class="rs-title" id="toc-title">Contents</h2>
                <button type="button" class="reader-btn" data-rs-close aria-label="Close"><?= Icons::svg('x') ?></button>
            </div>
            <nav class="rs-body toc-list" id="toc-list" aria-label="Table of contents"></nav>
        </section>
    </div>

    <!-- Bookmarks, Highlights & Notes sheet -->
    <div class="rs-root" id="annotations-sheet" hidden>
        <div class="rs-scrim" data-rs-close></div>
        <section class="rs-sheet rs-sheet-tall" role="dialog" aria-modal="true" aria-labelledby="annotations-title">
            <div class="rs-handle" aria-hidden="true"></div>
            <div class="rs-head">
                <h2 class="rs-title" id="annotations-title">Notebook</h2>
                <button type="button" class="reader-btn" data-rs-close aria-label="Close"><?= Icons::svg('x') ?></button>
            </div>

            <div class="ra-tabs" role="tablist" aria-label="Annotation categories">
                <button type="button" class="ra-tab is-active" role="tab" aria-selected="true" data-ra-tab="bookmarks">
                    Bookmarks <span class="ra-tab-count" id="count-bookmarks">0</span>
                </button>
                <button type="button" class="ra-tab" role="tab" aria-selected="false" data-ra-tab="highlights">
                    Highlights <span class="ra-tab-count" id="count-highlights">0</span>
                </button>
                <button type="button" class="ra-tab" role="tab" aria-selected="false" data-ra-tab="notes">
                    Notes <span class="ra-tab-count" id="count-notes">0</span>
                </button>
            </div>

            <div class="rs-body ra-body">
                <!-- Bookmarks panel -->
                <div class="ra-panel" id="ra-panel-bookmarks" role="tabpanel">
                    <form class="ra-quick-form" id="form-add-bookmark">
                        <label for="input-bookmark-label" class="sr-only">Bookmark label</label>
                        <input type="text" id="input-bookmark-label" class="ra-input" maxlength="255"
                               placeholder="Label for current place (optional)">
                        <button type="submit" class="ra-btn ra-btn-primary">Bookmark</button>
                    </form>
                    <div class="ra-list" id="list-bookmarks"></div>
                </div>

                <!-- Highlights panel -->
                <div class="ra-panel" id="ra-panel-highlights" role="tabpanel" hidden>
                    <div class="ra-hint-row">
                        <span class="ra-hint" id="hl-hint-text">Select text on the page to highlight, or save a passage manually.</span>
                        <button type="button" class="ra-btn ra-btn-ghost" id="btn-manual-highlight">+ Quote</button>
                    </div>
                    <div class="ra-list" id="list-highlights"></div>
                </div>

                <!-- Notes panel -->
                <div class="ra-panel" id="ra-panel-notes" role="tabpanel" hidden>
                    <form class="ra-note-form" id="form-add-note">
                        <label for="input-note-title" class="sr-only">Note title</label>
                        <input type="text" id="input-note-title" class="ra-input" maxlength="255"
                               placeholder="Title (optional)">
                        <label for="input-note-body" class="sr-only">Note body</label>
                        <textarea id="input-note-body" class="ra-textarea" rows="3" required maxlength="12000"
                                  placeholder="Write a note anchored to your current location&hellip;"></textarea>
                        <div class="ra-form-foot">
                            <span class="ra-anchor-preview" id="note-anchor-preview">Anchored to current place</span>
                            <button type="submit" class="ra-btn ra-btn-primary">Save Note</button>
                        </div>
                    </form>
                    <div class="ra-list" id="list-notes"></div>
                </div>
            </div>
        </section>
    </div>

    <!-- Annotation Editor / Highlight Inspector sheet -->
    <div class="rs-root" id="annotation-editor-sheet" hidden>
        <div class="rs-scrim" data-rs-close></div>
        <section class="rs-sheet" role="dialog" aria-modal="true" aria-labelledby="editor-sheet-title">
            <div class="rs-handle" aria-hidden="true"></div>
            <div class="rs-head">
                <h2 class="rs-title" id="editor-sheet-title">Highlight</h2>
                <button type="button" class="reader-btn" data-rs-close aria-label="Close"><?= Icons::svg('x') ?></button>
            </div>
            <form class="rs-body ra-editor-form" id="annotation-editor-form">
                <blockquote class="ra-quote-preview" id="editor-quote-preview" hidden></blockquote>

                <div class="ra-field" id="editor-quote-input-wrap" hidden>
                    <label for="editor-quote-input" class="rs-label">Passage</label>
                    <textarea id="editor-quote-input" class="ra-textarea" rows="3" maxlength="4000"
                              placeholder="Enter or paste the passage to highlight&hellip;"></textarea>
                </div>

                <div class="ra-field" id="editor-colors-wrap" hidden>
                    <div class="rs-label">Highlight color</div>
                    <div class="ra-color-row" role="radiogroup" aria-label="Highlight color">
                        <?php foreach (AnnotationRepository::HIGHLIGHT_COLORS as $hlColor): ?>
                            <button type="button"
                                    class="ra-color-pill hl-swatch-<?= $e($hlColor) ?>"
                                    data-editor-color="<?= $e($hlColor) ?>"
                                    role="radio"
                                    aria-checked="<?= $hlColor === 'amber' ? 'true' : 'false' ?>"
                                    aria-label="<?= $e(AnnotationRepository::colorLabel($hlColor)) ?>">
                                <span><?= $e(AnnotationRepository::colorLabel($hlColor)) ?></span>
                            </button>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="ra-field" id="editor-title-wrap" hidden>
                    <label for="editor-title-input" class="rs-label" id="editor-title-label">Title</label>
                    <input type="text" id="editor-title-input" class="ra-input" maxlength="255" placeholder="Optional title">
                </div>

                <div class="ra-field" id="editor-body-wrap" hidden>
                    <label for="editor-body-input" class="rs-label" id="editor-body-label">Note</label>
                    <textarea id="editor-body-input" class="ra-textarea" rows="4" maxlength="12000"
                              placeholder="Add your thoughts or commentary&hellip;"></textarea>
                </div>

                <div class="ra-editor-actions">
                    <button type="button" class="ra-btn ra-btn-danger" id="editor-delete-btn" hidden>Delete</button>
                    <div class="ra-editor-actions-right">
                        <button type="button" class="ra-btn ra-btn-ghost" data-rs-close>Cancel</button>
                        <button type="submit" class="ra-btn ra-btn-primary" id="editor-save-btn">Save</button>
                    </div>
                </div>
            </form>
        </section>
    </div>

    <!-- Reading settings sheet -->
    <div class="rs-root" id="settings-sheet" hidden>
        <div class="rs-scrim" data-rs-close></div>
        <section class="rs-sheet" role="dialog" aria-modal="true" aria-labelledby="settings-title">
            <div class="rs-handle" aria-hidden="true"></div>
            <div class="rs-head">
                <h2 class="rs-title" id="settings-title">Reading Settings</h2>
                <button type="button" class="reader-btn" data-rs-close aria-label="Close"><?= Icons::svg('x') ?></button>
            </div>

            <div class="rs-body">
                <div class="rs-group" data-for="reflow comic pdf">
                    <div class="rs-label">Theme</div>
                    <div class="rs-segment" role="radiogroup" aria-label="Theme">
                        <button type="button" class="rs-seg" data-pref="theme" data-value="auto" role="radio">Auto</button>
                        <button type="button" class="rs-seg" data-pref="theme" data-value="light" role="radio">Light</button>
                        <button type="button" class="rs-seg" data-pref="theme" data-value="sepia" role="radio">Sepia</button>
                        <button type="button" class="rs-seg" data-pref="theme" data-value="dark" role="radio">Dark</button>
                    </div>
                </div>

                <div class="rs-group" data-for="reflow">
                    <div class="rs-label">Text size</div>
                    <div class="rs-stepper">
                        <button type="button" class="rs-step" data-step="fontSize" data-delta="-10" aria-label="Smaller text">A&minus;</button>
                        <output class="rs-step-value" id="val-fontSize">100%</output>
                        <button type="button" class="rs-step" data-step="fontSize" data-delta="10" aria-label="Larger text">A+</button>
                    </div>
                </div>

                <div class="rs-group" data-for="pdf">
                    <div class="rs-label">Zoom</div>
                    <div class="rs-stepper">
                        <button type="button" class="rs-step" data-action="zoom-out" aria-label="Zoom out"><?= Icons::svg('zoom-out') ?></button>
                        <output class="rs-step-value" id="val-zoom">100%</output>
                        <button type="button" class="rs-step" data-action="zoom-in" aria-label="Zoom in"><?= Icons::svg('zoom-in') ?></button>
                    </div>
                </div>

                <div class="rs-group" data-for="reflow">
                    <div class="rs-label">Font</div>
                    <div class="rs-segment" role="radiogroup" aria-label="Font family">
                        <button type="button" class="rs-seg" data-pref="fontFamily" data-value="publisher" role="radio">Book</button>
                        <button type="button" class="rs-seg rs-font-serif" data-pref="fontFamily" data-value="serif" role="radio">Serif</button>
                        <button type="button" class="rs-seg rs-font-sans" data-pref="fontFamily" data-value="sans" role="radio">Sans</button>
                        <button type="button" class="rs-seg rs-font-mono" data-pref="fontFamily" data-value="mono" role="radio">Mono</button>
                    </div>
                </div>

                <div class="rs-group" data-for="reflow">
                    <div class="rs-label">Line spacing</div>
                    <div class="rs-stepper">
                        <button type="button" class="rs-step" data-step="lineHeight" data-delta="-0.1" aria-label="Tighter lines">&minus;</button>
                        <output class="rs-step-value" id="val-lineHeight">1.6</output>
                        <button type="button" class="rs-step" data-step="lineHeight" data-delta="0.1" aria-label="Looser lines">+</button>
                    </div>
                </div>

                <div class="rs-group" data-for="reflow" data-engine-only="foliate">
                    <div class="rs-label">Page layout</div>
                    <div class="rs-segment" role="radiogroup" aria-label="Page layout">
                        <button type="button" class="rs-seg" data-pref="flow" data-value="paginated" role="radio">Pages</button>
                        <button type="button" class="rs-seg" data-pref="flow" data-value="scrolled" role="radio">Scroll</button>
                    </div>
                </div>

                <div class="rs-group" data-for="reflow">
                    <label class="rs-switch">
                        <span class="rs-switch-text">Justify text</span>
                        <input type="checkbox" data-pref-toggle="justify">
                        <span class="rs-switch-track" aria-hidden="true"></span>
                    </label>
                </div>

                <div class="rs-group" data-for="comic">
                    <div class="rs-label">Fit</div>
                    <div class="rs-segment" role="radiogroup" aria-label="Comic page fit">
                        <button type="button" class="rs-seg" data-pref="comicFit" data-value="page" role="radio">Whole page</button>
                        <button type="button" class="rs-seg" data-pref="comicFit" data-value="width" role="radio">Fit width</button>
                    </div>
                </div>

                <div class="rs-group" data-for="comic">
                    <label class="rs-switch">
                        <span class="rs-switch-text">Manga mode (right-to-left)</span>
                        <input type="checkbox" data-pref-toggle="mangaMode">
                        <span class="rs-switch-track" aria-hidden="true"></span>
                    </label>
                </div>

                <?php if (count($readableFiles) > 1): ?>
                    <div class="rs-group" data-for="reflow comic pdf">
                        <div class="rs-label">Format</div>
                        <div class="rs-format-list">
                            <?php foreach ($readableFiles as $rf): ?>
                                <?php if ($rf['format'] === 'cbr' && !$rf['active']) { continue; } ?>
                                <a href="/books/<?= $e((string) $bookId) ?>/read?file=<?= $e((string) $rf['id']) ?>"
                                   class="rs-format<?= $rf['active'] ? ' is-active' : '' ?>"
                                   <?= $rf['active'] ? 'aria-current="true"' : '' ?>>
                                    <span class="format-badge"><?= $e(strtoupper((string) $rf['format'])) ?></span>
                                    <span class="rs-format-name"><?= $e((string) $rf['name']) ?></span>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </div>
</div>
