# Backup, Verification & Disaster Recovery Runbook

Mythos Library splits persistent state into two cleanly separated layers:
1. **Database (TiDB Cloud Starter)** — Books metadata, authors, series, genres, tags, collections, file manifests, reading progress, bookmarks, highlights, notes, reading history, and app settings.
2. **Object Storage (Cloudflare R2)** — Binary book files (`books/...`) and cover images (`covers/...`).

Backing up both layers and periodically verifying restores guarantees your entire library can be rebuilt from scratch on a fresh database and bucket in minutes.

---

## 1. Database Snapshots (Catalog, Progress, Annotations & Stats)

Mythos exports a **self-verifying JSON snapshot** (`mythos-library-backup-v1`) covering all 18 user-data tables with a **SHA-256 integrity digest** (and optional keyed HMAC-SHA256) plus an **R2 object manifest**. Ephemeral sessions (`sessions`), lockout counters (`auth_attempts`), rate limits (`rate_limits`), audit logs (`audit_logs`), and environment secrets (`PIN_HASH_B64`, `APP_KEY`, `DB_PASS`, `R2_*`) are **never** included.

### Option A: One-Click Web UI (`/system`)
1. Unlock Mythos Library and open **System & Backup** (`/system`).
2. Click **Download Compressed (.json.gz)** (or **Download Plain JSON**).
3. Store the downloaded file safely in an encrypted personal backup folder (local disk, encrypted USB, or separate cloud drive).

### Option B: CLI Export (`bin/backup.php`)
From any trusted machine with `.env` pointing to TiDB Cloud (or inside Docker):

```bash
# Export a compressed, self-verified snapshot locally
php bin/backup.php --output=./backups/mythos-$(date -u +%Y%m%d-%H%M%S).json.gz

# Optional: also upload a private copy into R2 under backups/
php bin/backup.php --output=./backups/mythos-latest.json.gz --upload-r2
```

---

## 2. Private Cloudflare R2 Object Backups (`rclone`)

Because book files and covers live in Cloudflare R2, mirror the bucket periodically to a local drive or secondary private storage using [rclone](https://rclone.org/).

### Configure an `rclone` remote (one-time)
Create or edit `~/.config/rclone/rclone.conf`:

```ini
[mythos-r2]
type = s3
provider = Cloudflare
access_key_id = YOUR_R2_ACCESS_KEY_ID
secret_access_key = YOUR_R2_SECRET_ACCESS_KEY
endpoint = https://<your-account-id>.r2.cloudflarestorage.com
acl = private
no_check_bucket = true
```

### Mirror R2 to local backup storage
```bash
# Sync books and covers from R2 to a local backup directory (dry-run first!)
rclone sync mythos-r2:mythos-library-private/books  ./r2-backup/books  --dry-run
rclone sync mythos-r2:mythos-library-private/covers ./r2-backup/covers --dry-run

# Run real mirror
rclone sync mythos-r2:mythos-library-private/books  ./r2-backup/books  --progress
rclone sync mythos-r2:mythos-library-private/covers ./r2-backup/covers --progress
```

---

## 3. Verifying Backups (Non-Destructive Drill)

Never trust an untested backup. Verify snapshots routinely without touching your live database:

### Via Web UI (`/system`)
Upload your `.json.gz` file in **Verify a Backup File (Read-Only)**. Mythos checks:
- Format version (`mythos-library-backup-v1`)
- SHA-256 integrity digest (detects corruption or partial downloads)
- Presence of all 18 tables
- Foreign-key referential integrity across every book, file, collection, progress, annotation, and session row

### Via CLI (`bin/restore.php`)
```bash
# Pure offline verification (no database required)
php bin/restore.php --file=./backups/mythos-latest.json.gz --verify-only

# Dry-run verification against the configured database (writes nothing)
php bin/restore.php --file=./backups/mythos-latest.json.gz --dry-run
```

---

## 4. Storage Integrity Audit & Orphan Cleanup

If a browser tab closes mid-upload before `/api/uploads/complete` runs, an unreferenced file could occasionally remain in R2. Audit and clean safely:

### Via Web UI (`/system`)
- Click **Run Storage Audit** to inspect matched, missing, and orphaned objects.
- Click **Prune Old Orphans (>1h)** to remove unreferenced objects under `books/` and `covers/` older than 1 hour (protecting any upload currently in progress; `backups/` is never touched).

### Via CLI (`bin/storage-audit.php`)
```bash
# Read-only integrity audit
php bin/storage-audit.php

# Prune unreferenced objects older than 1 hour (3600 seconds)
php bin/storage-audit.php --prune-orphans --min-age=3600
```

---

## 5. Full Disaster Recovery Procedure

To rebuild Mythos Library from scratch on a brand-new TiDB Cloud cluster, fresh R2 bucket, and fresh Render service:

1. **Provision Infrastructure**:
   - Create a fresh TiDB Cloud Starter database and private R2 bucket.
   - Deploy Mythos Library on Render with `AUTO_MIGRATE=true` (creates all tables cleanly).
2. **Restore R2 Objects** (if rebuilding R2):
   ```bash
   rclone copy ./r2-backup/books  mythos-r2:new-bucket-name/books  --progress
   rclone copy ./r2-backup/covers mythos-r2:new-bucket-name/covers --progress
   ```
3. **Restore Database Snapshot**:
   - **Web UI**: Unlock Mythos → `/system` → **Atomic Database Restore** → upload your `.json.gz` snapshot, check confirmation, type `RESTORE`, and click **Verify & Restore Database**.
   - **CLI**:
     ```bash
     php bin/restore.php --file=./backups/mythos-latest.json.gz --apply --yes --verify-storage
     ```
4. **Confirm Integrity**:
   - Run `php bin/preflight.php --live-r2` (or check `/system`) and verify **0 missing objects**, accurate book/annotation counts, and readable books in the built-in reader.
