# Security Architecture & Production Hardening Checklist

Mythos Library is engineered for **single-user private access** with defense-in-depth across authentication, transport, browser isolation, file validation, database queries, and container packaging.

---

## 1. Authentication & Session Protection

- **6-Digit PIN Hash (`PIN_HASH_B64`)**: Never stored in plaintext and never stored in the database. Verified with Argon2id (`PASSWORD_ARGON2ID`) via `password_verify()`, Base64-encoded in environment variables to avoid `$` expansion bugs.
- **Global DB-Backed Progressive Lockout (`auth_attempts`)**: Persists across Render container restarts and sleeps:
  - 5–9 failed attempts → **5 minute** lockout
  - 10–14 failed attempts → **30 minute** lockout
  - 15+ failed attempts → **2 hour** lockout
  - Randomized 150–350 ms delay on every invalid attempt.
- **Session Fixation & CSRF Defense**:
  - `session_regenerate_id(true)` and CSRF token rotation on every successful unlock.
  - Constant-time `hash_equals()` verification on every mutating `POST` and JSON API route.
  - Strict ephemeral session cookies (`lifetime=0`, `HttpOnly`, `SameSite=Lax`, `Secure` in production/HTTPS).
- **Automatic Privacy Lock**:
  - `visibilitychange` + `pagehide` immediately display an opaque privacy curtain, notify sibling tabs via `BroadcastChannel` (with `localStorage` fallback), and send a CSRF-authenticated `/lock` request that destroys the server-side DB session.
  - Fail-closed return: returning to a locked tab confirms `POST /lock` completion (retrying automatically when offline/recovered) before redirecting to the PIN screen, preventing a dropped beacon from bouncing back unlocked.
  - `pageshow` (`event.persisted`) triggers a server-side lock and blocks BFCache exposure of private views.
  - Foregrounded-idle auto-lock + server-side idle expiry (`SESSION_IDLE_MINUTES`, default 15 min): `/heartbeat` only extends the session after real user interaction (including inside reader iframes), so an untouched visible tab auto-locks on schedule.
- **Open Redirect Protection**: `Auth::sanitizeNextPath()` rejects external URLs, protocol-relative paths (`//evil.com`), control characters, and auth endpoints.

---

## 2. Transport, Headers & Search Engine Privacy

- **HTTPS Enforcement**: In `APP_ENV=production` (`FORCE_HTTPS=true`), plain HTTP requests (except Render's internal `/health` probe) are permanently redirected (`301`) to HTTPS.
- **Strict HTTP Security Headers** (emitted on every PHP response in `src/Core/Response.php`):
  - `Strict-Transport-Security: max-age=31536000; includeSubDomains` (production HTTPS)
  - `Content-Security-Policy` blocking inline scripts (`script-src 'self'`), disallowing external framing (`frame-ancestors 'none'`, `'self'` only for reader's own `blob:` frames), and scoping `connect-src` strictly to `'self'` plus the configured R2 origin.
  - `X-Frame-Options: DENY`
  - `X-Content-Type-Options: nosniff`
  - `Referrer-Policy: no-referrer`
  - `Permissions-Policy: camera=(), microphone=(), geolocation=()`
  - `Cross-Origin-Opener-Policy: same-origin` & `Cross-Origin-Resource-Policy: same-origin`
  - `X-Robots-Tag: noindex, nofollow, noarchive` + `Cache-Control: no-store, no-cache, must-revalidate, private` on all private pages/API responses.
- **Crawler Blocking**: `public/robots.txt` disallows all crawling (`Disallow: /`) and Apache adds `X-Robots-Tag` on static assets as well.
- **Privacy-Safe Service Worker (`public/sw.js`)**: Caches **only** `/assets/` and `/icons/` — never HTML pages, book files, covers, or API responses.

---

## 3. Private Storage & Upload Validation

- **Private Cloudflare R2 Bucket**: Zero public access; all uploads and downloads use short-lived AWS SigV4 presigned URLs (`PUT` 15 min, `GET` 5 min) or authenticated server proxies (`/books/{id}/cover`, `/books/{id}/files/{fileId}/raw`).
- **No Ephemeral Disk Fallback in Production**: `StorageFactory` refuses local storage when `APP_ENV=production`.
- **Allowlisted Formats & Magic-Byte Inspection**: Only `EPUB`, `PDF`, `CBZ`, `CBR`, `MOBI`, `TXT` are permitted. Every completed upload has its header bytes fetched via HTTP `Range` read and validated against binary signatures; mismatched files are immediately deleted from R2.
- **XSS-Safe Covers & Archives**:
  - Covers allow raster images (`JPEG`, `PNG`, `WebP`, `GIF`) only — SVG uploads are explicitly blocked.
  - EPUB/CBZ metadata extraction uses `LIBXML_NONET` (XXE-safe) and zip-bomb uncompressed-size guards.
- **Storage Quota Cap**: Enforced server-side before issuing presigned `PUT` URLs and re-verified against actual uploaded size (`R2_MAX_STORAGE_BYTES`, default 9.5 GB).

---

## 4. Database & Container Hardening

- **Prepared Statements Everywhere**: `PDO::ATTR_EMULATE_PREPARES => false` and parameterized queries across all repositories; `LIKE` wildcards (`%`, `_`, `\`) escaped safely; `BackupService` enforces an explicit table & column allowlist.
- **TiDB TLS Verification**: `PDO::MYSQL_ATTR_SSL_CA` + `PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true`, UTC session timezone, and cold-start retry loop.
- **Hardened Docker Image**:
  - `.dockerignore` prevents `.env`, `.git`, `storage/`, and `tests/` from ever entering production image layers.
  - Application source owned by `root:www-data` with read-only group permissions (`g=rX,o=`) so the web worker cannot modify PHP source code.
  - `ServerTokens Prod`, `ServerSignature Off`, `expose_php = Off`, `display_errors = Off`, `allow_url_include = Off`.
  - Error logs never print PINs, session IDs, or secrets.

---

## 5. Pre-Launch Verification Command

Before going live (or after any configuration change), verify readiness via CLI or `/system`:

```bash
php bin/preflight.php --live-r2
```
