# Contributing to Mythos Library

Thank you for your interest in contributing to **Mythos Library**!

## Guiding Principles

- **Zero runtime PHP dependencies**: The backend intentionally runs on standard PHP 8.3+ extensions (`pdo_mysql`, `zip`, `json`, `opcache`) without external Composer packages. Keep core code lightweight, readable, and dependency-free.
- **Privacy & security first**: Never bypass authentication, CSRF verification, CSP headers, magic-byte upload checks, or prepared SQL statements. Never commit `.env`, real PIN hashes, API tokens, or personal data.
- **Self-hosted & free-tier friendly**: Features should work cleanly on stateless Docker containers (e.g., Render Free tier), MySQL 8 / MariaDB / TiDB Cloud Starter, and private Cloudflare R2 buckets.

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
   Or inside Docker:
   ```bash
   docker compose exec app php tests/run.php
   ```

## Submitting a Pull Request

1. Create a focused branch from `main` (e.g., `fix/reader-scroll-offset` or `feat/opds-export`).
2. Keep commits clear and scoped to one change.
3. Add or update assertions in `tests/run.php` for any new behavior or bug fixes, and verify all tests pass (`0 failed`).
4. Ensure no inline `<script>` or `<style>` blocks violate the strict Content-Security-Policy.
5. Open a Pull Request describing what changed, why, and how it was tested.

## Reporting Bugs & Feature Ideas

- Open a GitHub Issue with reproduction steps, environment details (Docker/Render/local PHP version, browser/device), and relevant logs (with secrets redacted).
- For security vulnerabilities, please follow [SECURITY.md](SECURITY.md) instead of opening a public issue.
