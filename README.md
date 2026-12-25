# Its2Pawan AI Builder

> Describe it. Build it. Ship it.

**Its2Pawan AI Builder** turns a plain-language prompt into a real project —
Paper plugins, Discord bots, websites, APIs and tools — with checkpoints,
rollback, a per-project sandbox and a credits system. It is a small,
dependency-free PHP application: **PHP 8.1+, PDO SQLite, no Composer, no
build step.** Drop it on any PHP host, point the document root at `public/`,
and it runs.

[![PHP](https://img.shields.io/badge/PHP-8.1%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![SQLite](https://img.shields.io/badge/SQLite-PDO-003B57?logo=sqlite&logoColor=white)](https://www.sqlite.org/)
[![License: MIT](https://img.shields.io/badge/License-MIT-green.svg)](LICENSE)
[![GitHub](https://img.shields.io/badge/GitHub-Its2Pawan-181717?logo=github)](https://github.com/Its2Pawan)

---

## Features

- **AI project builder** — prompt → project files, with build modes, build
  logs, checkpoints and one-click rollback to any checkpoint.
- **Per-project sandboxes** — every project lives in its own isolated
  directory `storage/sandboxes/{user_id}/{project_id}/files`, with a disk
  quota (`SANDBOX_QUOTA_MB`, default 50 MB) and traversal-proof path
  resolution (`safe_sandbox_path()`).
- **Accounts & credits** — registration, login, password reset, profile,
  credit balance with a full transaction ledger, and atomic credit changes
  (`add_credits()` never lets a balance go negative).
- **Plans & payments** — Free / Pro / Studio plans (seeded automatically,
  editable in the admin panel), buy-credits checkout and gateway webhooks.
  **Currency is INR by default** (`CURRENCY=INR`); amounts are stored in
  minor units (paise) so money never touches floats. Gateway credentials are
  configured for **Razorpay, Stripe, Adyen and FamGateway** — see
  [Payments](#payments).
- **Admin panel** — dashboard, users, credit grants, projects, contact
  messages, plans and payments.
- **Docs & legal pages** — Markdown documentation at `/docs/{slug}` rendered
  by a built-in safe Markdown parser (escape-first, only
  `http`/`https`/`mailto` links), plus terms, privacy, refund, cookies and
  acceptable-use pages.
- **SEO built in** — per-page title/meta/Open Graph/Twitter/canonical via the
  `seo()` helper, generated `sitemap.xml` and `robots.txt`.
- **Security by default** — CSRF protection on every POST (419 on failure),
  httponly + SameSite=Lax session cookie, `password_hash()` passwords,
  hashed password-reset tokens, fixed-window rate limiting, foreign keys on,
  and a custom 500 page that never leaks errors in production.

## Quick start (local)

Requirements: PHP 8.1 or newer with the `pdo_sqlite` extension.

```bash
git clone https://github.com/Its2Pawan/its2pawan-ai-builder-php.git
cd its2pawan-ai-builder-php
cp .env.example .env        # then edit .env (set ADMIN_EMAIL at minimum)
php -S localhost:8000 -t public public/index.php
```

Open <http://localhost:8000>. The SQLite database is created and migrated
automatically on first request (`storage/app.sqlite`), and the
Free / Pro / Studio plans are seeded if the plans table is empty.

> **First admin:** register an account with the email you set as
> `ADMIN_EMAIL` in `.env` — that account automatically gets `role=admin`
> and can open `/admin`.

## Production (Apache)

Point the virtual host document root at the `public/` folder — never at the
project root, so `.env`, `src/` and `storage/` stay off the web.

```apache
<VirtualHost *:80>
    ServerName builder.example.com
    DocumentRoot /var/www/its2pawan-ai-builder-php/public

    <Directory /var/www/its2pawan-ai-builder-php/public>
        AllowOverride All
        Require all granted
    </Directory>

    ErrorLog  ${APACHE_LOG_DIR}/ai-builder-error.log
    CustomLog ${APACHE_LOG_DIR}/ai-builder-access.log combined
</VirtualHost>
```

With `mod_rewrite` enabled, `public/.htaccess` routes everything that is not
a real file through `public/index.php`:

```apache
RewriteEngine On
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^ index.php [QSA,L]
```

Then:

1. `cp .env.example .env` and set `APP_ENV=production`, `APP_DEBUG=false`,
   `APP_URL=https://builder.example.com`, `ADMIN_EMAIL=...`.
2. Make `storage/` writable by the web server user
   (`chown -R www-data:www-data storage`).
3. Serve over HTTPS — the session cookie becomes `Secure` automatically
   when `APP_URL` starts with `https://`.

Nginx works the same way: root at `public/`, `try_files $uri $uri/ /index.php?$query_string;`,
and pass `.php` to PHP-FPM.

## Configuration

All configuration lives in the root `.env` file (copy `.env.example`).
Real environment variables win over `.env` values.

| Variable | Default | Purpose |
| --- | --- | --- |
| `APP_NAME` | `Its2Pawan AI Builder` | Site name used in titles and SEO |
| `APP_ENV` | `local` | `local` or `production` |
| `APP_DEBUG` | `true` (example) | Detailed error pages; **always `false` in production** |
| `APP_URL` | `http://localhost:8000` | Public base URL, no trailing slash (canonical links, sitemap, reset links) |
| `ADMIN_EMAIL` | — | Email that becomes admin when it registers |
| `SIGNUP_CREDITS` | `100` | Credits granted to each new account |
| `DB_DRIVER` | `sqlite` | Only `sqlite` today; `mysql` reserved (see below) |
| `DB_PATH` | `storage/app.sqlite` | Custom SQLite file path (absolute or project-relative) |
| `SANDBOX_QUOTA_MB` | `50` | Per-project sandbox disk quota in MB |
| `SESSION_NAME` | `its2pawan_session` | Session cookie name |
| `SESSION_LIFETIME` | `0` | Session cookie lifetime in seconds (0 = browser session) |
| `SESSION_SECURE` | `false` | Force the `Secure` cookie flag (auto-on for HTTPS `APP_URL`) |
| `CURRENCY` | `INR` | Default display/charge currency |
| `RAZORPAY_KEY_ID` / `RAZORPAY_KEY_SECRET` / `RAZORPAY_WEBHOOK_SECRET` | — | Razorpay checkout + webhook signing |
| `STRIPE_PUBLISHABLE_KEY` / `STRIPE_SECRET_KEY` / `STRIPE_WEBHOOK_SECRET` | — | Stripe checkout + webhook signing |
| `ADYEN_API_KEY` / `ADYEN_MERCHANT_ACCOUNT` / `ADYEN_CLIENT_KEY` / `ADYEN_HMAC_KEY` / `ADYEN_ENVIRONMENT` | — / `test` | Adyen checkout + webhook HMAC |
| `FAMGATEWAY_API_KEY` / `FAMGATEWAY_WEBHOOK_SECRET` | — | FamGateway checkout + webhook signing |
| `MAIL_FROM` | `no-reply@example.com` | From address for password-reset mail |
| `SMTP_HOST` / `SMTP_PORT` / `SMTP_USERNAME` / `SMTP_PASSWORD` / `SMTP_ENCRYPTION` | — / `587` / — / — / `tls` | SMTP settings; empty host disables sending |

Never commit your real `.env` — it is already in `.gitignore`.

## Payments

Credits are bought at `/buy-credits`; every checkout attempt is a row in the
`payments` table (`amount_minor` in paise for INR, `currency`, `gateway`,
`provider_order_id`, `status`, `credits`). Gateways report back to:

| Gateway | Webhook URL | Secret env |
| --- | --- | --- |
| Razorpay | `{APP_URL}/webhooks/razorpay` | `RAZORPAY_WEBHOOK_SECRET` |
| Stripe | `{APP_URL}/webhooks/stripe` | `STRIPE_WEBHOOK_SECRET` |
| Adyen | `{APP_URL}/webhooks/adyen` | `ADYEN_HMAC_KEY` |
| FamGateway | `{APP_URL}/webhooks/famgateway` | `FAMGATEWAY_WEBHOOK_SECRET` |

Webhook routes are exempt from session CSRF (they arrive server-to-server)
and must verify the gateway signature before granting credits. Buyers return
to `/payments/return`. Admins review and adjust payments at
`/admin/payments`. Only configure the gateways you actually use — empty keys
simply leave that gateway disabled.

## Project structure

```text
its2pawan-ai-builder-php/
├── public/
│   ├── index.php          # front controller: bootstrap + router dispatch
│   └── assets/            # CSS / JS served directly
├── src/
│   ├── bootstrap.php      # .env loader, session, error handling, wiring
│   ├── app.php            # router (method + path → controller function)
│   ├── helpers.php        # env, CSRF, view, credits, rate limit, sandbox
│   ├── db.php             # PDO SQLite connection + migration + plan seed
│   ├── markdown.php       # safe Markdown → HTML parser
│   ├── payments.php       # payment gateway helpers (when present)
│   └── controllers_*.php  # public / auth / builder / admin / payments
├── views/                 # templates; layout.php wraps every page
├── database/
│   └── schema.sql         # full schema: tables, indexes, foreign keys
├── storage/               # app.sqlite, sandboxes/, logs/ (git-ignored)
├── .env.example
├── LICENSE                # MIT
└── README.md
```

## How it works

- **Bootstrap** (`src/bootstrap.php`) defines `BASE_PATH` / `STORAGE_PATH`,
  loads `.env`, starts the session, installs the error/exception handlers
  (custom `views/pages/errors/500.php` when present, otherwise a black
  inline 500 page), loads helpers/db/markdown/payments plus every
  `src/controllers_*.php`, then migrates the database.
- **Database** (`database/schema.sql` + `src/db.php`): users, projects,
  builds, checkpoints, credit transactions, contact messages, plans,
  password resets, docs, rate-limit attempts, sessions (reserved),
  settings and payments — with unique indexes, lookup indexes and
  `ON DELETE CASCADE` foreign keys (`PRAGMA foreign_keys = ON`).
  Migration is idempotent and runs on bootstrap; plans seed when empty.
- **Router** (`src/app.php`) maps method + path to controller functions,
  CSRF-checks every POST (except signed gateway webhooks), serves static
  assets under `public/` on the built-in server, and renders a 404 view for
  unknown paths. `GET /sitemap.xml` and `GET /robots.txt` have built-in
  fallbacks when no controller defines them.
- **Views**: `view('pages/home', $data)` renders `views/pages/home.php`
  inside `views/layout.php`; the layout receives `$title`, `$meta`,
  `$meta_description`, `$content`, `$user`, `$flashes`, `$breadcrumbs` and
  `$canonical`. Use `seo($title, $description)` to build the SEO data.
- **Sandboxes**: `sandbox_dir($uid, $pid)` →
  `storage/sandboxes/{uid}/{pid}`, project files in its `files/` folder via
  `project_files_dir($pid, $uid)`. Always resolve user-supplied paths with
  `safe_sandbox_path($uid, $pid, $relative)` (returns `null` on traversal)
  and check `sandbox_over_quota($uid, $pid, $extraBytes)` before writing.
- **Markdown**: `markdown_to_html($md)` escapes the input first, then
  renders headings, emphasis, code blocks, inline code, lists, tables,
  blockquotes, rules and links (`http`/`https`/`mailto` only).

### Routes

| Method | Path | Handler |
| --- | --- | --- |
| GET | `/`, `/features`, `/pricing`, `/about` | `page_home`, `page_features`, `page_pricing`, `page_about` |
| GET / POST | `/contact` | `page_contact` / `contact_submit` |
| GET | `/docs`, `/docs/{slug}` | `page_docs`, `page_doc` |
| GET | `/terms`, `/privacy`, `/refund`, `/cookies`, `/acceptable-use` | `page_legal` |
| GET / POST | `/register`, `/login`, `/forgot`, `/reset/{token}` | `auth_register`, `auth_login`, `auth_forgot`, `auth_reset` |
| POST | `/logout` | `auth_logout` |
| GET | `/dashboard`, `/profile`, `/credits` | `page_dashboard`, `page_profile`, `page_credits` |
| POST | `/profile` | `profile_update` |
| GET / POST | `/builder` | `builder_new` / `builder_create` |
| GET | `/projects/{id}`, `/projects/{id}/zip` | `project_show`, `project_zip` |
| POST | `/projects/{id}/save`, `/checkpoint`, `/rollback/{cid}`, `/rename`, `/duplicate`, `/delete` | `project_file_save`, `project_checkpoint`, `project_rollback`, `project_rename`, `project_duplicate`, `project_delete` |
| GET / POST | `/buy-credits` | `page_buy_credits` / `buy_credits_submit` |
| GET | `/payments/return` | `payment_return` |
| POST | `/webhooks/{gateway}` | `webhook_{gateway}` |
| GET | `/admin`, `/admin/users`, `/admin/projects`, `/admin/messages`, `/admin/plans`, `/admin/payments` | `admin_dashboard`, `admin_users`, `admin_projects`, `admin_messages`, `admin_plans`, `admin_payments` |
| POST | `/admin/credits`, `/admin/plans`, `/admin/payments` | `admin_credits`, `admin_plans_save`, `admin_payments_save` |
| GET | `/sitemap.xml`, `/robots.txt` | `sitemap_xml`, `robots_txt` |

## Database: SQLite today, MySQL-ready shape

The app runs on **PDO SQLite** (`storage/app.sqlite`) — zero setup, perfect
for a VPS or small hosting. `DB_DRIVER` exists for the future: a
`DB_DRIVER=mysql` driver is planned for shared hosting where SQLite files are
awkward, and `database/schema.sql` is deliberately kept
**MySQL-compatible in shape** (identical table/column names and indexes) so
that port only has to translate the SQLite-isms — `PRAGMA`,
`AUTOINCREMENT` → `AUTO_INCREMENT`, and `DEFAULT (datetime('now'))` →
`DATETIME DEFAULT CURRENT_TIMESTAMP`. Until that driver lands, keep
`DB_DRIVER=sqlite`; any other value fails loudly instead of half-working.

Back up by copying `storage/app.sqlite` (plus `storage/sandboxes/` for
project files) while the site is quiet, or use SQLite's `.backup` command.

## Development

```bash
# syntax-check everything
find . -name '*.php' -print0 | xargs -0 -n1 php -l

# run locally with debug errors
APP_DEBUG=true php -S localhost:8000 -t public public/index.php
```

Conventions: controllers are plain functions in `src/controllers_*.php`;
every POST form includes `<?= csrf_field() ?>` (fetch calls send the
`X-CSRF-Token` header); templates escape output with `e()`; credit changes
go through `add_credits()` so the ledger always matches the balance.

## Links

- GitHub: [github.com/Its2Pawan](https://github.com/Its2Pawan)
- Portfolio: [its2pawan.us.ci](https://its2pawan.us.ci)
- Hosting: [RozHost](https://rozhost.in)
- Discord: `allay_gaming_x`

## License

[MIT](LICENSE) © 2026 Its2Pawan
