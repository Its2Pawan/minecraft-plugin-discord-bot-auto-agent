#!/usr/bin/env bash
#
# Its2Pawan AI Builder — one-command installer for Ubuntu / Debian.
#
#   curl -fsSL https://raw.githubusercontent.com/Its2Pawan/its2pawan-ai-builder-php/main/install.sh | sudo bash
#   sudo bash install.sh                 # interactive prompts
#   sudo DOMAIN=builder.example.com ADMIN_EMAIL=you@example.com bash install.sh
#   bash install.sh --dry-run            # print every command, change nothing
#
# Environment overrides:
#   DOMAIN          public domain (prompted when unset and a TTY is present)
#   ADMIN_EMAIL     first admin account email (prompted when unset)
#   ADMIN_PASSWORD  first admin password (prompted hidden when unset;
#                   leave unset in non-interactive runs to skip creation —
#                   registering with ADMIN_EMAIL also grants admin)
#   REPO_URL        git URL to clone when not run from a checkout
#   APP_DIR         install directory   (default /var/www/its2pawan-ai-builder)
#   PHP_VERSION     PHP branch          (default 8.2)
#   ENABLE_SSL      yes|no — certbot HTTPS (prompted when unset)
#
# Idempotent: re-running never deletes the database, storage/ or an
# existing .env; it only refreshes code, packages and the nginx vhost.

set -euo pipefail

DRY_RUN=0
for arg in "$@"; do
    case "$arg" in
        --dry-run) DRY_RUN=1 ;;
        -h|--help)
            sed -n '2,24p' "$0" | sed 's/^# \{0,1\}//'
            exit 0
            ;;
        *)
            echo "Unknown argument: $arg (try --dry-run or --help)" >&2
            exit 2
            ;;
    esac
done

APP_DIR="${APP_DIR:-/var/www/its2pawan-ai-builder}"
PHP_VERSION="${PHP_VERSION:-8.2}"
REPO_URL="${REPO_URL:-https://github.com/Its2Pawan/its2pawan-ai-builder-php.git}"
DOMAIN="${DOMAIN:-}"
ADMIN_EMAIL="${ADMIN_EMAIL:-}"
ADMIN_PASSWORD="${ADMIN_PASSWORD:-}"
ENABLE_SSL="${ENABLE_SSL:-}"
SUDO=()
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]:-$0}")" 2>/dev/null && pwd || echo .)"

# ------------------------------------------------------------------ helpers

say()  { printf '\n==> %s\n' "$*"; }
info() { printf '    %s\n' "$*"; }
warn() { printf '    WARNING: %s\n' "$*" >&2; }
die()  { printf 'ERROR: %s\n' "$*" >&2; exit 1; }

# Run a command, or only print it in --dry-run mode.
run() {
    if [ "$DRY_RUN" -eq 1 ]; then
        printf '    [dry-run] %s\n' "$*"
    else
        printf '    + %s\n' "$*"
        "$@"
    fi
}

# Write stdin to a file (creating parent dirs), or print it in dry-run.
write_file() {
    local path="$1" mode="${2:-644}"
    if [ "$DRY_RUN" -eq 1 ]; then
        printf '    [dry-run] write %s (mode %s) with content:\n' "$path" "$mode"
        sed 's/^/        | /'
    else
        "${SUDO[@]}" mkdir -p "$(dirname "$path")"
        "${SUDO[@]}" tee "$path" >/dev/null
        "${SUDO[@]}" chmod "$mode" "$path"
        printf '    + wrote %s\n' "$path"
    fi
}

is_tty() { [ -t 0 ] && [ "$DRY_RUN" -eq 0 ]; }

prompt() { # prompt VAR "Question" "default"
    local var="$1" question="$2" default="${3:-}" answer=""
    if [ -n "${!var:-}" ]; then
        return 0
    fi
    if is_tty; then
        if [ -n "$default" ]; then
            read -r -p "$question [$default]: " answer || true
        else
            read -r -p "$question: " answer || true
        fi
    fi
    printf -v "$var" '%s' "${answer:-$default}"
}

# -------------------------------------------------------------------- checks

say "Its2Pawan AI Builder installer$([ "$DRY_RUN" -eq 1 ] && echo ' (dry-run: nothing will be changed)')"

