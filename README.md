# Mythos Library

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)
[![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4.svg)](https://www.php.net/)
[![Docker Ready](https://img.shields.io/badge/Docker-Ready-2496ED.svg)](Dockerfile)

A self-hosted, open-source, **6-digit PIN-protected** personal library for reading, organizing, searching, and annotating ebooks and comics across desktop and mobile — built with plain PHP 8.3 (no runtime Composer packages) to run cleanly on free-tier cloud hosting.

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

Most self-hosted ebook servers target always-on NAS boxes or homelabs with mounted folders, large RAM footprints, and multi-user admin panels. **Mythos Library** is built as a lightweight, **cloud-first personal reading vault** for your phone, tablet, and desktop:

- **No NAS or Homelab Required**: Runs on stateless free-tier cloud services (**Render** + **TiDB Cloud Starter** + private **Cloudflare R2** with zero egress fees) — no home server, VPN, or local volumes.
- **Small Footprint**: Plain PHP 8.3 + vanilla JS/CSS with no runtime packages and no frontend build step; runs comfortably inside 512 MB containers (128 MB PHP memory limit).
- **Add Books From Anywhere**: Forward files to your optional **Telegram bot**, share from your phone's OS sheet via **PWA Web Share Target**, or upload up to 200 MB directly from browser to R2 via presigned `PUT`.
- **Mobile-First PWA**: Built-in readers with opt-in per-book **Pin Offline** (IndexedDB) and automatic cross-device resume — no external reader app required.

---

## Quick Start

### Option 1: Deploy to Render (Free Tier)

[![Deploy to Render](https://render.com/images/deploy-to-render-button.svg)](https://render.com/deploy?repo=https://github.com/yeartwothousandfive/mythos-library)

Uses [`render.yaml`](render.yaml) and [`Dockerfile`](Dockerfile) for **Render + TiDB Cloud Starter + Private Cloudflare R2**:

1. Create a free **TiDB Cloud Starter** database and a **private Cloudflare R2** bucket.
2. Generate your 6-digit PIN hash and `APP_KEY` locally:
   ```bash
   php bin/hash-pin.php
   ```
3. Click **Deploy to Render** above (or **Render Dashboard → New → Blueprint**), fill in `APP_URL`, `APP_KEY`, `PIN_HASH_B64`, `DB_*`, and `R2_*`, and click **Apply**.

See [docs/DEPLOY_PRODUCTION.md](docs/DEPLOY_PRODUCTION.md) for the full walkthrough.

### Option 2: Run Locally with Docker Compose

```bash
git clone https://github.com/yeartwothousandfive/mythos-library.git
cd mythos-library
cp .env.example .env

docker compose up -d --build
docker compose exec app php bin/hash-pin.php   # copy APP_KEY & PIN_HASH_B64 into .env
docker compose up -d
docker compose exec app php bin/migrate.php
```

Open **http://localhost:8080** and unlock with your 6-digit PIN. For native PHP 8.3+ without Docker, see [docs/SETUP_LOCAL.md](docs/SETUP_LOCAL.md).

### Tests & Preflight

```bash
php tests/run.php      # Automated test suite
php bin/preflight.php  # Environment & readiness checks
```

---

## Features

### Readers & PWA
- **EPUB, MOBI/AZW3 & CBZ** via self-hosted `foliate-js` (paginated/scrolled, swipe & tap zones, RTL manga mode, TOC).
- **PDF** via self-hosted Mozilla `PDF.js` (lazy page rendering, pinch/double-tap zoom, dark-mode inversion, outline).
- **TXT** with chapter detection, custom typography, and paragraph-level resume. *(Note: RAR-compressed `CBR` files show download/conversion guidance rather than in-browser rendering.)*
- **Cross-Device Sync & Offline Pinning**: Per-format saved positions with conflict-safe resume banner, synced themes (**Auto / Light / Sepia / Dark**), **Pin Offline** IndexedDB caching with queued progress sync, and 4-tab mobile PWA navigation.

### Upload, Metadata & Organization
- **Direct-to-R2 Upload Studio**: Single/batch uploads up to 200 MB (`MAX_UPLOAD_MB`), bulk actions (status, tags, series, delete), SHA-256 duplicate detection, magic-byte validation, and configurable storage caps (9.5 GB default for R2's 10 GB free tier).
- **Metadata & Covers**: Extracts EPUB OPF/covers, CBZ `ComicInfo.xml`/first page, MOBI headers, and client-rendered PDF page-1 covers, plus no-key **Online Metadata & Cover Lookup** (Open Library & Google Books).
- **Search & Browse**: Multi-word instant search (`/` shortcut), multi-facet filters, 8 sort modes, custom **Collections**, rule-based **Smart Shelves**, and **Series / Authors / Genres / Tags** hubs.

### Annotations, Stats & Backups
- **Bookmarks, Highlights & Notes**: 5 highlight colors, anchored notes, cross-library `/annotations` search, and Markdown (`.md`) export per book.
- **Reading History & Stats**: Active reading-time tracking (pauses when hidden/idle), streaks, and SVG activity charts (`/stats`, `/history`).
- **Backups & Storage Audits**: Export all 18 user-data tables as SHA-256-verified `.json.gz` snapshots, restore atomically, and audit/prune orphaned R2 objects via `/system` or CLI (`bin/backup.php`, `bin/restore.php`, `bin/storage-audit.php`).

---

## Architecture & Tech Stack

```mermaid
flowchart LR
    Browser["Browser / Mobile PWA"]
    Telegram["Telegram Bot (Optional)"]
    App["Mythos Library (PHP 8.3 + Apache)"]
    DB[("TiDB Cloud / MySQL 8")]
    R2[("Private Cloudflare R2")]
    Meta["Open Library / Google Books"]

    Browser -->|HTTPS + 6-Digit PIN Session| App
    Browser -->|Direct Presigned PUT / GET| R2
    Telegram -->|Webhook POST + Secret Token| App
    App -->|TLS SQL Queries| DB
    App -->|AWS SigV4| R2
    App -.->|Optional Metadata Lookup| Meta
```

| Layer | Technology | Notes |
|---|---|---|
| **Backend** | PHP 8.3 + Apache (Docker) | Zero runtime Composer deps; `pdo_mysql`, `zip`, `json`, `curl`, `opcache` |
| **Database** | MySQL 8 / MariaDB / TiDB Cloud | Normalized schema with idempotent migrations (`AUTO_MIGRATE=true`) |
| **Object Storage** | Cloudflare R2 (Private) | Pure PHP AWS SigV4; automatic local disk fallback in `APP_ENV=local` |
| **Frontend & Readers** | Vanilla JS, CSS, `foliate-js`, `PDF.js` | Self-hosted vendored reader engines; no build step |
| **Hosting** | Render (`render.yaml`) or any Docker host | Stateless container with `/health` check |

---

## How Security Works

- **PIN & Sessions**: Your 6-digit PIN is stored only as an **Argon2id** hash (`PIN_HASH_B64`) with progressive DB-backed lockouts (5 min → 30 min → 2 hr). Switching tabs or closing the browser triggers a privacy curtain and locks the session (with a 15-minute idle fallback).
- **Private Storage**: Your R2 bucket has zero public access; Mythos signs short-lived URLs only after checking your active session.
- **Hardened App**: Magic-byte upload validation, raster-only covers (SVG blocked), CSRF tokens on all writes, strict CSP (no inline scripts/styles), anti-bot/anti-AI headers (`X-Robots-Tag` + `robots.txt`), and read-only container app files.
- **Telegram Webhook**: Validates `X-Telegram-Bot-Api-Secret-Token` in constant time and silently ignores any message that isn't a private chat from `TELEGRAM_ALLOWED_USER_ID`.

Full details in [docs/SECURITY_HARDENING.md](docs/SECURITY_HARDENING.md).

---

## Optional: Telegram Bot

Forward `EPUB`, `PDF`, `CBZ`, `CBR`, `MOBI`, or `TXT` files (up to Telegram's **20 MB** Bot API cap) to your private bot to extract metadata/covers, deduplicate via SHA-256, and upload straight to R2.

1. Create a bot via `@BotFather` (`/newbot`) → set `TELEGRAM_BOT_TOKEN`.
2. Get your numeric user ID (e.g. `@userinfobot`) → set `TELEGRAM_ALLOWED_USER_ID` (comma-separated for multiple).
3. *(Optional)* Set `TELEGRAM_WEBHOOK_SECRET`, or leave blank to derive one automatically from `APP_KEY`.
4. Open **System & Backup** (`/system`) → **Register Webhook** (or run `php bin/telegram-webhook.php register`).

Captions support `#tags` (e.g. `#scifi #space_opera`) and `status:reading` / `status:paused` / `status:finished`. Built-in commands: `/status`, `/search <query>`, `/help`. Files > 20 MB get a direct link to `/manage`.

---

## Troubleshooting

- **Slow first load or first Telegram forward on Render Free**: Free containers sleep after ~15 minutes idle (~30–50s wake-up). Refresh once; Telegram retries webhooks automatically and Mythos deduplicates by SHA-256 so retries never create duplicates.
- **Browser upload fails with CORS or `403`**: Check that your R2 bucket CORS policy allows your exact `APP_URL` with `PUT`, `GET`, and `HEAD` ([docs/R2_SETUP.md](docs/R2_SETUP.md)), and that `R2_ENDPOINT` is `https://<account-id>.r2.cloudflarestorage.com` (without the bucket name).
- **TiDB TLS connection error**: Set `DB_PORT=4000` and `DB_SSL_CA=/etc/ssl/certs/ca-certificates.crt` (or `auto`), then run `php bin/preflight.php`.
- **Telegram bot doesn't reply**: Check `/system` → **Check Bot Status** and click **Register Webhook**. Confirm `APP_URL` uses `https://`, `TELEGRAM_ALLOWED_USER_ID` is numeric (not `@username`), and you're messaging in a private chat.
- **Locked out or forgot PIN**: Wait for the lockout window or generate a new `PIN_HASH_B64` with `php bin/hash-pin.php` ([docs/PIN_RESET.md](docs/PIN_RESET.md)).

---

## FAQ

**Is my library private if this repo is public?**
Yes. The repo holds only application code. Your PIN hash, `APP_KEY`, database rows, and books live solely in your own environment variables, database, and private R2 bucket.

**Can I run this for $0/month?**
Yes. Render Free, TiDB Cloud Starter (5 GiB), and Cloudflare R2 (10 GB, zero egress) all have free tiers that hold thousands of EPUBs.

**Can I leave Mythos later without losing data?**
Yes. Your unmodified book files sit in your own R2 bucket, annotations export as Markdown per book, and `/system` exports a `.json.gz` snapshot of the entire catalog.

---

## Documentation

- [Local Development Setup](docs/SETUP_LOCAL.md)
- [Production Deployment (Render + TiDB + R2)](docs/DEPLOY_PRODUCTION.md)
- [Cloudflare R2 Private Bucket & CORS Setup](docs/R2_SETUP.md)
- [Backup, Verification & Disaster Recovery](docs/BACKUP_RESTORE.md)
- [Security Architecture & Hardening](docs/SECURITY_HARDENING.md)
- [Creating or Resetting Your 6-Digit PIN](docs/PIN_RESET.md)

## Third-Party Libraries

Vendored in `public/assets/vendor/`:
- **[foliate-js](https://github.com/johnfactotum/foliate-js)** — MIT License ([license](public/assets/vendor/foliate-js/LICENSE))
- **[Mozilla PDF.js](https://github.com/mozilla/pdf.js)** — Apache License 2.0 ([license](public/assets/vendor/pdfjs/LICENSE))

## Contributing & Security

- Contributions welcome — see [CONTRIBUTING.md](CONTRIBUTING.md).
- Report security issues privately via [SECURITY.md](SECURITY.md).

## License

[MIT License](LICENSE)
