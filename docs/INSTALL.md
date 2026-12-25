# Installing Its2Pawan AI Builder

Its2Pawan AI Builder is a dependency-free PHP app: **PHP 8.1+ (8.2/8.3
recommended), PDO SQLite, no Composer, no build step.** The SQLite database
(`storage/app.sqlite`) is created, migrated and seeded automatically on
first request.

Pick one path:

| Path | Best for | Time |
| --- | --- | --- |
| [One-command install](#1-one-command-install-ubuntu--debian) | A fresh Ubuntu/Debian VPS | ~2 min |
| [Web installer](#2-web-installer-any-php-host) | Any host where you can upload files | ~2 min |
| [Docker](#3-docker) | Docker / Compose setups | ~2 min |
| [Manual](#4-manual-install) | Full control, other distros | ~10 min |
| [Shared hosting](#5-shared-hosting) | cPanel-style hosting | ~5 min |

> **Golden rule:** the web server document root must point at the
> **`public/`** folder — never the project root — so `.env`, `src/` and
> `storage/` (your database!) stay off the web.

---

## 1. One-command install (Ubuntu / Debian)

Point your domain's DNS at the server first, then:

```bash
curl -fsSL https://raw.githubusercontent.com/Its2Pawan/its2pawan-ai-builder-php/main/install.sh | sudo bash
```

The script asks for your domain, admin email and whether to enable HTTPS
(Let's Encrypt via certbot). It then:

1. installs nginx, PHP 8.2 FPM and the extensions (`sqlite3`, `curl`,
   `zip`, `mbstring`, `xml`, `gd`),
2. clones the app into `/var/www/its2pawan-ai-builder`
   (or copies the current checkout when run from one),
3. generates `.env` with a random `APP_KEY` (`openssl rand -hex 32`),
4. creates `storage/` sub-directories owned by `www-data`,
5. writes and enables an nginx vhost (document root `public/`),
6. runs `php cli migrate` + `php cli seed`,
7. creates your admin account (password prompt, hidden input),
8. locks the web installer (`storage/installed.lock`),
9. optionally gets an HTTPS certificate with certbot,
10. prints your site URL.

**Non-interactive / scripted:**

```bash
sudo DOMAIN=builder.example.com \
     ADMIN_EMAIL=you@example.com \
     ADMIN_PASSWORD='a-strong-password' \
     ENABLE_SSL=yes \
     bash install.sh
```

| Variable | Default | Meaning |
| --- | --- | --- |
| `DOMAIN` | prompted | Public domain |
| `ADMIN_EMAIL` | prompted | First admin account |
| `ADMIN_PASSWORD` | prompted (hidden) | Leave unset to register later with `ADMIN_EMAIL` — that account becomes admin automatically |
| `ENABLE_SSL` | prompted (`no`) | `yes` runs certbot for HTTPS |
| `APP_DIR` | `/var/www/its2pawan-ai-builder` | Install directory |
| `PHP_VERSION` | `8.2` | PHP branch (e.g. `8.3`) |
| `REPO_URL` | GitHub repo | Clone source |

**Preview without changing anything:**

```bash
bash install.sh --dry-run
```

Every command is printed with a `[dry-run]` prefix; no packages, files or
services are touched.

**Idempotent:** re-running the installer refreshes code, packages and the
vhost, but never deletes your database, `storage/` or an existing `.env`.

> PHP 8.2 packages missing on your release? Add the
> [ondrej/php PPA](https://launchpad.net/~ondrej/+archive/ubuntu/php)
> (Ubuntu) or [sury.org](https://deb.sury.org/) (Debian), or rerun with
> `PHP_VERSION=8.3`.

---

## 2. Web installer (any PHP host)

If the code is already on a PHP host with the document root on `public/`:

1. Make sure `storage/` is writable by the web server user
   (`chmod 775 storage`, owner `www-data` on Debian/Ubuntu).
2. Open **`https://your-domain/install`**.
3. The page checks PHP version, extensions and writable paths, then asks
   for site name, site URL, currency and your admin email/password.
4. Submit — it migrates the database, seeds plans, creates the admin,
   saves settings (database + `.env` when writable) and writes
   `storage/installed.lock`.

After that, `/install` answers **403 forever** (an existing admin account
also keeps it locked, even if the lock file is lost). To create another
admin later, use the CLI instead:

```bash
php cli admin:create other@example.com
```

---

## 3. Docker

```bash
git clone https://github.com/Its2Pawan/its2pawan-ai-builder-php.git
cd its2pawan-ai-builder-php
docker compose up -d --build
```

Open <http://localhost:8080>. The image is `php:8.3-apache` with
`pdo_sqlite`, `zip`, `curl`, `mbstring`, `gd` and `xml`; Apache serves
`public/` on port 80 inside the container. All state (SQLite DB,
sandboxes, logs, cache) lives in the `its2pawan-ai-builder-storage`
volume, so rebuilds never lose data.

Configure via a `.env` file next to `docker-compose.yml`:

```dotenv
APP_PORT=8080
APP_URL=https://builder.example.com
APP_KEY=<paste output of: openssl rand -hex 32>
ADMIN_EMAIL=you@example.com
CURRENCY=INR
SESSION_SECURE=true
```

First admin: register with `ADMIN_EMAIL` (auto-promoted), or:

```bash
docker compose exec app php cli admin:create you@example.com
docker compose exec app php cli routes     # list all routes
docker compose logs -f app
```

Plain Docker without Compose:

```bash
docker build -t its2pawan-ai-builder .
docker run -d --name its2pawan-ai-builder \
  -p 8080:80 \
  -v ai-builder-storage:/var/www/html/storage \
  -e ADMIN_EMAIL=you@example.com \
  -e APP_KEY="$(openssl rand -hex 32)" \
  its2pawan-ai-builder
```

For public HTTPS, put a reverse proxy (Caddy, nginx, Traefik) in front
and set `APP_URL=https://…` + `SESSION_SECURE=true`.

---

## 4. Manual install

Requirements: PHP 8.1+ CLI + FPM/Apache module with `pdo_sqlite`,
`mbstring`, `curl`, `zip`, `gd`, `xml`, `openssl`; nginx or Apache;
SQLite needs no server.

```bash
git clone https://github.com/Its2Pawan/its2pawan-ai-builder-php.git
cd its2pawan-ai-builder-php
cp .env.example .env        # edit: APP_URL, ADMIN_EMAIL, APP_DEBUG=false
mkdir -p storage/logs storage/projects storage/sandboxes storage/cache
chmod -R 775 storage        # and chown to your web user, e.g. www-data
php cli migrate
php cli seed
php cli admin:create you@example.com
```

**Local development** (no web server needed):

```bash
php cli serve 8000          # http://127.0.0.1:8000
```

**nginx** (PHP-FPM; adjust paths/domain/version):

```nginx
server {
    listen 80;
    server_name builder.example.com;
    root /var/www/its2pawan-ai-builder/public;
    index index.php;
    client_max_body_size 32m;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }
    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
    }
    location ~ /\. { deny all; }
}
```

**Apache:** point the vhost `DocumentRoot` at `public/` and allow
overrides (the shipped `.htaccess` handles rewriting):

```apache
<VirtualHost *:80>
    ServerName builder.example.com
    DocumentRoot /var/www/its2pawan-ai-builder/public
    <Directory /var/www/its2pawan-ai-builder/public>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

Then enable HTTPS (certbot) and set `APP_URL=https://…` in `.env`.

---

## 5. Shared hosting

1. In your hosting panel, set PHP to **8.1 or newer** and enable the
   `pdo_sqlite`, `mbstring`, `curl`, `zip`, `gd` extensions if toggles
   are offered.
2. Upload the project (zip + extract, or FTP) **outside** `public_html`
   if your host allows it, then point the domain's document root at the
   project's `public/` folder.
3. If the document root cannot be changed, upload the **contents of
   `public/`** into `public_html/` and everything else one level above
   it, then adjust the two `require` paths in `public_html/index.php`
   (`../src/bootstrap.php`, `../src/app.php`). Never leave `.env`,
   `src/` or `storage/` inside the web root.
4. Make `storage/` writable (755 usually works on shared hosting; use
   775 only if needed — avoid 777).
5. Visit `https://your-domain/install` and finish with the
   [web installer](#2-web-installer-any-php-host).

MySQL is not required: the app uses SQLite, which shared hosts support
through PDO without any database setup.

---

## Updating

```bash
sudo bash /var/www/its2pawan-ai-builder/update.sh
# preview first:  bash update.sh --dry-run
```

`update.sh` always, in order:

1. **backs up** `storage/` (database included) + `.env` to
   `storage/backups/backup-YYYYMMDD-HHMMSS.tar.gz`,
2. `git pull --ff-only` (skipped with a note when there is no `.git`),
3. `php cli migrate`,
4. `php cli cache:clear`.

Nothing is deleted; prune old backups yourself. Docker users update with:

```bash
git pull && docker compose up -d --build
```

(the storage volume keeps your data).

---

## Backup & restore

Everything that matters is in two places: **`storage/`** (SQLite DB,
project sandboxes, logs) and **`.env`** (secrets/config).

```bash
# Backup
tar -czf ai-builder-backup-$(date +%F).tar.gz \
    -C /var/www/its2pawan-ai-builder storage .env

# Restore (stop the web server first, then):
tar -xzf ai-builder-backup-YYYY-MM-DD.tar.gz \
    -C /var/www/its2pawan-ai-builder
sudo chown -R www-data:www-data /var/www/its2pawan-ai-builder/storage
php /var/www/its2pawan-ai-builder/cli migrate
```

Docker volume backup:

```bash
docker run --rm \
  -v its2pawan-ai-builder-storage:/data \
  -v "$PWD":/backup \
  alpine tar -czf /backup/ai-builder-storage.tar.gz -C /data .
```

Copy backups off the server regularly — a backup on the same disk does
not survive disk failure.

---

## CLI reference

```bash
php cli help
php cli migrate                          # schema create/upgrade (idempotent)
php cli seed                             # Free/Pro/Studio plans if empty
php cli routes                           # method, path, handler table
php cli admin:create <email> [password]  # create or promote an admin
php cli cache:clear                      # clear storage/cache only
php cli serve [port] [--host=127.0.0.1]  # dev server on public/
```

## Troubleshooting

| Symptom | Fix |
| --- | --- |
| Blank page / 500 | Check `storage/logs/php-error.log`; temporarily set `APP_DEBUG=true` in `.env` |
| "attempt to write a readonly database" | `storage/` (and `app.sqlite`) must be writable by the web user: `chown -R www-data:www-data storage && chmod -R 775 storage` |
| `/install` shows 403 | Site already installed (lock file or admin exists) — use `php cli admin:create` |
| CSS/JS 404 | Document root must be `public/`, and nginx `try_files` / Apache `AllowOverride All` must be active |
| php8.2 packages not found | Add ondrej/php PPA or sury.org repo, or install with `PHP_VERSION=8.3` |
| Login loop on HTTPS | Set `APP_URL=https://…` and `SESSION_SECURE=true` in `.env` |
