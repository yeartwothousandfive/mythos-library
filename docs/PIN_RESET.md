# 6-Digit PIN Setup & Reset Procedure

Mythos Library is a single-user application and does **not** use email or SMTP for PIN resets. Instead, your PIN is verified against a secure **Argon2id hash** stored in a private environment variable (`PIN_HASH_B64`).

## Why `PIN_HASH_B64` Is Base64-Encoded
Argon2id hashes contain `$` characters (for example, `$argon2id$v=19$...`). Some `.env` parsers and hosting dashboards treat `$` as variable substitution. Base64-encoding the hash avoids escaping bugs while keeping the hash completely safe to paste.

---

## How to Change or Reset Your 6-Digit PIN

### Step 1: Generate a new PIN hash
Run the helper script locally (or inside Docker):

```bash
php bin/hash-pin.php
```

*(With Docker Compose: `docker compose exec app php bin/hash-pin.php`)*

Enter your new **6-digit PIN** twice. The tool prints a new `PIN_HASH_B64=...` line.
- Your plain PIN is never saved or logged.
- Keep your existing `APP_KEY` unchanged unless you also want to rotate it.

### Step 2: Update the environment variable
- **Local development:** Replace `PIN_HASH_B64=...` in your local `.env` file (never commit `.env` to GitHub).
- **Production on Render:**
  1. Open your **Render Dashboard** and select your **Mythos Library** web service.
  2. Go to **Environment**.
  3. Edit `PIN_HASH_B64` and paste the new Base64 value.
  4. Click **Save Changes**. Render will automatically restart the service with the new PIN.

### Step 3: Clear an active lockout (only if needed)
If you accidentally triggered a temporary lockout before resetting your PIN, wait for the timer to expire—or reset the single lockout row directly in your TiDB Cloud SQL Editor:

```sql
UPDATE auth_attempts SET failed_count = 0, locked_until = NULL WHERE id = 1;
```
