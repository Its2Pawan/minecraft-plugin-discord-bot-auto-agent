# Security & Traffic

How Its2Pawan AI Builder protects accounts, what gets blocked, and how page
views are counted — without tracking you.

## The security filter (WAF)

Every request passes a small web application firewall before it reaches a
page. It inspects the URL, query string and form fields for attack patterns:

- **Path traversal** — `../` style attempts to read files outside the site,
  including encoded forms like `%2e%2e%2f`.
- **SQL injection** — patterns such as `union select`, `or 1=1` or
  `drop table`.
- **Cross-site scripting (XSS)** — `<script>` tags, `onerror=` handlers,
  `javascript:` links and similar.

A matching request is answered with **403** and written to the attack log
(type, path, time, and a masked IP — see privacy below).

One deliberate exception: prompts and code you submit inside the **builder**
are not body-scanned, because real code legitimately contains `<script>` or
`../`. Those routes already require login and CSRF protection, and their URLs
are still checked. Public forms (for example the contact form) are scanned,
so avoid pasting raw script tags there.

Password, token and secret fields are never scanned or logged.

## Automatic IP blocking

If one IP triggers the filter **5 times within an hour** (configurable), it
is blocked for **24 hours**. While blocked, every request from that IP gets
a 403 page saying when the block lifts. Blocks expire on their own; an admin
can also lift one early from **Admin → Security**.

Site owners can tune this in `.env`:

```ini
APP_KEY=change-me-to-a-long-random-string
ATTACK_BLOCK_THRESHOLD=5
ATTACK_BLOCK_HOURS=24
TRUST_PROXY=false
```

- `APP_KEY` salts the IP hashes below — set a long random value and keep it
  stable, or existing blocks/hashes will stop matching.
- `ATTACK_BLOCK_THRESHOLD=0` disables auto-blocking (requests are still
  logged and answered 403).
- `TRUST_PROXY=true` only when the site sits behind a trusted reverse proxy
  (for example Cloudflare or nginx); it makes the app read the real client IP
  from `X-Forwarded-For`. Leave it off otherwise — the header can be spoofed.

## Your security activity page

Signed-in users can open **Settings → Security activity**
(`/settings/security`) to see:

- recent successful and failed login attempts for the account,
- security-filter events recorded while logged in,
- whether the current connection's IP is blocked.

If you see a failed login you do not recognise, change your password from
your profile page. Support will never ask for your password.

## Privacy: IPs are hashed, never stored raw

- Attack, block and login logs store only `sha256(APP_KEY | IP)` plus a
  masked display form such as `203.0.113.***`. The full address is not kept.
- Login attempts store the account email only as a salted hash, so failed
  attempts can be matched to the account owner without a plaintext list.
- Traffic counting (below) uses a visitor hash that rotates daily, so a
  visitor can be counted today but not followed across days. No cookies and
  no third-party analytics are involved.

## Traffic counting

**Admin → Traffic** (`/admin/traffic`) shows views today, unique visitors,
popular public pages, and 14-day bar charts for page views and builds, plus
device/browser/country breakdowns.

What counts:

- `GET` requests to public pages — home, features, pricing, docs, about,
  contact and similar.

What does not count:

- admin, dashboard, profile, builder, project and other account pages,
- login/register and payment pages,
- assets (CSS, JS, images), the sitemap, robots file and webhooks,
- any non-`GET` request.

Details:

- Referrers are stored without their query string.
- Country is shown only when the hosting CDN supplies it; otherwise it stays
  "unknown". IPs are never sent to a lookup service.
- Known bots/crawlers are labelled as device `bot` in the breakdown instead
  of being silently mixed into desktop/mobile numbers.

## For admins

- **Admin → Security** (`/admin/security`): attacks today / last 7 days,
  currently blocked IPs with one-click unblock, recent attacks with type and
  detail, and recent login attempts.
- **Admin → Traffic** (`/admin/traffic`): the charts and rankings above.
- Both pages are admin-only and marked `noindex`.