OS_ID="unknown"
if [ -r /etc/os-release ]; then
    # shellcheck disable=SC1091
    OS_ID="$(. /etc/os-release && echo "${ID:-unknown}")"
fi
case "$OS_ID" in
    ubuntu|debian)
        info "Operating system: $OS_ID (supported)"
        ;;
    *)
        if [ "$DRY_RUN" -eq 1 ]; then
            warn "OS '$OS_ID' is not Ubuntu/Debian — a real run would stop here."
        else
            die "Unsupported OS '$OS_ID'. This installer supports Ubuntu and Debian only. See docs/INSTALL.md for manual/Docker installs."
        fi
        ;;
esac

if [ "$(id -u)" -ne 0 ]; then
    if command -v sudo >/dev/null 2>&1; then
        SUDO=(sudo)
        info "Not running as root — privileged commands will use sudo."
    elif [ "$DRY_RUN" -eq 1 ]; then
        warn "Not root and no sudo found — a real run would stop here."
    else
        die "Please run as root (sudo bash install.sh)."
    fi
fi
# In dry-run, show the sudo prefix that a real run would use.
[ "$DRY_RUN" -eq 1 ] && [ "$(id -u)" -ne 0 ] && SUDO=(sudo)
# Run a command as the web-server user (root: runuser, otherwise sudo -u).
if [ "$(id -u)" -eq 0 ]; then
    AS_WWW=(runuser -u www-data --)
else
    AS_WWW=(sudo -u www-data)
fi

# ------------------------------------------------------------------- prompts

prompt DOMAIN      "Domain for the site (DNS must point to this server)" "builder.example.com"
prompt ADMIN_EMAIL "Admin email (first admin account)" "admin@${DOMAIN}"
prompt ENABLE_SSL  "Enable HTTPS with Let's Encrypt (certbot)? yes/no" "no"

case "$DOMAIN" in
    *[!A-Za-z0-9.-]*|"") die "Invalid DOMAIN: '$DOMAIN'" ;;
esac
case "$ADMIN_EMAIL" in
    *@*.*) : ;;
    *) die "Invalid ADMIN_EMAIL: '$ADMIN_EMAIL'" ;;
esac
ENABLE_SSL="$(printf '%s' "$ENABLE_SSL" | tr '[:upper:]' '[:lower:]')"
case "$ENABLE_SSL" in yes|y|true|1) ENABLE_SSL=yes ;; *) ENABLE_SSL=no ;; esac
if [ "$ENABLE_SSL" = "yes" ]; then
    case "$DOMAIN" in
        *.example.com|example.com|localhost|127.0.0.1)
            warn "DOMAIN '$DOMAIN' cannot get a Let's Encrypt certificate — skipping SSL."
            ENABLE_SSL=no
            ;;
    esac
fi

APP_URL="http://${DOMAIN}"
[ "$ENABLE_SSL" = "yes" ] && APP_URL="https://${DOMAIN}"
info "Domain:      $DOMAIN"
info "Admin email: $ADMIN_EMAIL"
info "Install dir: $APP_DIR"
info "PHP:         $PHP_VERSION (php-fpm + nginx)"
info "HTTPS:       $ENABLE_SSL"

# ------------------------------------------------------------------ packages

say "Installing system packages (nginx, PHP $PHP_VERSION, extensions)"
run "${SUDO[@]}" apt-get update -y
run "${SUDO[@]}" env DEBIAN_FRONTEND=noninteractive apt-get install -y \
    nginx git curl unzip rsync openssl ca-certificates \
    "php${PHP_VERSION}-fpm" "php${PHP_VERSION}-cli" \
    "php${PHP_VERSION}-sqlite3" "php${PHP_VERSION}-curl" \
    "php${PHP_VERSION}-zip" "php${PHP_VERSION}-mbstring" \
    "php${PHP_VERSION}-xml" "php${PHP_VERSION}-gd"
info "If php${PHP_VERSION} packages are missing on your release, add the"
info "ondrej/php PPA (Ubuntu) or sury.org repo (Debian), or set PHP_VERSION=8.3."

# ------------------------------------------------------------------ app code

