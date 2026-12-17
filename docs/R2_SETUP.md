# Cloudflare R2 Private Storage Setup — Mythos Library

Mythos Library stores all ebook files and book covers in a **private** Cloudflare R2 bucket (no public access / no public R2.dev domain). Large book files upload directly from your browser to R2 using short-lived AWS SigV4 presigned `PUT` URLs, keeping server RAM usage tiny on Render.

---

## 1. Create a Private R2 Bucket

1. Log in to the [Cloudflare Dashboard](https://dash.cloudflare.com/) and open **R2 Object Storage**.
2. Click **Create bucket** (for example: `mythos-library-private`).
3. Leave **Public Access** **disabled**.

---

## 2. Create an R2 S3 API Token

1. On the R2 overview page, click **Manage R2 API Tokens** → **Create API Token**.
2. Permissions: **Object Read & Write**.
3. Apply to specific bucket: select your bucket (`mythos-library-private`).
4. Copy the generated credentials:
   - **S3 Endpoint URL** (`https://<account-id>.r2.cloudflarestorage.com`)
   - **Access Key ID**
   - **Secret Access Key**

---

## 3. Configure Bucket CORS Policy (Required for Direct Browser Uploads)

Because your browser uploads files directly to R2 via presigned `PUT` URLs, configure the bucket's CORS policy:

1. Open your bucket → **Settings** → **CORS Policy** → **Add CORS policy**.
2. Paste the following JSON (replace the `AllowedOrigins` entries with your real Render URL and local dev URL):

```json
[
  {
    "AllowedOrigins": [
      "http://localhost:8080",
      "https://your-mythos-app.onrender.com"
    ],
    "AllowedMethods": [
      "PUT",
      "GET",
      "HEAD"
    ],
    "AllowedHeaders": [
      "content-type",
      "range"
    ],
    "ExposeHeaders": [
      "ETag",
      "Content-Length",
      "Content-Range"
    ],
    "MaxAgeSeconds": 3600
  }
]
```

---

## 4. Set Environment Variables

Add these to your local `.env` (or Render **Environment** tab in production):

```dotenv
R2_ENDPOINT=https://<your-account-id>.r2.cloudflarestorage.com
R2_BUCKET=mythos-library-private
R2_ACCESS_KEY_ID=<your-access-key-id>
R2_SECRET_ACCESS_KEY=<your-secret-access-key>

# Optional safety limits (defaults shown):
R2_MAX_STORAGE_BYTES=10200547328
MAX_UPLOAD_MB=200
```

> **Local Development Tip:** When `APP_ENV=local` and the `R2_*` variables are left blank, Mythos Library automatically uses a local development storage fallback under `storage/local/` (gitignored) with HMAC-signed `PUT` URLs so you can test the complete upload/cover/edit/delete flow before setting up R2. In production (`APP_ENV=production`), R2 is strictly required and ephemeral container disk is never used.
