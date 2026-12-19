# Privacy, Data Handling & Compliance

Mythos Library is a **self-hosted, single-user personal digital library**. You operate your own server, database, and object storage.

## What Data Is Stored

- **Database (TiDB / MySQL / MariaDB):** Book metadata, reading progress, bookmarks, highlights, notes, reading history sessions, collections, smart shelves, app preferences, active session rows, rate-limit counters, and the latest 1,000 security audit log entries.
- **Object Storage (Cloudflare R2 or local dev folder):** Private uploaded book files (`books/`) and cover images (`covers/`).
- **Browser IndexedDB (opt-in only):** Books you explicitly tap **Pin Offline** on and any offline progress queue waiting to sync. Clearable in one tap from `/system`.
- **What is NEVER stored:** Plaintext PINs (only Argon2id hash in `PIN_HASH_B64`), raw IP addresses (only keyed-HMAC hashes), analytics, ad trackers, or third-party cookies.

## Optional External Services

Mythos Library sends **zero telemetry**. Outbound requests to external services occur **only** when you explicitly configure or invoke them:

1. **Google Books API & Open Library API:** Triggered only when you click **Search Online** on `/books/{id}/edit`. Sends your search query (title, author, or ISBN) and fetches selected cover thumbnails via an SSRF-allowlisted server proxy.
2. **Telegram Bot API (optional):** Active only when `TELEGRAM_BOT_TOKEN` and `TELEGRAM_ALLOWED_USER_ID` are configured. Receives files forwarded from your allowlisted private Telegram chat and sends reply confirmations.
3. **Hosting & Storage Providers (Render, TiDB Cloud, Cloudflare R2):** Subject to your own accounts and provider agreements. All connections use TLS.

## Data Portability & Complete Erasure

- **Export:** Download a complete, SHA-256 + HMAC verified JSON/gzip snapshot of all 18 user-data tables at any time from `/system` (`GET /system/backup/download`) or via `php bin/backup.php`. Book binaries can be mirrored directly from your private R2 bucket with `rclone`.
- **Erasure:** Permanently wipe all 18 database tables and all stored book/cover objects from `/system` → **Privacy, External Services & Data Control** → **Erase Entire Library** (requires explicit confirmation phrase `ERASE` + your 6-digit PIN). Clear browser offline caches on any device via `/system` → **Clear All Offline Data**.

## Open-Source & Accessibility

- Third-party bundled library licenses (PDF.js, foliate-js, zip.js, fflate, Lucide Icons) are listed in [`public/assets/vendor/THIRD_PARTY_LICENSES.md`](../public/assets/vendor/THIRD_PARTY_LICENSES.md).
- UI targets WCAG 2.1 AA contrast, keyboard navigation, focus management, ARIA landmarks/live regions, and `prefers-reduced-motion`.
