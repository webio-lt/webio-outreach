# Webio Outreach

A small, self-hosted tracker for cold-email outreach, built for a two-person web studio. No CRM subscription, no dependencies: **PHP 8.3 + SQLite** (MySQL also works), one vanilla-JS page.

You keep sending email from your own mailbox. Every 5 minutes a cron job reads your **Sent** and **Inbox** folders over IMAP (read-only) and records:

- who you emailed, including **BCC** recipients → company becomes "waiting for reply", follow-up reminder in 7 days;
- who replied → shows up in "Today";
- who answered **"no"** → company and domain go to a do-not-contact list, permanently;
- bounces and auto-replies.

Only messages that involve companies on your list are stored. Personal mail is ignored.

## Screenshots
Made-up demo data: every company and address here is fictional.

| Today | Companies |
|---|---|
| ![Today view](docs/screenshots/today.png) | ![Companies list](docs/screenshots/companies.png) |

| Company card | Campaign |
|---|---|
| ![Company card](docs/screenshots/card.png) | ![Campaign view](docs/screenshots/campaign.png) |

<img src="docs/screenshots/today-mobile.png" alt="Today view on a phone" width="260">

## Guard rails
- The same company (email or domain) cannot be added twice.
- Two team members cannot contact the same company: a company with an active status or contact in the last 60 days belongs to whoever is working on it.
- Nothing on the do-not-contact list can be added to a campaign.
- Daily sending limit per mailbox is shown on the dashboard (default 20).
- Every change is an operation in an audit log (`POST /api/ops`); mailbox passwords are encrypted (AES-256-GCM).

## Interface
English. Views: Today, Companies, Campaigns, Mail, Niches, Do not contact, Settings (mailboxes, members, API tokens).

We built it for ourselves in Lithuania, so some code comments are still in Lithuanian, and the "no" detection understands both Lithuanian and English replies. Internal status ids (`issiusta`, `atsake`, …) are Lithuanian too; they are just keys.

## Install
```
git clone https://github.com/webio-lt/webio-outreach && cd webio-outreach
php bin/setup-code.php                                  # prints a one-time setup code
php -S localhost:8080 -t public public/index.php        # or point your web server at the repo (root .htaccess routes to public/)
```
Open `/setup`, enter the code, create the admin account. Then add a cron job:
```
*/5 * * * * php /path/to/webio-outreach/bin/cron.php
```
Gmail needs an **app password** (2-step verification on). Optional `storage/config.php` keys: `own_addresses`, `own_domains` (your own addresses are never treated as companies).

## Security
- Serve it over **HTTPS** only. The web root must be `public/` (or the repo root with the bundled `.htaccess`, which blocks `src/`, `bin/`, `storage/`, `tests/`). On nginx, point `root` at `public/`.
- `/setup` works only once: it needs the one-time code, is rate-limited, and the code is deleted after setup. Later visits show "already configured".
- Passwords: bcrypt; API and invite tokens are stored as SHA-256 hashes; mailbox passwords AES-256-GCM with a key that lives only in `storage/config.php` (never commit it).
- Sessions: HttpOnly, Secure, SameSite=Strict, strict mode; state-changing requests must be JSON from the same origin.
- Login is rate-limited per IP and per account. IMAP connects only to public hosts on port 993 (no requests to internal addresses).
- Strict Content-Security-Policy on the app (no inline scripts, no third-party resources).

Please report vulnerabilities privately – see [SECURITY.md](SECURITY.md).

## Tests
```
WM_TEST_DB=none php tests/run.php
```

## API
JSON over `/api/*`, session cookie or `Authorization: Bearer <token>` (Settings → API tokens). Main endpoints: `GET /api/db`, `POST /api/ops` (`add | upsert | patch | remove | meta`), `POST /api/check` (duplicate / do-not-contact check), `GET /api/messages`, `POST /api/sync`.

## License
MIT © webio.lt
