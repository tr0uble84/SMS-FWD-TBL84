# SMS-FWD (TBL84)

Self-service SMS-forwarding platform: a cloud panel + API where **each user signs
up for their own account, installs the app on their own phone, logs in as
themselves, and configures their own forwarding** (email via SMTP, Telegram, or
webhook). Forwarding runs server-side so users' credentials never live on the
device.

This is a transparent, user-consented forwarding service by design:
- The app is a normal, visible app the user controls.
- Each account only ever sees and manages **its own** devices, channels, and rules.
- Admins do account administration (suspend / activate / grant admin) — they
  **cannot** read any user's forwarded messages or channel credentials.
- Users can view their own delivery history and disable forwarding anytime.

## Stack
- Laravel 12 (PHP 8.3), MySQL, database queue for forwarding
- Sanctum token auth for the device API
- Blade + Tailwind (CDN) web panel
- Deploys via Dockerfile on Coolify → `sms.calljay.com`

## Layout
- `app/Http/Controllers/Api` — device + auth API (`routes/api.php`)
- `app/Http/Controllers` + `Auth`, `Admin` — web panel (`routes/web.php`)
- `app/Services/ForwardingService.php` — SMTP / Telegram / webhook delivery
- `app/Jobs/ForwardSmsMessage.php` — queued forwarding
- `app/Models` — User, Device, Channel, Rule, MessageLog, VerificationCode

## Docs
- `DEPLOY.md` — Coolify + env setup
- `API.md` — device API + Android app notes

## Local dev
```
composer install
cp .env.example .env && php artisan key:generate
# set DB + MAIL in .env
php artisan migrate
php artisan serve
php artisan queue:work      # in a second terminal
```

## Android app
Not in this repo yet — next milestone. It authenticates against `/api/auth/*`
and posts incoming SMS to `/api/device/ingest`. See `API.md`.
