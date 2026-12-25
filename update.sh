#!/usr/bin/env bash
#
# Its2Pawan AI Builder — safe updater.
#
#   sudo bash update.sh            # backup, git pull, migrate, clear cache
#   bash update.sh --dry-run       # print every command, change nothing
#
# Environment overrides:
#   APP_DIR       app directory (default: the folder containing this script,
#                 or /var/www/its2pawan-ai-builder when that exists)
#   BACKUP_DIR    where tar backups go (default: $APP_DIR/storage/backups)
#   PHP_BIN       php binary to use (default: php)
#
# Safety: a timestamped tar.gz of storage/ (database included) plus a copy
# of .env is taken BEFORE any code change. Nothing is ever deleted —
# old backups are kept; prune them yourself when disk gets tight.

set -euo pipefail

DRY_RUN=0
for arg in "$@"; do
    case "$arg" in
        --dry-run) DRY_RUN=1 ;;
        -h|--help) sed -n '2,17p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) echo "Unknown argument: $arg (try --dry-run or --help)" >&2; exit 2 ;;
    esac
done

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]:-$0}")" 2>/dev/null && pwd || echo .)"
if [ -z "${APP_DIR:-}" ]; then
    if [ -f "$SCRIPT_DIR/src/bootstrap.php" ]; then
        APP_DIR="$SCRIPT_DIR"
    else
        APP_DIR="/var/www/its2pawan-ai-builder"
    fi
fi
BACKUP_DIR="${BACKUP_DIR:-$APP_DIR/storage/backups}"
PHP_BIN="${PHP_BIN:-php}"
STAMP="$(date +%Y%m%d-%H%M%S)"
BACKUP_FILE="$BACKUP_DIR/backup-$STAMP.tar.gz"

say()  { printf '\n==> %s\n' "$*"; }
info() { printf '    %s\n' "$*"; }
die()  { printf 'ERROR: %s\n' "$*" >&2; exit 1; }
run() {
    if [ "$DRY_RUN" -eq 1 ]; then
        printf '    [dry-run] %s\n' "$*"
    else
        printf '    + %s\n' "$*"
        "$@"
    fi
}

say "Its2Pawan AI Builder updater$([ "$DRY_RUN" -eq 1 ] && echo ' (dry-run: nothing will be changed)')"
info "App dir:    $APP_DIR"
info "Backup:     $BACKUP_FILE"

[ -f "$APP_DIR/src/bootstrap.php" ] || die "$APP_DIR does not look like an Its2Pawan AI Builder install (src/bootstrap.php missing). Set APP_DIR correctly."

# ------------------------------------------------------------- 1. backup first

say "Backing up storage/ (database included) + .env"
run mkdir -p "$BACKUP_DIR"
# tar of storage/ excluding the backups folder itself (no recursion),
# plus .env when present. Paths are stored relative to APP_DIR so a
# restore is simply: tar -xzf backup-*.tar.gz -C "$APP_DIR"
if [ "$DRY_RUN" -eq 1 ]; then
    printf '    [dry-run] tar -czf %s -C %s --exclude=storage/backups storage %s\n' \
        "$BACKUP_FILE" "$APP_DIR" "$([ -f "$APP_DIR/.env" ] && echo .env)"
else
    if [ -f "$APP_DIR/.env" ]; then
        tar -czf "$BACKUP_FILE" -C "$APP_DIR" --exclude='storage/backups' storage .env
    else
        tar -czf "$BACKUP_FILE" -C "$APP_DIR" --exclude='storage/backups' storage
    fi
    info "Backup written: $BACKUP_FILE ($(du -h "$BACKUP_FILE" | cut -f1))"
fi

# ------------------------------------------------------------------ 2. update

say "Updating code"
if [ -d "$APP_DIR/.git" ]; then
    # --ff-only: never creates merge commits or overwrites local changes;
    # it fails loudly instead, and your backup above is already safe.
    run git -C "$APP_DIR" pull --ff-only
else
    info "No .git directory in $APP_DIR — skipping git pull."
    info "Copy the new release files over the old ones yourself (keep .env"
    info "and storage/), then re-run this script for migrate + cache clear."
fi
run chmod +x "$APP_DIR/cli" "$APP_DIR/install.sh" "$APP_DIR/update.sh"

# ------------------------------------------------------- 3. migrate + cache

say "Database migrate + cache clear"
if [ "$(id -u)" -eq 0 ] && id www-data >/dev/null 2>&1 && [ -d "$APP_DIR/storage" ] \
   && { [ "$DRY_RUN" -eq 1 ] || runuser -u www-data -- test -r "$APP_DIR/cli"; }; then
    # Keep storage owned by the web user so php-fpm can write the DB.
    run chown -R www-data:www-data "$APP_DIR/storage"
    run runuser -u www-data -- "$PHP_BIN" "$APP_DIR/cli" migrate
    run runuser -u www-data -- "$PHP_BIN" "$APP_DIR/cli" cache:clear
else
    run "$PHP_BIN" "$APP_DIR/cli" migrate
    run "$PHP_BIN" "$APP_DIR/cli" cache:clear
fi

say "Update complete"
info "Backup kept at: $BACKUP_FILE"
info "Restore (if ever needed): tar -xzf $BACKUP_FILE -C $APP_DIR"
if [ "$DRY_RUN" -eq 1 ]; then
    info "Dry-run only — no backup, pull or migration was performed."
fi
