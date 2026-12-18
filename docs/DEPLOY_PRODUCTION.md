# Production Deployment Guide — Render + TiDB Cloud Starter + Cloudflare R2

This guide walks through deploying **Mythos Library** to production on **Render (Docker Web Service)** backed by **TiDB Cloud Starter** (MySQL 8.0 TLS) and a **private Cloudflare R2** object storage bucket — designed to run cleanly within free-tier limits with zero public file exposure.

---

## Architecture Overview

| Layer | Provider | Role |
|---|---|---|
| **Web App** | Render Web Service (`Dockerfile`) | PHP 8.3 + Apache, stateless container, ephemeral disk |
| **Database** | TiDB Cloud Starter | Catalog, sessions, rate-limit lockouts, reading progress, annotations, statistics |
| **Object Storage** | Cloudflare R2 (Private Bucket) | Ebooks (`books/...`) and cover images (`covers/...`) via SigV4 presigned URLs |

> Because Render containers use ephemeral disk, Mythos Library stores **sessions**, **lockout state**, **catalog metadata**, and **annotations** in TiDB Cloud, and stores **book files & covers** strictly in private Cloudflare R2. Local disk fallback is automatically disabled whenever `APP_ENV=production`.

---

## Step 1 — Set Up TiDB Cloud Starter

