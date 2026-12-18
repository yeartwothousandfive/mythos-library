# Mythos Library

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)
[![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4.svg)](https://www.php.net/)
[![Docker Ready](https://img.shields.io/badge/Docker-Ready-2496ED.svg)](Dockerfile)

A self-hosted, open-source, **6-digit PIN-protected** personal digital library for reading, organizing, searching, and annotating ebooks and comics across desktop and mobile devices — engineered with zero runtime PHP dependencies and designed to run comfortably on free-tier cloud infrastructure.

## Preview

### Mobile PWA Shell & Walkthrough

| Walkthrough (PIN Lock → Shelf → Collections → Reader) | Mobile Shelf (Dark) | Mobile Shelf (Light) |
| :---: | :---: | :---: |
| <img src="docs/screenshots/demo-walkthrough.gif" alt="Mythos Library Mobile PWA Walkthrough" width="240" /> | <img src="docs/screenshots/mobile-library-dark.png" alt="Mobile Library Shelf in Dark Theme" width="240" /> | <img src="docs/screenshots/mobile-library-light.png" alt="Mobile Library Shelf in Light Theme" width="240" /> |

### Desktop Bookshelf (Dark & Light Themes)

| Desktop Bookshelf (Dark) | Desktop Bookshelf (Light) |
| :---: | :---: |
| <img src="docs/screenshots/desktop-library-dark.png" alt="Desktop Library Shelf in Dark Theme" width="440" /> | <img src="docs/screenshots/desktop-library-light.png" alt="Desktop Library Shelf in Light Theme" width="440" /> |

---

## Why Mythos Library?

Most self-hosted ebook servers are built for always-on NAS boxes or heavyweight homelab stacks with mounted host folders, multi-gigabyte RAM footprints, and complex multi-user administration. **Mythos Library** is built from the ground up as a lightweight, **cloud-first personal reading vault** you can access from any phone, tablet, or desktop:

- **Runs Free in the Cloud — No NAS or Homelab Required**: Designed for stateless free-tier infrastructure (**Render** + **TiDB Cloud Starter** + private **Cloudflare R2** with zero egress fees). No home server, port forwarding, VPN, or local disk volumes to manage.
- **Ultra-Lightweight, Zero-Dependency Architecture**: Pure PHP 8.3 + vanilla JS/CSS with **no runtime Composer packages, no frontend build step, and no heavy JVM/runtime overhead** — runs comfortably within a 128 MB PHP memory limit on 512 MB containers.
- **Frictionless Anywhere Ingestion**: Add books in seconds without watched folders or SSH — forward EPUB/PDFs directly to your **private Telegram bot**, share from your phone's OS sheet via **PWA Web Share Target**, or upload up to 200 MB straight from browser to R2 via presigned `PUT`.
- **True Mobile-First PWA with Opt-In Offline Reading**: Read EPUB, PDF, CBZ, MOBI, and TXT directly in the browser with no external reader app required, **Pin Offline** individual books to IndexedDB for flights or commutes, and resume seamlessly across devices.
- **Personal Privacy Vault by Default**: No bloated multi-user admin or OIDC setup — just a hardened **Argon2id 6-digit PIN**, instant tab-switch/close **privacy curtain**, ephemeral DB sessions, strict CSP, anti-bot/anti-AI crawler blocking, and 100% private object storage.
- **Verifiable One-Click Disaster Recovery**: Download SHA-256-verified `.json.gz` snapshots of your entire catalog, progress, highlights, and notes, restore atomically in a single transaction, and audit/prune orphaned R2 files straight from `/system`.

---

## Features

### Built-In Readers & Mobile PWA
- **Multi-Format Web Readers**: Read directly in the browser with no external viewer required:
  - **EPUB, MOBI/AZW3 & CBZ Comics** powered by self-hosted `foliate-js` (paginated or scrolled flow, touch swipe & tap zones, comic fit-page/fit-width, right-to-left manga mode, and interactive Table of Contents).
  - **PDF** powered by self-hosted Mozilla `PDF.js` (virtualized lazy page rendering, bounded canvas memory, pinch/double-tap zoom, dark-mode page inversion, and PDF outline navigation).
  - **Plain Text (`TXT`)** with automatic chapter detection, typography customization, and paragraph-anchored progress restore.
  - **CBR** download/conversion guidance for RAR-compressed archives.
- **Synced Cross-Device Progress & Preferences**: Independent per-format saved reading positions (EPUB CFI, CBZ page, PDF page & zoom, TXT paragraph) with conflict-safe cross-device resume banners, automatic `not_started → reading → finished` tracking, "Continue Reading" shelf rail, and synced reader themes (**Auto / Light / Sepia / Dark**), fonts, spacing, and layout.
- **Installable Mobile PWA & Opt-In Offline Reading**: Standalone web app manifest with **Web Share Target** (share ebooks directly from your device's share sheet), opt-in per-book **Pin Offline** IndexedDB caching with queued progress sync and 1-tap wipe in `/system`, translucent mobile app bar, fixed 4-tab bottom navigation (**Shelf / Reading / Add / More**), and swipe-to-dismiss bottom sheets.

### Private Storage & Book Management
- **Zero-Dependency Cloudflare R2 Client**: Pure PHP AWS SigV4 signing for private buckets (zero public access), direct browser-to-R2 presigned `PUT` uploads, short-lived presigned `GET` links, HTTP Range reads, and automatic local disk fallback in `APP_ENV=local`.
- **Upload Studio, Bulk Actions & Strict Validation**: Single and batch multi-file uploads with live progress bars, bulk catalog management (status, tags, series, delete), SHA-256 checksums, server-side magic-byte verification (blocks mismatched files and auto-cleans R2), raster-only cover validation (`JPEG`, `PNG`, `WebP`, `GIF` — blocks SVG/scripts), and configurable storage quota enforcement (9.5 GB default cap for R2's 10 GB free tier).
- **Automatic Metadata, Cover Extraction & Online Lookup**: XXE-safe and zip-bomb-safe extraction for EPUB (OPF + EPUB 2/3 cover), CBZ (`ComicInfo.xml` + first page cover), MOBI headers, and client-rendered PDF first-page covers — plus zero-key **Online Metadata & Cover Lookup** via Open Library and Google Books, multi-format attachments per book, and clean cascade deletion from both DB and R2.
- **Private Telegram Bot Ingestion** *(Optional)*: Forward ebooks (`EPUB`, `PDF`, `CBZ`, `CBR`, `MOBI`, `TXT` — up to Telegram's 20 MB Bot API cap) to your private Telegram bot to extract metadata & covers, deduplicate by SHA-256, and upload directly to R2 with `#tags`, `status:` captions, and `/status` / `/search` commands.

### Organization, Search & Discovery
- **Instant Multi-Word Search**: Search across titles, subtitles, descriptions, publishers, ISBNs, series, authors/translators, genres, tags, and collections with `/` keyboard shortcut and categorized quick-search popover.
- **Multi-Facet Filtering & Sorting**: 1-tap shelf status pills, expandable filter drawer (status, format, rating, collection, series, author, genre, tag, language, favorites), and 8 sort orders (including author sort names and series volume order).
- **Collections, Smart Shelves & Browse Hubs**: Custom collections with 4-cover collages (deleting a collection always preserves your books), dynamic rule-based **Smart Shelves**, and dedicated **Series**, **Authors**, **Genres**, and **Tags** hubs.

### Annotations, Reading History & Statistics
- **Bookmarks, Highlights & Notes**: Floating text-selection toolbar with 5 literary highlight colors (**Amber, Sage, Sky, Rose, Violet**), location-anchored notes, one-tap bookmarks, deep-linking back to exact passages, and downloadable Markdown (`.md`) exports.
- **Cross-Library Notebook**: Search and filter every highlight, note, and bookmark across your entire catalog from `/annotations`.
- **Reading History & Personal Stats**: Active reading-time session tracking (pauses when hidden or idle), daily reading streaks, books finished, catalog/storage totals, and CSP-safe inline SVG activity charts (`/stats` & `/history`).

### Privacy, Security & Operations
- **6-Digit PIN & Instant Privacy Lock**: Argon2id PIN hashing (`PIN_HASH_B64`), DB-backed progressive lockout (5 fails → 5 min, 10 → 30 min, 15+ → 2 hr), ephemeral HTTP-only DB sessions, and automatic lock + privacy curtain on tab switch or tab close (`visibilitychange` + `pagehide`) with a 15-minute idle fallback.
- **Defense in Depth**: Production HTTPS enforcement & HSTS, strict Content-Security-Policy, CSRF tokens on all mutations, anti-bot/scanner guard with PIN honeypot, anti-AI/anti-indexing headers (`X-Robots-Tag` + `robots.txt`), and hardened read-only Docker app files.
- **Self-Verifying Backups & Storage Audits**: Export all 18 user-data tables (excluding sessions, lockouts, and secrets) as SHA-256-verified `.json.gz` snapshots, run non-destructive integrity checks, perform transactional atomic restores, and audit/prune orphaned R2 objects from `/system` or via CLI (`bin/preflight.php`, `bin/backup.php`, `bin/restore.php`, `bin/storage-audit.php`, `bin/telegram-webhook.php`).

---

## Architecture & Tech Stack

```mermaid
flowchart LR
    Browser["Browser / Mobile PWA"]
    Telegram["Telegram Bot (Optional)"]
    App["Mythos Library (PHP 8.3 + Apache)"]
    DB[("TiDB Cloud / MySQL 8")]
    R2[("Private Cloudflare R2")]
    Meta["Open Library & Google Books"]

    Browser -- "HTTPS + 6-Digit PIN Session" --> App
    Browser -- "Direct Presigned PUT & GET" --> R2
    Telegram -- "Webhook POST + Secret Token" --> App
    App -- "TLS SQL Queries" --> DB
    App -- "AWS SigV4 (Verify, Covers, Bot Upload)" --> R2
    App -. "Optional Metadata Lookup" .-> Meta
```

| Layer | Technology | Notes |
|---|---|---|
| **Backend** | PHP 8.3 + Apache (Docker) | Zero runtime Composer dependencies; `pdo_mysql`, `zip`, `json`, `curl`, `opcache` |
| **Database** | MySQL 8 / MariaDB / TiDB Cloud Starter | Normalized schema with idempotent SQL migrations (`AUTO_MIGRATE=true`) |
| **Object Storage** | Cloudflare R2 (Private Bucket) | Pure PHP AWS SigV4; zero egress fees; local fallback in `APP_ENV=local` |
| **Frontend & Readers** | Vanilla JS, CSS, `foliate-js`, Mozilla `PDF.js` | Self-hosted vendored reader engines; no build step required |
| **Hosting** | Render Blueprint (`render.yaml`) or any Docker host | Stateless container with built-in `/health` check |

---

## How Security Works (Plain-English Summary)

Mythos Library is designed so the source code can be public while your library stays completely private:

1. **PIN Never Stored in Plain Text**: Your 6-digit PIN is hashed with **Argon2id** (`PIN_HASH_B64`) and kept only in environment variables. Failed attempts trigger progressive database-backed lockouts (5 min → 30 min → 2 hr).
2. **100% Private Storage Bucket**: Your Cloudflare R2 bucket has zero public access. Book files and covers are never exposed at permanent URLs — Mythos signs short-lived access links only after verifying your active session.
3. **Automatic Privacy Lock**: Switching tabs or closing the page triggers a privacy curtain and locks your session (backed by a 15-minute idle timeout on the server). All responses include anti-indexing and anti-AI headers.
4. **Strict Upload & Browser Defenses**: Every uploaded file is checked by magic bytes (not just filename extension), SVG/script covers are blocked, every state change requires a CSRF token, and a strict Content-Security-Policy blocks inline scripts and styles.
5. **Locked-Down Telegram Webhook**: When enabled, `POST /webhook/telegram` verifies Telegram's `X-Telegram-Bot-Api-Secret-Token` header in constant time and silently ignores any message that isn't a private chat from your allowlisted numeric user ID.

For the full technical breakdown, see [docs/SECURITY_HARDENING.md](docs/SECURITY_HARDENING.md).

---

## Quick Start

### Option 1: Deploy to Render (Free Tier Ready)

[![Deploy to Render](https://render.com/images/deploy-to-render-button.svg)](https://render.com/deploy?repo=https://github.com/yeartwothousandfive/mythos-library)

Mythos Library includes a ready-to-use [`render.yaml`](render.yaml) Blueprint and production [`Dockerfile`](Dockerfile) designed for **Render + TiDB Cloud Starter + Private Cloudflare R2**.

1. Set up a free **TiDB Cloud Starter** database and a **private Cloudflare R2** bucket.
2. Generate your 6-digit PIN hash and `APP_KEY` locally:
   ```bash
   php bin/hash-pin.php
   ```
3. Click **Deploy to Render** above (or connect your fork via **Render Dashboard → New → Blueprint**), paste your environment secrets (`APP_URL`, `APP_KEY`, `PIN_HASH_B64`, `DB_*`, `R2_*`), and click **Apply**.

> Your code is public/open-source while **all credentials, database rows, sessions, and books remain 100% private** in your own environment variables, database, and R2 bucket.

See [docs/DEPLOY_PRODUCTION.md](docs/DEPLOY_PRODUCTION.md) for the complete step-by-step production deployment guide.

---

### Option 2: Run Locally with Docker Compose

```bash
# 1. Clone and create your local environment file
git clone https://github.com/yeartwothousandfive/mythos-library.git
cd mythos-library
cp .env.example .env

# 2. Start PHP 8.3 + MariaDB
docker compose up -d --build

# 3. Generate your 6-digit PIN hash and APP_KEY, then copy them into .env
docker compose exec app php bin/hash-pin.php
docker compose up -d

# 4. Run database migrations
docker compose exec app php bin/migrate.php
```

Open **http://localhost:8080** and unlock with your 6-digit PIN.

For running directly with local PHP 8.3+ without Docker, see [docs/SETUP_LOCAL.md](docs/SETUP_LOCAL.md).

---

### Running Tests & Preflight Checks

```bash
# Run the automated test suite
php tests/run.php

# Verify configuration & environment readiness
php bin/preflight.php
```

(Or prefix with `docker compose exec app` when using Docker Compose.)

---

## Documentation

- [Local Development Setup](docs/SETUP_LOCAL.md)
- [Production Deployment (Render + TiDB Cloud + Cloudflare R2)](docs/DEPLOY_PRODUCTION.md)
- [Cloudflare R2 Private Bucket & CORS Setup](docs/R2_SETUP.md)
- [Backup, Verification & Disaster Recovery Runbook](docs/BACKUP_RESTORE.md)
- [Security Architecture & Hardening Checklist](docs/SECURITY_HARDENING.md)
- [Creating or Resetting Your 6-Digit PIN](docs/PIN_RESET.md)

---

## Optional: Telegram Bot Ingestion

Forward ebook files (`EPUB`, `PDF`, `CBZ`, `CBR`, `MOBI`, `TXT` — up to Telegram's **20 MB** Bot API download cap) directly to your private Telegram bot to extract metadata & covers, deduplicate via SHA-256, and upload them to Mythos Library automatically.

### Setup
1. Create a bot with `@BotFather` in Telegram (`/newbot`) and copy the token into `TELEGRAM_BOT_TOKEN`.
2. Get your numeric Telegram user ID (e.g. via `@userinfobot`) and set `TELEGRAM_ALLOWED_USER_ID` (supports comma-separated IDs; all other users and group chats are silently ignored).
3. *(Optional)* Set `TELEGRAM_WEBHOOK_SECRET` (`[A-Za-z0-9_-]`, 1–256 chars), or leave it blank to automatically derive a strong secret from `APP_KEY`.
4. Open **System & Backup** (`/system`) in Mythos Library and click **Register Webhook** (or run `php bin/telegram-webhook.php register`).

### Usage & Commands
- **Forward any supported book** (files > 20 MB receive a direct link to `/manage` for direct-to-R2 web upload).
- **Optional captions**: Add `#tags` (e.g. `#scifi #space_opera`) and/or `status:reading`, `status:paused`, `status:finished`.
- **Bot commands**: `/status` (library count & storage usage), `/search <query>` (check if you already own a book), and `/help`.
- **CLI management**: `php bin/telegram-webhook.php status|register|remove`.

---

## Troubleshooting

- **First page load or first Telegram forward is slow on Render Free**: Render's free tier sleeps containers after ~15 minutes of inactivity (~30–50s cold start). Refresh once to wake it up. Telegram automatically retries webhook deliveries, and Mythos deduplicates by SHA-256 so retries never create duplicate books.
- **Browser upload fails with CORS or `403` error**: Verify your Cloudflare R2 bucket's CORS rule allows your exact `APP_URL` origin with `PUT`, `GET`, and `HEAD` (see [docs/R2_SETUP.md](docs/R2_SETUP.md)), and confirm `R2_ENDPOINT` is `https://<account-id>.r2.cloudflarestorage.com` (without appending the bucket name).
- **Database TLS / connection error on TiDB Cloud**: Ensure `DB_PORT=4000` and `DB_SSL_CA=/etc/ssl/certs/ca-certificates.crt` (or `auto`), and run `php bin/preflight.php` to verify connectivity and migrations.
- **Telegram bot does not reply when forwarding a file**: Open `/system` → **Check Bot Status** and click **Register Webhook**. Make sure `APP_URL` uses `https://`, `TELEGRAM_ALLOWED_USER_ID` is your numeric ID (not `@username`), and you're messaging the bot in a private chat (group chats are ignored).
- **Telegram rejects a file over 20 MB**: Standard Telegram bots have a hard 20 MB download limit. Use the web upload link in the bot's reply (`/manage`) to upload files up to 200 MB directly to R2.
- **Locked out or forgot your 6-digit PIN**: Wait for the progressive lockout window to clear, or generate a new hash locally via `php bin/hash-pin.php` and update `PIN_HASH_B64` (see [docs/PIN_RESET.md](docs/PIN_RESET.md)).

---

## FAQ

**Is my library really private if this repository is public?**
Yes. The repository contains only the application source code. Your PIN hash, `APP_KEY`, database records, and ebook files live strictly in your own host environment variables, TiDB database, and private Cloudflare R2 bucket.

**Can I run Mythos Library for $0/month?**
Yes. Render Free Web Service, TiDB Cloud Starter (5 GiB), and Cloudflare R2 (10 GB storage, zero egress fees) all offer free tiers — enough for thousands of EPUBs without running a home server or NAS.

**Which ebook and comic formats are supported?**
`EPUB`, `PDF`, `CBZ`, `CBR`, `MOBI/AZW3`, and `TXT`. All except `CBR` (RAR-compressed archives, which provide download and conversion guidance) can be read directly inside the built-in web readers.

**What is the maximum file size per book?**
Up to **200 MB** by default (configurable via `MAX_UPLOAD_MB`) when uploading through the web app (direct browser-to-R2 presigned `PUT`), and up to **20 MB** when forwarding through the Telegram bot (Telegram Bot API limit).

**Can I read books offline?**
Yes. Open any book's detail page and tap **Pin Offline** to save it locally in that browser's IndexedDB cache. Reading progress queues offline and syncs automatically once you're back online, and you can wipe all offline data with one tap from `/system`.

**Can I export my books and notes if I ever switch tools?**
Yes — there is zero lock-in. Your original unmodified book files sit cleanly in your own R2 bucket, every book's highlights and notes export as clean Markdown (`.md`), and `/system` exports a SHA-256-verified `.json.gz` snapshot of your entire library database.

---

## Third-Party Libraries

Mythos Library self-hosts the following open-source reader engines in `public/assets/vendor/`:

- **[foliate-js](https://github.com/johnfactotum/foliate-js)** — MIT License ([license](public/assets/vendor/foliate-js/LICENSE))
- **[Mozilla PDF.js](https://github.com/mozilla/pdf.js)** — Apache License 2.0 ([license](public/assets/vendor/pdfjs/LICENSE))

---

## Contributing & Security

- Contributions are welcome! Please read [CONTRIBUTING.md](CONTRIBUTING.md) before opening a pull request.
- To report a security issue privately, see [SECURITY.md](SECURITY.md).

## License

This project is open source and licensed under the [MIT License](LICENSE).
