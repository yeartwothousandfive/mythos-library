<?php

use Mythos\Core\Icons;

/** @var array<string, mixed> $book */
/** @var array<string, mixed> $file */
/** @var string $engine */
/** @var string $format */
/** @var array<string, mixed>|null $progress */
/** @var array<string, mixed> $preferences */
/** @var list<array<string, mixed>> $readableFiles */

$bookId = (int) $book['id'];
$authors = $book['authors'] ?? [];
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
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
        <button type="button" class="reader-btn" id="btn-toc" aria-label="Table of contents" hidden>
            <?= Icons::svg('list') ?>
        </button>
        <button type="button" class="reader-btn" id="btn-settings" aria-label="Reading settings">
            <?= Icons::svg('type') ?>
        </button>
    </header>

    <!-- Reading surface -->
    <main class="reader-stage" id="reader-stage" aria-label="Book content"></main>

    <!-- Loading / error states -->
    <div class="reader-status" id="reader-loading" role="status" aria-live="polite">
        <div class="reader-spinner" aria-hidden="true"></div>
        <p class="reader-status-title" id="reader-loading-text">Opening book&hellip;</p>
        <progress class="reader-loading-bar" id="reader-loading-bar" max="100" value="0" hidden></progress>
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