1. Create a free **TiDB Cloud Starter** cluster at [tidbcloud.com](https://tidbcloud.com/).
2. Pick the cloud region closest to your chosen Render region (e.g. `us-east-1` / Oregon / Singapore) to minimize query latency.
3. Open your cluster → **Connect**:
   - Generate and save a strong SQL password.
   - Note the connection parameters:
     - **Host** (`gateway01.<region>.prod.aws.tidbcloud.com`)
     - **Port** (`4000`)
     - **User** (`<prefix>.root` or a dedicated least-privilege SQL user)
4. Open the **SQL Editor** in TiDB Cloud and create the database:
   ```sql
   CREATE DATABASE IF NOT EXISTS mythos_library
     CHARACTER SET utf8mb4
     COLLATE utf8mb4_unicode_ci;
   ```
5. TLS is required by TiDB Cloud Starter. Inside our Docker image (`php:8.3-apache` with `ca-certificates`), the system CA bundle is at `/etc/ssl/certs/ca-certificates.crt`. Set `DB_SSL_CA=/etc/ssl/certs/ca-certificates.crt` (Mythos also auto-detects this bundle when `DB_PORT=4000`).

---

## Step 2 — Set Up Private Cloudflare R2 Bucket

Follow [docs/R2_SETUP.md](R2_SETUP.md) to:
1. Create a **private** R2 bucket (keep **Public Access disabled** and do not enable `r2.dev`).
2. Create an R2 S3 API Token scoped strictly to **Object Read & Write** on that single bucket.
3. Configure the bucket's **CORS Policy** with your exact production Render origin (e.g. `https://mythos-library.onrender.com`), allowing `PUT`, `GET`, `HEAD` and exposing `ETag`, `Content-Length`, `Content-Range`.
   - Remove `http://localhost:8080` from production CORS if you don't upload to the production bucket from localhost.

---

## Step 3 — Generate Your 6-Digit PIN Hash & `APP_KEY`

Run the local helper (never commit the output to git):

```bash
php bin/hash-pin.php
```

Keep the printed `PIN_HASH_B64=...` and `APP_KEY=...` values ready for Render's Environment dashboard.

---

## Step 4 — Deploy to Render

### Option A: One-Click Blueprint (`render.yaml` — Recommended)

1. Fork this repository (public or private) — or deploy directly from the upstream GitHub repository. Never commit `.env` or secrets; all credentials are supplied securely through Render's environment variables.
2. In the [Render Dashboard](https://dashboard.render.com/), click **New +** → **Blueprint**.
3. Select your repository. Render detects `render.yaml` automatically (`runtime: docker`, `healthCheckPath: /health`, `AUTO_MIGRATE=true`, `FORCE_HTTPS=true`).
4. Fill in every secret prompted by the Blueprint form:
   - `APP_URL`: `https://<your-service-name>.onrender.com` (no trailing slash)
   - `APP_KEY`: 64-char hex key from Step 3
   - `PIN_HASH_B64`: Base64 Argon2id hash from Step 3
   - `DB_HOST`, `DB_USER`, `DB_PASS`: TiDB Cloud Starter credentials
   - `R2_ENDPOINT`, `R2_BUCKET`, `R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY`: Private R2 credentials
5. Click **Apply** to build and start the container.

### Option B: Manual Docker Web Service

1. In Render, click **New +** → **Web Service** → connect your repository.
2. Set:
   - **Language / Runtime:** `Docker`
   - **Dockerfile Path:** `./Dockerfile`
   - **Health Check Path:** `/health`
3. Under **Environment**, add all variables from `.env.example` with `APP_ENV=production`, `FORCE_HTTPS=true`, `AUTO_MIGRATE=true`, `DB_PORT=4000`, and `DB_SSL_CA=/etc/ssl/certs/ca-certificates.crt`.
4. Click **Deploy Web Service**.

### Automatic Migrations on Boot

With `AUTO_MIGRATE=true`, `docker/entrypoint.sh` runs `php bin/migrate.php` before starting Apache. Migrations are tracked in `schema_migrations` and are 100% idempotent — subsequent restarts skip already-applied migrations in milliseconds. This ensures seamless upgrades even on Render's Free plan (which does not include Pre-Deploy Commands or interactive Shell).

---

## Step 5 — Post-Deploy Verification Checklist

Once Render reports **Live**, verify every layer:

1. **Public Health Endpoint**:
   ```bash
   curl -i https://<your-app>.onrender.com/health
   ```
   Expect `HTTP/2 200` with `{"status":"ok"}`, `Strict-Transport-Security`, `X-Robots-Tag: noindex, nofollow, noarchive`, and `X-Frame-Options: DENY`.
2. **Private Route Enforcement**:
   - Visit `/library`, `/manage`, `/stats`, `/system` while logged out → every route must immediately redirect (`302`) to the 6-digit PIN lock screen (`/`).
   - `GET /robots.txt` returns `Disallow: /`.
3. **Unlock & Check `/system`**:
   - Unlock with your 6-digit PIN and open **System & Backup** (`/system`).
   - Confirm every item in the **Production Readiness Checklist** shows **Pass** (PHP 8.3+, Argon2id PIN, strong `APP_KEY`, HTTPS/HSTS, TiDB TLS encrypted, all migrations applied, Cloudflare R2 configured).
4. **End-to-End Upload & Reader Test**:
   - Upload a small `.epub` or `.pdf` in `/manage` — verify direct browser-to-R2 `PUT` succeeds, metadata/cover extract, and the built-in reader opens cleanly.
5. **Auto-Lock Privacy Test**:
   - Switch to another browser tab and come back — confirm the privacy curtain appears and you are redirected back to the PIN screen.
6. **Backup & Storage Audit Verification**:
   - On `/system`, click **Run Storage Audit** → confirm `Missing Objects: 0` and `Orphaned Objects: 0`.
   - Click **Download Compressed (.json.gz)** and immediately upload it into **Verify Integrity** → confirm **Backup Verified Cleanly**.

---

## Free-Tier Operational Notes

- **Render Free Cold Starts**: Free Web Services spin down after ~15 minutes of inactivity. The first request after sleep takes ~20–40 seconds to wake the container; `Database::connect()` also includes an automatic connection retry loop to absorb TiDB Cloud Starter scale-to-zero wake-ups cleanly.
- **Cloudflare R2 Free Tier (10 GB / Zero Egress)**:
  - Mythos enforces `R2_MAX_STORAGE_BYTES=10200547328` (9.5 GB) by default so uploads never accidentally exceed the 10 GB free storage allowance.
  - Reading and downloading books from R2 incurs **$0 egress fees**.
- **PIN Rotation**: To change your 6-digit PIN at any time, follow [docs/PIN_RESET.md](PIN_RESET.md).
- **Backups**: Follow [docs/BACKUP_RESTORE.md](BACKUP_RESTORE.md) to schedule regular database snapshots and private R2 mirrors.
