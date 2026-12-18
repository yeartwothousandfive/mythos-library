# Local Development Setup — Mythos Library

Follow these steps to run **Mythos Library** locally on your computer.

## Option A: Using Docker Compose (Recommended — Easiest)

You only need [Docker Desktop](https://www.docker.com/products/docker-desktop/) (or Docker Engine + Compose) installed.

### 1. Create your local `.env` file
Copy the template file:

```bash
cp .env.example .env
```

> Never commit `.env` to GitHub. It is already listed in `.gitignore`.

### 2. Start the PHP app and local MariaDB database
```bash
docker compose up -d --build
```

### 3. Generate your 6-digit PIN hash and `APP_KEY`
Run the built-in helper inside the running app container:

```bash
docker compose exec app php bin/hash-pin.php
```

Enter your chosen **6-digit PIN** twice. Copy the printed `PIN_HASH_B64=...` and `APP_KEY=...` lines into your `.env` file, then restart the app container so it picks them up:

```bash
docker compose up -d
```

### 4. Run database migrations
Create all required tables in your local database:

```bash
docker compose exec app php bin/migrate.php
```

### 5. Open Mythos Library
Visit **http://localhost:8080** in your browser and unlock with your 6-digit PIN.

### 6. Run the automated test suite & preflight check
```bash
docker compose exec app php tests/run.php
docker compose exec app php bin/preflight.php
```

---

## Option B: Running Directly with Local PHP 8.3+

If you have PHP 8.3+ and a MySQL/MariaDB or TiDB Cloud Starter database ready:

1. Copy `.env.example` to `.env` and fill in your `DB_*` settings.
   - For **TiDB Cloud Starter**, set `DB_PORT=4000` and `DB_SSL_CA=/etc/ssl/certs/ca-certificates.crt` (or the path to your system's CA certificates bundle).
2. Generate your PIN hash and app key:
   ```bash
   php bin/hash-pin.php
   ```
   Paste `PIN_HASH_B64` and `APP_KEY` into `.env`.
3. Apply migrations:
   ```bash
   php bin/migrate.php
   ```
4. Start PHP's built-in development server (pointing strictly at `public/` with the dev router for exact MIME types):
   ```bash
   php -S 127.0.0.1:8080 -t public bin/dev-router.php
   ```
5. Run tests & preflight check:
   ```bash
   php tests/run.php
   php bin/preflight.php
   ```
