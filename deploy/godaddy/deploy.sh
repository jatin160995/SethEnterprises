#!/usr/bin/env bash
#
# Deploys the panel to GoDaddy cPanel hosting at https://www.sethenterprises.in/admin
# using only SFTP (the account has no shell access). Run from the project folder on your Mac:
#
#   bash deploy/godaddy/deploy.sh
#
# Needs: the SSH key unlocked in your agent (ssh-add), php and composer on this Mac.
#
# Server layout:
#   ~/seth-panel           the app (code, vendor, .env, database/database.sqlite, storage) – not web-reachable
#   ~/public_html/admin    public files; its .htaccess runs PHP 8.4 for this folder only (WordPress keeps its own)
#
# Local state (git-ignored) lives in deploy/godaddy/.local/:
#   env.production   the server's .env (created on the first run, then reused – edit it here and redeploy)
#   first-login.txt  the owner/staff passwords used for the very first install
#   backups/         database backups; one is taken automatically before every update (see backup.sh)

set -euo pipefail

SSH_TARGET="${SSH_TARGET:-kizl4i1i5oe6@184.168.96.211}"
SITE_URL="${SITE_URL:-https://www.sethenterprises.in/admin}"
# LOCAL_TEST=/some/dir rehearses the whole deploy into a local folder laid out like the server
# (serve it with: php -S 127.0.0.1:8020 -t /some/dir/public_html, and SITE_URL=http://127.0.0.1:8020/admin).
LOCAL_TEST="${LOCAL_TEST:-}"
REMOTE_HOME="${LOCAL_TEST:-/home/${SSH_TARGET%@*}}"
PHP_HANDLER='AddHandler application/x-httpd-alt-php84___lsphp .php'
OWNER_EMAIL="${OWNER_EMAIL:-owner@sethenterprises.in}"
STAFF_EMAIL="${STAFF_EMAIL:-staff@sethenterprises.in}"

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
HERE="$ROOT/deploy/godaddy"
STATE="${LOCAL_TEST:+$LOCAL_TEST/.local}"
STATE="${STATE:-$HERE/.local}"
BUILD="$(mktemp -d "${TMPDIR:-/tmp}/seth-build.XXXXXX")"
trap 'rm -rf "$BUILD"' EXIT

step() { printf '\n\033[1;33m==> %s\033[0m\n' "$*"; }
fail() { printf '\n\033[1;31mERROR: %s\033[0m\n' "$*" >&2; exit 1; }
sftp_batch() { sftp -o BatchMode=yes -o ConnectTimeout=30 -b - "$SSH_TARGET"; }

mkdir -p "$STATE"
[[ -n "$LOCAL_TEST" ]] || ssh-add -l >/dev/null 2>&1 || fail "No SSH key unlocked. Run: ssh-add --apple-use-keychain /path/to/id_rsa"

# Safety net: back up the live database before replacing the app (skip with SKIP_BACKUP=1).
if [[ -z "$LOCAL_TEST" && -f "$STATE/.seeded" && "${SKIP_BACKUP:-}" != 1 ]]; then
    step "Backing up the live database"
    bash "$HERE/backup.sh" || fail "Backup failed, so nothing was deployed. To deploy anyway: SKIP_BACKUP=1 bash deploy/godaddy/deploy.sh"
fi

# ---------------------------------------------------------------------------------------------
step "Copying the project (tracked and new files, nothing git-ignored)"
(cd "$ROOT" && git ls-files -co --exclude-standard) \
    | grep -vE '^(tests/|deploy/|\.claude/|\.github/|AGENTS\.md|CLAUDE\.md|phpunit\.xml|package\.json|vite\.config\.js|\.editorconfig|\.npmrc)' \
    | while IFS= read -r f; do [[ -e "$ROOT/$f" ]] && printf '%s\n' "$f"; done \
    | rsync -a --files-from=- "$ROOT/" "$BUILD/app/"

step "Installing PHP packages (production only)"
(cd "$BUILD/app" && composer install --no-dev --optimize-autoloader --no-interaction --no-progress --quiet)

# ---------------------------------------------------------------------------------------------
step "Server .env"
if [[ ! -f "$STATE/env.production" ]]; then
    cp "$ROOT/.env.example" "$STATE/env.production"
    set_env() { sed -i '' "/^#\{0,1\}[[:space:]]*$1=/d" "$STATE/env.production"; printf '%s="%s"\n' "$1" "$2" >> "$STATE/env.production"; }
    set_env APP_ENV production
    set_env APP_DEBUG false
    set_env APP_KEY "$(cd "$BUILD/app" && php artisan key:generate --show)"
    set_env APP_URL "$SITE_URL"
    set_env LOG_LEVEL warning
    set_env DB_CONNECTION sqlite
    set_env DB_DATABASE "$REMOTE_HOME/seth-panel/database/database.sqlite"
    set_env SESSION_PATH /admin
    set_env SESSION_SECURE_COOKIE true
    set_env QUEUE_CONNECTION sync
    set_env MAIL_MAILER log
    set_env OWNER_EMAIL "$OWNER_EMAIL"
    set_env STAFF_EMAIL "$STAFF_EMAIL"
    set_env OWNER_PASSWORD ""
    set_env STAFF_PASSWORD ""
    set_env SEED_SAMPLE_CATALOG categories
    chmod 600 "$STATE/env.production"
    echo "    Created deploy/godaddy/.local/env.production (kept on this Mac, git-ignored)."
