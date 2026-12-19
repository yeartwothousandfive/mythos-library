# Contributing to Mythos Library

Thank you for your interest in contributing to **Mythos Library**!

## Guiding Principles

- **Zero runtime PHP dependencies & no JS build step**: The backend intentionally runs on standard PHP 8.3+ extensions (`pdo_mysql`, `zip`, `json`, `opcache`) without external Composer packages, and the frontend uses native ES modules + CSS imports. Keep core code lightweight, readable, and dependency-free.
- **Privacy & security first**: Never bypass authentication, router-level CSRF verification, CSP headers, magic-byte upload checks, or prepared SQL statements. Never commit `.env`, real PIN hashes, API tokens, or personal data.
- **Self-hosted & free-tier friendly**: Features should work cleanly on stateless Docker containers (e.g., Render Free tier), MySQL 8 / MariaDB / TiDB Cloud Starter (`ONLY_FULL_GROUP_BY` enabled), and private Cloudflare R2 buckets.

## Architecture Quick Map

- **Routing & wiring**: All controllers and HTTP routes are registered in one place: `src/Core/App.php` (shared by `public/index.php` and `tests/bootstrap.php`).
- **Auth & CSRF by default**: `src/Core/Router.php` enforces authentication on all private routes and CSRF verification on all `POST`/`PUT` routes by default (opt-outs require explicit `requireCsrf: false` and are audited by `tests/suites/02_lifecycle_and_readers.php`).
- **Database migrations**: SQL files live in `database/migrations/` and are executed by `src/Core/Migrator.php` (CLI wrapper: `bin/migrate.php`).
- **Frontend modules**:
  - Reader JS is split into native ES modules under `public/assets/js/reader/` (`dom.js`, `chrome.js`, `progress.js`, `annotations.js`, `app.js`, plus format engines).
  - Core CSS is split by domain under `public/assets/css/parts/` and imported in cascade order by `public/assets/css/app.css`.
  - Vendored libraries (`pdfjs`, `foliate-js`) and local patches are tracked in `public/assets/vendor/VERSIONS.md`.

## Local Development Setup

1. Fork and clone the repository:
   ```bash
   git clone https://github.com/yeartwothousandfive/mythos-library.git
   cd mythos-library
   ```
2. Follow [docs/SETUP_LOCAL.md](docs/SETUP_LOCAL.md) to configure `.env` and start the app via Docker Compose or local PHP 8.3+.
3. Run the automated test suite before and after making changes:
   ```bash
   php tests/run.php
   ```
   You can run a single suite by filename fragment (e.g. `php tests/run.php 01` or `php tests/run.php telegram`), or run against a real MySQL 8 database:
   ```bash
   TEST_DB_DSN="mysql:host=127.0.0.1;port=3306;dbname=mythos_test;charset=utf8mb4" \
   TEST_DB_USER=root TEST_DB_PASS=secret php tests/run.php
   ```

## Submitting a Pull Request

1. Create a focused branch from `main` (e.g., `fix/reader-scroll-offset` or `feat/opds-export`).
2. Keep commits clear and scoped to one change.
3. Add or update assertions in `tests/suites/` for any new behavior or bug fixes, and verify all tests pass (`0 failed`).
4. Ensure no inline `<script>` or `style=` attributes violate the strict Content-Security-Policy (CI checks this automatically).
5. Open a Pull Request describing what changed, why, and how it was tested.

## Reporting Bugs & Feature Ideas

- Open a GitHub Issue with reproduction steps, environment details (Docker/Render/local PHP version, browser/device), and relevant logs (with secrets redacted).
- For security vulnerabilities, please follow [SECURITY.md](SECURITY.md) instead of opening a public issue.
