<section class="library-header">
    <div>
        <h1 class="page-title">Your Bookshelf</h1>
        <p class="page-subtitle">
            <?= $bookCount === 0
                ? 'Your private shelves are quiet and ready.'
                : $e((string) $bookCount) . ' book' . ($bookCount === 1 ? '' : 's') . ' in your archive.' ?>
        </p>
    </div>
</section>

<section class="empty-shelf-card" aria-label="Empty bookshelf">
    <div class="empty-shelf-icon" aria-hidden="true">&#128214;</div>
    <h2 class="empty-shelf-title">No books uploaded yet</h2>
    <p class="empty-shelf-text">
        Phase 1 foundation is active: your library is protected by a server-verified 6-digit PIN,
        database-backed sessions, progressive lockout protection, and automatic lock whenever you
        switch or close this tab.
    </p>
    <p class="empty-shelf-meta">
        Next milestone (<strong>Phase 2</strong>): private Cloudflare R2 uploads, cover extraction,
        book details, metadata editing, and safe deletion.
    </p>
</section>