fi
cp "$STATE/env.production" "$BUILD/app/.env"

if [[ ! -f "$STATE/.seeded" ]]; then
    if [[ ! -f "$STATE/first-login.txt" ]]; then
        owner_pw="$(openssl rand -base64 18 | tr -dc 'A-Za-z0-9' | cut -c1-16)"
        staff_pw="$(openssl rand -base64 18 | tr -dc 'A-Za-z0-9' | cut -c1-16)"
        cat > "$STATE/first-login.txt" <<TXT
Seth Enterprises panel – first logins ($SITE_URL)
Change these after signing in (Setup > Team logins).

Owner: $OWNER_EMAIL
Owner password: $owner_pw

Staff: $STAFF_EMAIL
Staff password: $staff_pw
TXT
        chmod 600 "$STATE/first-login.txt"
    fi
    {
        echo "OWNER_PASSWORD=$(awk -F': ' '/^Owner password/ {print $2}' "$STATE/first-login.txt")"
        echo "STAFF_PASSWORD=$(awk -F': ' '/^Staff password/ {print $2}' "$STATE/first-login.txt")"
    } > "$BUILD/app/seed-logins.env"
fi

# ---------------------------------------------------------------------------------------------
step "Preparing public files for public_html/admin"
cat > "$BUILD/app/public/index.php" <<'PHP'
<?php

// Server entry point: the app lives in ~/seth-panel, this folder is ~/public_html/admin.

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

$base = dirname(__DIR__, 2).'/seth-panel';

if (file_exists($maintenance = $base.'/storage/framework/maintenance.php')) {
    require $maintenance;
}

require $base.'/vendor/autoload.php';

/** @var Application $app */
$app = require_once $base.'/bootstrap/app.php';
$app->usePublicPath(__DIR__);

$app->handleRequest(Request::capture());
PHP
{
    printf '# Run PHP 8.4 for this folder only (the WordPress site keeps its own version).\n%s\n\n' "$PHP_HANDLER"
    printf '# Always use HTTPS (login cookies are HTTPS-only).\n<IfModule mod_rewrite.c>\n    RewriteEngine On\n    RewriteCond %%{HTTPS} !=on\n    RewriteRule ^ https://%%{HTTP_HOST}%%{REQUEST_URI} [L,R=301]\n</IfModule>\n\n'
    cat "$ROOT/public/.htaccess"
} > "$BUILD/app/public/.htaccess"

step "Packing"
(cd "$BUILD/app" && zip -qr "$BUILD/seth-release.zip" . -x 'storage/logs/*.log' 'database/*.sqlite*')
echo "    $(du -h "$BUILD/seth-release.zip" | cut -f1) release"

# ---------------------------------------------------------------------------------------------
step "Uploading"
RUNNER="_deploy-$(openssl rand -hex 16).php"
cp "$HERE/deploy-runner.php" "$BUILD/$RUNNER"
if [[ -n "$LOCAL_TEST" ]]; then
    mkdir -p "$LOCAL_TEST/public_html/admin"
    cp "$BUILD/app/public/.htaccess" "$LOCAL_TEST/public_html/admin/.htaccess"
    cp "$BUILD/seth-release.zip" "$LOCAL_TEST/seth-release.zip"
    cp "$BUILD/$RUNNER" "$LOCAL_TEST/public_html/admin/$RUNNER"
else
    sftp_batch >/dev/null <<SFTP
-mkdir public_html/admin
put $BUILD/app/public/.htaccess public_html/admin/.htaccess
put $BUILD/seth-release.zip seth-release.zip
put $BUILD/$RUNNER public_html/admin/$RUNNER
SFTP
fi
echo "    Uploaded."

step "Running the deploy on the server"
OUTPUT="$(curl -s --max-time 600 "$SITE_URL/$RUNNER" || true)"
printf '%s\n' "$OUTPUT" | sed 's/^/    /'

if ! grep -q '^DEPLOY OK' <<<"$OUTPUT"; then
    fail "The deploy did not finish. The output above says why."
fi
grep -q '^SEEDED' <<<"$OUTPUT" && touch "$STATE/.seeded"

step "Checking the site"
code="$(curl -s -o /dev/null -w '%{http_code}' "$SITE_URL/login")"
[[ "$code" == 200 ]] || fail "$SITE_URL/login answered HTTP $code"
printf '\n\033[1;32mDone: %s\033[0m\n' "$SITE_URL"
[[ -f "$STATE/first-login.txt" ]] && echo "First logins: $STATE/first-login.txt"
exit 0
