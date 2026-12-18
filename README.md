# Mythos Library

A private, single-user, **6-digit PIN-protected** personal digital library designed for reading, organizing, searching, and annotating personal ebooks and comics across devices.

## Current Status: Phase 4 — Organization, Collections, Sorting, Filtering & Search

### Implemented in Phase 1 — Project Foundation
- **Docker + PHP 8.3** deployment setup ready for Render (`Dockerfile`, `docker/entrypoint.sh`, `docker/apache.conf`, `docker/php.ini`).
- **Normalized MySQL / TiDB Cloud Starter schema** (`database/migrations/001_initial_schema.sql`) and CLI migration runner (`bin/migrate.php`).
- **6-digit PIN authentication** using Argon2id hashing (`bin/hash-pin.php`, Base64-encoded in `PIN_HASH_B64`).
- **Global DB-backed progressive lockout** (`auth_attempts` table: 5 fails → 5 min, 10 fails → 30 min, 15+ fails → 2 hr).
- **Database-backed ephemeral sessions** (`sessions` table) with HTTP-only, SameSite=Lax, Secure (production) cookies, CSRF protection, and strict security headers.
- **Automatic lock on tab switch or tab close** (`visibilitychange` + `pagehide` → instant privacy curtain + server-side `/lock` beacon) with an active-tab heartbeat and 15-minute idle fallback.
- **Calm dark-default responsive UI** with optional light theme, 6-digit PIN keypad, and protected bookshelf shell.

### Implemented in Phase 2 — Storage, Uploads & Book Management
- **Zero-dependency Cloudflare R2 client** (`src/Storage/R2Storage.php`) using pure PHP AWS SigV4 signing for private buckets, direct-to-R2 presigned `PUT` uploads, short-lived presigned `GET` downloads, `HEAD` verification, HTTP Range reads, and object cleanup — plus an automatic local dev storage fallback (`APP_ENV=local` only).
- **Direct-to-R2 Upload Studio** (`/manage`) supporting single and batch multi-file uploads with live progress bars, streaming SHA-256 checksums, R2 storage quota enforcement (default 9.5 GB cap), and mobile file-picker lock protection.
- **Strict File & Cover Validation** (`src/Services/FileValidator.php`): allowlisted formats (`EPUB`, `PDF`, `CBZ`, `CBR`, `MOBI`, `TXT`), server-side magic-byte verification via Range reads, automatic R2 cleanup on rejected uploads, and strict raster image validation (`JPEG`, `PNG`, `WebP`, `GIF` only — blocks SVG/scripts).
- **Automatic Cover & Metadata Extraction** (`src/Services/BookExtractor.php`): XXE-safe & zip-bomb-safe extraction for EPUB (OPF metadata + EPUB 2/3 cover), CBZ (`ComicInfo.xml` + first sorted page cover), and MOBI headers.
- **Bookshelf, Details, Multi-Format & Editing**: Grid/List bookshelf views with typographic fallback covers, authenticated private cover proxy (`/books/{id}/cover` with ETag caching), full book detail view (`/books/{id}`), attaching multiple formats per book, favorite & reading status quick controls, metadata & custom cover editing (`/books/{id}/edit`), and safe deletion that removes both database records and every stored file & cover from R2.

### Implemented in Phase 3 — Built-In Readers & Mobile App Shell
- **Self-hosted Built-In Readers** (`/books/{id}/read`, `src/Controllers/ReaderController.php`):
  - **EPUB, MOBI/AZW3 & CBZ Comics** via vendored `foliate-js` (`public/assets/js/reader/engine-foliate.js`) with paginated/scrolled flow, tap zones, horizontal touch swipe, comic fit-page/fit-width modes, right-to-left manga mode, and interactive Table of Contents.
  - **PDF** via vendored Mozilla `PDF.js` (`public/assets/js/reader/engine-pdf.js`) with virtualized lazy page rendering, bounded canvas memory, zoom + double-tap zoom, dark-mode page inversion, and PDF outline navigation.
  - **Plain Text (`TXT`)** (`public/assets/js/reader/engine-txt.js`) with UTF-8/UTF-16 decoding, automatic chapter detection, typography customization, and paragraph-anchored progress restore.
  - **CBR Fallback**: Clean download/convert guidance when a RAR-compressed CBR is opened in-browser.
- **Per-Format Reading Progress & Synced Preferences** (`database/migrations/002_reading_progress_per_format.sql`, `src/Repositories/ReadingRepository.php`): Independent saved position per book and format (EPUB CFI, CBZ page index, PDF page + zoom, TXT paragraph index), automatic `not_started → reading → finished` transitions, quick `/reading` resume route, "Continue Reading" shelf rail, and synced reader settings (theme: Auto/Light/Sepia/Dark, font size, font family, line spacing, flow, justification, comic fit, manga mode).
- **Native Mobile App Navigation & PWA Shell** (`public/assets/css/shell.css`, `public/assets/js/app-shell.js`, `public/manifest.webmanifest`, `public/sw.js`, `public/icons/`): Installable standalone PWA manifest & icons, privacy-safe static-asset-only service worker, safe-area inset support, translucent mobile app bar with hierarchical back navigation, fixed 4-tab bottom navigation bar (**Shelf / Reading / Add / More**), swipe-to-dismiss bottom sheets, and smooth cross-page view transitions.

### Implemented in Phase 4 — Organization, Collections, Sorting, Filtering & Search
- **Multi-Word Search & Instant Quick Search** (`src/Repositories/BookRepository.php`, `src/Repositories/OrganizationRepository.php`, `public/assets/js/library.js`): Full-catalog search across title, subtitle, description, publisher, ISBN, series, authors/translators, genres, tags, and custom collections with safe wildcard escaping, `/` keyboard shortcut, and categorized instant quick-search popover (`GET /api/search`).
- **Multi-Facet Filtering & Sorting** (`src/Controllers/LibraryController.php`, `templates/library/index.php`): Quick 1-tap shelf pills (**All / Reading / Favorites / Finished / Not Started / Paused**), expandable multi-facet filter panel (status, format, rating/unrated, collection, series, author, genre, tag, language, favorites), removable active filter pills, and 8 sort orders (**Newest Added**, **Oldest Added**, **Title A–Z / Z–A**, **Author A–Z** honoring custom sort names, **Series & Volume**, **Recently Opened**, **Highest Rated**).
- **Custom Collections** (`src/Controllers/OrganizationController.php`, `/collections`): Create, edit, and delete custom collections with 4-cover collage cards, add/remove books from collection pages or directly from Book Details & Edit Book, and filter the bookshelf by collection — deleting a collection always preserves your books.
- **Authors, Series, Genres & Tags Hubs** (`/series`, `/authors`, `/genres`, `/tags`): Unified Browse hub with live category counts, dedicated Series detail views with completion progress bars and volume-ordered shelves, Author detail views with custom `sort_name` editing and translator role badges, Genre & Tag rename/cleanup tools, and clickable cross-links across Book Detail and Bookshelf views.

### Upcoming Phases
- **Phase 5:** Bookmarks, notes, highlights, reading history, and personal statistics.
- **Phase 6:** Render + TiDB Cloud + Cloudflare R2 production hardening, backup/restore verification, and final deployment docs.

## Documentation
- Local setup guide: [docs/SETUP_LOCAL.md](docs/SETUP_LOCAL.md)
- Cloudflare R2 private bucket & CORS setup: [docs/R2_SETUP.md](docs/R2_SETUP.md)
- Creating or resetting your 6-digit PIN: [docs/PIN_RESET.md](docs/PIN_RESET.md)
