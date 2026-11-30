# TG200 SMS Portal

A single-file threaded SMS web client for answering an SMS line that terminates
on a **Yeastar TG200** GSM gateway, reached over the WireGuard tunnel from
FreePBX. Not related to the Laravel SMS-FWD SaaS on `main` — this lives on its
own orphan branch so you can pull just these files onto the PBX.

## What it does
- **Lines (DIDs)** — a Line menu lets you pick one of your numbers (or "All lines"); you see everyone who texted *that* line
- **Inbox** — incoming texts grouped into conversations by sender, per line
- **Thread view** — open a conversation, read the full back-and-forth as one chain
- **Reply inline** — reply right in the chain; their answers land in the same chain
- **Compose** — ✎ New to text any number, sent from the selected line
- **Auto-refresh** — polls every 5s, new inbound texts appear on their own
- **Receive** — inbound arrives via a webhook (TG200 "SMS to HTTP"), tagged to the line/port it came in on
- **Send** — outbound via the TG200 HTTP API, from the correct SIM port for the line

The same sender texting two different lines stays as two separate chains.

## Lines / DIDs
With one SIM you can ignore this — the portal shows a single line using `TG_PORT`.
To name the line or add more SIMs, set `DIDS_JSON` in `config.php` (see
`config.sample.php`): one entry per line with `label`, `number` (display only),
and `port` (the TG200 SIM/trunk port). The webhook accepts a `port` field so
inbound texts attach to the right line; if the gateway sends no port, they go to
the first line.

Backend: PHP built-in server + SQLite. No framework, no Composer.

## Files
| File | Purpose |
|------|---------|
| `sms.php` | the whole app (UI + JSON API + webhook) |
| `config.sample.php` | copy to `config.php` and fill in 3 values |
| `.gitignore` | keeps `config.php` and `sms.db` out of git |

## Deploy on the PBX
```sh
cd /opt
git clone -b sms-portal https://github.com/tr0uble84/SMS-FWD-TBL84 smsconsole
cd smsconsole
cp config.sample.php config.php
nano config.php            # set APP_USER, APP_PASS, TG_API_PASS
```
To update later: `cd /opt/smsconsole && git pull` (your `config.php` and
`sms.db` are untracked, so a pull never touches them).

### systemd service
`/etc/systemd/system/smsconsole.service`:
```ini
[Unit]
Description=TG200 SMS Portal
After=network.target

[Service]
WorkingDirectory=/opt/smsconsole
ExecStart=/usr/bin/php -S 0.0.0.0:18080 /opt/smsconsole/sms.php
User=asterisk
Restart=always

[Install]
WantedBy=multi-user.target
```
```sh
sudo systemctl daemon-reload
sudo systemctl enable --now smsconsole
```
Open the port locally: `sudo iptables -I INPUT -p tcp --dport 18080 -j ACCEPT`

## Inbound webhook
Point the TG200 **SMS to HTTP** forward at:
```
http://<pbx-ip>:18080/?webhook=<WEBHOOK_TOKEN>&number=<sender>&content=<text>
```
It accepts `number`/`sender`/`from`/`src` for the sender and
`content`/`message`/`text`/`sms`/`body` for the text, so it works with whatever
field names the gateway sends.

## Notes
- `sms.db` auto-creates and auto-migrates on first run; existing history is kept.
- The app is HTTP only (plain `php -S`). Put it behind the tunnel / an office-IP
  firewall rule rather than exposing it wide open.
