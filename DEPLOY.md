# SMS-FWD — Deploy (Coolify on LineEra-Development-Hetzner)

Backend: Laravel 12 (PHP 8.3), MySQL, server-side forwarding via a queue.
Domain: `sms.calljay.com` → `157.90.169.44`.

## 1. Create the app in Coolify
- Server: **LineEra-Development-Hetzner**
- New Resource → **Dockerfile** (or "Docker" build) from Git repo
  `https://github.com/tr0uble84/sms-fwd-tbl84`, branch `main`.
- Set the domain to `https://sms.calljay.com` (Coolify provisions Let's Encrypt).

## 2. Database
- Add a **MySQL** resource in the same project, or point to an existing one.
- Note the host/db/user/pass for the env below. If MySQL runs as a Coolify
  resource, use its internal service name as `DB_HOST`.

## 3. Environment variables (Coolify → Environment)
Copy from `.env.example` and fill in:

```
APP_NAME=SMS-FWD
APP_ENV=production
APP_DEBUG=false
APP_URL=https://sms.calljay.com
APP_KEY=            # generate: php artisan key:generate --show  (keep it secret & backed up)

DB_CONNECTION=mysql
DB_HOST=...
DB_PORT=3306
DB_DATABASE=smsfwd
DB_USERNAME=smsfwd
DB_PASSWORD=...

SESSION_DRIVER=database
QUEUE_CONNECTION=database
CACHE_STORE=database

# Platform transactional mail (signup codes / resets) — your "manual SMTP"
MAIL_MAILER=smtp
MAIL_HOST=smtp.mandrillapp.com
MAIL_PORT=587
MAIL_USERNAME=...
MAIL_PASSWORD=...          # Mandrill API key
MAIL_ENCRYPTION=tls
MAIL_FROM_ADDRESS=donotreply-sms@cfbtel.com
MAIL_FROM_NAME=SMS-FWD
```

> `APP_KEY` must be set before first boot (it encrypts stored channel
> credentials). Generate one locally with `php artisan key:generate --show`
> and paste the `base64:...` value.

## 4. Migrations
The Docker image runs `php artisan migrate --force` on boot
(`AUTORUN_ENABLED=true`). No manual step needed. First boot creates all tables.

## 5. Queue worker (required for forwarding)
Forwarding runs on a queue. Add a **second resource** in Coolify using the same
repo/image with the start command:

```
php artisan queue:work --tries=3 --sleep=3 --max-time=3600
```

(Simplest alternative for a quick start: set `QUEUE_CONNECTION=sync` to forward
inline during the ingest request — no worker needed, but slower requests. Switch
to `database` + a worker for production.)

## 6. First admin
After the first account signs up and verifies, promote it from a shell on the
container:

```
php artisan app:make-admin you@example.com
```

Then the **Admin** link appears in the nav → user management.

## 7. Health check
Coolify can health-check `GET /up` (returns 200 when the app boots).

---

## Notes
- `vendor/` is built in the image (`composer install`), not committed.
- Each user's forwarding-channel credentials are encrypted at rest with
  `APP_KEY`. Back `APP_KEY` up; losing it makes them unrecoverable.
- The Android app authenticates against `/api/auth/*` and posts incoming SMS to
  `/api/device/ingest`. See `API.md`.