say "Installing application code into $APP_DIR"
if [ "$DRY_RUN" -eq 0 ] && [ -d "$APP_DIR/.git" ]; then
    info "Existing git checkout found — updating in place (data untouched)."
    run "${SUDO[@]}" git -C "$APP_DIR" pull --ff-only
elif [ -f "$SCRIPT_DIR/src/bootstrap.php" ] && [ "$SCRIPT_DIR" != "$APP_DIR" ]; then
    info "Running from a checkout ($SCRIPT_DIR) — copying code (keeps .env + database)."
    run "${SUDO[@]}" mkdir -p "$APP_DIR"
    run "${SUDO[@]}" rsync -a \
        --exclude '.git/' --exclude '.env' \
        --exclude 'storage/*.sqlite' --exclude 'storage/*.sqlite-*' \
        --exclude 'storage/logs/*.log' \
        "$SCRIPT_DIR"/ "$APP_DIR"/
elif [ "$DRY_RUN" -eq 1 ] && [ -d "$APP_DIR/.git" ]; then
    run "${SUDO[@]}" git -C "$APP_DIR" pull --ff-only
else
    info "Cloning $REPO_URL"
    run "${SUDO[@]}" mkdir -p "$(dirname "$APP_DIR")"
    if [ "$DRY_RUN" -eq 1 ]; then
        run "${SUDO[@]}" git clone "$REPO_URL" "$APP_DIR"
    elif [ -d "$APP_DIR" ] && [ -n "$(ls -A "$APP_DIR" 2>/dev/null)" ]; then
        die "$APP_DIR already exists and is not a git checkout. Move it aside or set APP_DIR to a fresh path. Nothing was deleted."
    else
        run "${SUDO[@]}" git clone "$REPO_URL" "$APP_DIR"
    fi
fi
run "${SUDO[@]}" chmod +x "$APP_DIR/cli" "$APP_DIR/install.sh" "$APP_DIR/update.sh"
# Code must be readable by php-fpm (www-data) even when copied from a
# checkout with tight permissions. .env (640) and storage/ (775, www-data)
# are tightened again below, after this.
run "${SUDO[@]}" chmod 755 "$APP_DIR"
run "${SUDO[@]}" chmod -R a+rX "$APP_DIR"

# ----------------------------------------------------------------------- .env

say "Environment file (.env)"
if [ "$DRY_RUN" -eq 0 ] && [ -f "$APP_DIR/.env" ]; then
    info "Existing .env kept as-is (APP_KEY and secrets preserved)."
else
    if [ "$DRY_RUN" -eq 1 ]; then
        APP_KEY="<generated: openssl rand -hex 32>"
    else
        APP_KEY="$(openssl rand -hex 32)"
    fi
    # shellcheck disable=SC2086
    write_file "$APP_DIR/.env" 640 <<EOF
# Its2Pawan AI Builder — generated by install.sh. Never commit this file.
APP_NAME="Its2Pawan AI Builder"
APP_ENV=production
APP_DEBUG=false
APP_URL=${APP_URL}
APP_KEY=${APP_KEY}
ADMIN_EMAIL=${ADMIN_EMAIL}
SIGNUP_CREDITS=100
DB_DRIVER=sqlite
DB_PATH=
SANDBOX_QUOTA_MB=50
SESSION_NAME=its2pawan_session
SESSION_LIFETIME=0
SESSION_SECURE=$([ "$ENABLE_SSL" = "yes" ] && echo true || echo false)
CURRENCY=INR
EOF
    run "${SUDO[@]}" chown "root:www-data" "$APP_DIR/.env"
fi

# -------------------------------------------------------------------- storage

say "Storage directories + permissions (www-data)"
run "${SUDO[@]}" mkdir -p "$APP_DIR/storage/logs" "$APP_DIR/storage/projects" \
    "$APP_DIR/storage/sandboxes" "$APP_DIR/storage/cache" "$APP_DIR/storage/backups"
run "${SUDO[@]}" chown -R www-data:www-data "$APP_DIR/storage"
run "${SUDO[@]}" chmod -R 775 "$APP_DIR/storage"

# ---------------------------------------------------------------------- nginx

