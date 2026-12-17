# Mythos Library

A private, single-user, **6-digit PIN-protected** personal digital library designed for reading, organizing, searching, and annotating personal ebooks and comics across devices.

## Current Status: Phase 1 — Project Foundation

Implemented in Phase 1:
- **Docker + PHP 8.3** deployment setup ready for Render (`Dockerfile`, `docker/entrypoint.sh`, `docker/apache.conf`, `docker/php.ini`).
- **Normalized MySQL / TiDB Cloud Starter schema** (`database/migrations/001_initial_schema.sql`) and CLI migration runner (`bin/migrate.php`).
- **6-digit PIN authentication** using Argon2id hashing (`bin/hash-pin.php`, Base64-encoded in `PIN_HASH_B64`).
- **Global DB-backed progressive lockout** (`auth_attempts` table: 5 fails → 5 min, 10 fails → 30 min, 15+ fails → 2 hr).
- **Database-backed ephemeral sessions** (`sessions` table) with HTTP-only, SameSite=Lax, Secure (production) cookies, CSRF protection, and strict security headers.
- **Automatic lock on tab switch or tab close** (`visibilitychange` + `pagehide` → instant privacy curtain + server-side `/lock` beacon) with an active-tab heartbeat and 15-minute idle fallback.
- **Calm dark-default responsive UI** with optional light theme, 6-digit PIN keypad, and protected bookshelf shell.

### Upcoming Phases
- **Phase 2:** Private Cloudflare R2 uploads (direct-to-R2 presigned URLs), file validation, cover extraction, book details, editing, and safe deletion.
- **Phase 3:** Built-in readers (`foliate-js` for EPUB/CBZ/MOBI, Mozilla `PDF.js` for PDF, clean TXT reader) with format-specific progress saving.
- **Phase 4:** Authors, series, genres, tags, custom collections, sorting, filtering, and search.
- **Phase 5:** Bookmarks, notes, highlights, reading history, and personal statistics.
- **Phase 6:** Render + TiDB Cloud + Cloudflare R2 production hardening, backup/restore verification, and final deployment docs.

## Documentation
- Local setup guide: [docs/SETUP_LOCAL.md](docs/SETUP_LOCAL.md)
- Creating or resetting your 6-digit PIN: [docs/PIN_RESET.md](docs/PIN_RESET.md)
