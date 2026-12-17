# Mythos Library

A private, single-user, **6-digit PIN-protected** personal digital library designed for reading, organizing, searching, and annotating personal ebooks and comics across devices.

## Current Status: Phase 2 — Storage, Uploads & Book Management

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

### Upcoming Phases
- **Phase 3:** Built-in readers (`foliate-js` for EPUB/CBZ/MOBI, Mozilla `PDF.js` for PDF, clean TXT reader) with format-specific progress saving.
- **Phase 4:** Authors, series, genres, tags, custom collections, sorting, filtering, and search.
- **Phase 5:** Bookmarks, notes, highlights, reading history, and personal statistics.
- **Phase 6:** Render + TiDB Cloud + Cloudflare R2 production hardening, backup/restore verification, and final deployment docs.

## Documentation
- Local setup guide: [docs/SETUP_LOCAL.md](docs/SETUP_LOCAL.md)
- Cloudflare R2 private bucket & CORS setup: [docs/R2_SETUP.md](docs/R2_SETUP.md)
- Creating or resetting your 6-digit PIN: [docs/PIN_RESET.md](docs/PIN_RESET.md)
