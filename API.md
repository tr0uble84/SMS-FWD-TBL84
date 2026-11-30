# SMS-FWD Device API

Base URL: `https://sms.calljay.com/api`
Auth: Bearer token (Laravel Sanctum) from `POST /auth/login`.

All responses are JSON. Validation errors return `422` with `{ "message", "errors" }`.

## Auth

### POST /auth/register
Create an account and email a 6-digit signup code.
```json
{ "name": "Jane", "email": "jane@example.com", "password": "secret123", "password_confirmation": "secret123" }
```
→ `201 { "message": "..." }`

### POST /auth/verify
Confirm the email with the code.
```json
{ "email": "jane@example.com", "code": "123456" }
```
→ `200`

### POST /auth/login
Returns a device token. The account must be verified and active.
```json
{ "email": "jane@example.com", "password": "secret123", "device_name": "Pixel 8" }
```
→ `200 { "token": "...", "device_id": 12, "user": {...} }`

### POST /auth/forgot
```json
{ "email": "jane@example.com" }
```
→ `200` (always; emails a reset code if the account exists)

### POST /auth/reset
```json
{ "email": "jane@example.com", "code": "123456", "password": "new", "password_confirmation": "new" }
```
→ `200`

### POST /auth/resend
```json
{ "email": "jane@example.com", "purpose": "signup" }   // or "reset"
```

### POST /auth/logout   (auth)
Revokes the current device token.

## Device  (all require `Authorization: Bearer <token>`)

### GET /device/config
What the app needs. Contains **no** forwarding credentials — forwarding is
server-side.
```json
{ "forwarding_enabled": true, "device": { "id": 12, "name": "Pixel 8" }, "has_channels": true }
```

### POST /device/ingest
Report one received SMS. The server matches the user's rules and forwards.
```json
{ "from": "+15551234567", "body": "Your code is 8842", "received_at": "2026-11-28T14:40:00Z" }
```
→ `202 { "status": "queued", "log_id": 99 }`
→ `202 { "status": "skipped" }` when the user disabled forwarding.

### GET /device/outbox
Outbound messages the portal has queued for this device to send from its SIM.
Returned items are flipped to `sending` so repeated polls don't hand the same
message out twice. Poll this on an interval (or wake on FCM push).
```json
{ "messages": [ { "id": 143, "to": "+15551234567", "body": "On my way" } ] }
```

### POST /device/sent
Report the result of sending one outbound message.
```json
{ "id": 143, "ok": true }
{ "id": 143, "ok": false, "error": "RESULT_ERROR_NO_SERVICE" }
```
→ `200 { "ok": true }`  ·  `404` if the id isn't this device's outbound message.

### POST /device/heartbeat
Keep-alive; optionally `{ "app_version": "1.0.3" }`.

---

## Android app responsibilities
1. Sign in → store the bearer token securely (EncryptedSharedPreferences / Keystore).
2. On boot, `GET /device/config`; only forward while `forwarding_enabled`.
3. A `RECEIVE_SMS` broadcast receiver → `POST /device/ingest` for each message.
4. Poll `GET /device/outbox` (e.g. every 10–15s, or on FCM push); send each via
   `SmsManager`; report each with `POST /device/sent`. Needs `SEND_SMS`.
5. Visible app, user can log out (clears token) and toggle forwarding.
6. Retry/queue ingests and sent-reports locally while offline.

> Google Play restricts `RECEIVE_SMS`/`READ_SMS`/`SEND_SMS`; plan to distribute
> by direct APK / MDM, or pursue a Play permissions declaration.

> Google Play restricts `RECEIVE_SMS`/`READ_SMS`; plan to distribute by direct
> APK / MDM, or pursue a Play permissions declaration for an approved use case.
