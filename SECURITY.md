# Security Policy

## Reporting a Vulnerability

If you discover a security vulnerability in **Mythos Library**, please **do not** open a public GitHub issue.

Instead, report it privately using **GitHub Security Advisories** (**Security** → **Advisories** → **Report a vulnerability** on this repository) with:
- A clear description of the issue and potential impact
- Steps to reproduce or a minimal proof of concept
- Any suggested fix or mitigation (optional)

We will acknowledge receipt and work on a fix before public disclosure.

## Self-Hosting Security Reminders

Mythos Library is open source, while **your deployed instance and data remain strictly private**:

- **Never commit `.env` or secrets** (`PIN_HASH_B64`, `APP_KEY`, `DB_PASS`, `R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY`) to Git. Store them only in your hosting provider's environment variables.
- **Keep your Cloudflare R2 bucket private**: Do not enable `r2.dev` or public custom domains on the bucket storing your books and covers.
- **Use HTTPS in production**: Keep `APP_ENV=production` and `FORCE_HTTPS=true` enabled so HSTS and `Secure` session cookies remain active.
- **Verify deployment health**: Run `php bin/preflight.php --live-r2` or check `/system` after deployment to confirm all security checks pass.

For full architectural details, see [docs/SECURITY_HARDENING.md](docs/SECURITY_HARDENING.md).