say "nginx virtual host for $DOMAIN"
NGINX_SITE="/etc/nginx/sites-available/its2pawan-ai-builder.conf"
# shellcheck disable=SC2086
write_file "$NGINX_SITE" 644 <<EOF
server {
    listen 80;
    listen [::]:80;
    server_name ${DOMAIN};

    # Only public/ is web-accessible: .env, src/ and storage/ stay private.
    root ${APP_DIR}/public;
    index index.php;

    client_max_body_size 32m;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location ~ \\.php\$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php${PHP_VERSION}-fpm.sock;
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        include fastcgi_params;
    }

    # Never serve dotfiles (.env, .git, ...) or the database.
    location ~ /\\. { deny all; }
    location ~* \\.(sqlite|log|sql)\$ { deny all; }

    access_log /var/log/nginx/its2pawan-ai-builder.access.log;
    error_log  /var/log/nginx/its2pawan-ai-builder.error.log;
}
EOF
run "${SUDO[@]}" ln -sf "$NGINX_SITE" /etc/nginx/sites-enabled/its2pawan-ai-builder.conf
run "${SUDO[@]}" nginx -t
run "${SUDO[@]}" systemctl enable --now "php${PHP_VERSION}-fpm" nginx
run "${SUDO[@]}" systemctl reload nginx

# ------------------------------------------------------------ migrate + seed

say "Database migrate + seed"
run "${AS_WWW[@]}" "php${PHP_VERSION}" "$APP_DIR/cli" migrate
run "${AS_WWW[@]}" "php${PHP_VERSION}" "$APP_DIR/cli" seed

# ---------------------------------------------------------------- admin user

say "Admin account ($ADMIN_EMAIL)"
if [ -z "$ADMIN_PASSWORD" ] && is_tty; then
    read -r -s -p "Admin password (min 8 chars, blank = create later by registering): " ADMIN_PASSWORD || true
    echo
fi
if [ -n "$ADMIN_PASSWORD" ]; then
    if [ "$DRY_RUN" -eq 1 ]; then
        printf '    [dry-run] %s php%s %s/cli admin:create %s ********\n' \
            "${AS_WWW[*]}" "$PHP_VERSION" "$APP_DIR" "$ADMIN_EMAIL"
    else
        printf '    + creating/promoting admin %s (password hidden)\n' "$ADMIN_EMAIL"
        "${AS_WWW[@]}" "php${PHP_VERSION}" "$APP_DIR/cli" admin:create "$ADMIN_EMAIL" "$ADMIN_PASSWORD"
    fi
    ADMIN_PASSWORD=""
else
    info "No password given — register at ${APP_URL}/register with $ADMIN_EMAIL"
    info "and that account automatically becomes admin. Or run later:"
    info "  sudo -u www-data php${PHP_VERSION} $APP_DIR/cli admin:create $ADMIN_EMAIL"
fi

# Lock the web installer: this CLI install counts as installed.
if [ "$DRY_RUN" -eq 1 ]; then
    printf '    [dry-run] touch %s/storage/installed.lock (closes the /install web installer)\n' "$APP_DIR"
else
    "${AS_WWW[@]}" touch "$APP_DIR/storage/installed.lock"
    info "Web installer locked (storage/installed.lock)."
fi

# --------------------------------------------------------------------- certbot

if [ "$ENABLE_SSL" = "yes" ]; then
    say "HTTPS via Let's Encrypt (certbot)"
    run "${SUDO[@]}" env DEBIAN_FRONTEND=noninteractive apt-get install -y certbot python3-certbot-nginx
    run "${SUDO[@]}" certbot --nginx -d "$DOMAIN" --non-interactive --agree-tos \
        -m "$ADMIN_EMAIL" --redirect
    run "${SUDO[@]}" systemctl reload nginx
fi

# ----------------------------------------------------------------------- done

say "Done — Its2Pawan AI Builder is installed"
info "Site:      $APP_URL"
info "Admin:     $APP_URL/admin  (login: $APP_URL/login)"
info "App dir:   $APP_DIR"
info "Update:    sudo bash $APP_DIR/update.sh"
info "CLI help:  php $APP_DIR/cli help"
if [ "$DRY_RUN" -eq 1 ]; then
    info "Dry-run only — no packages, files or services were changed."
fi
