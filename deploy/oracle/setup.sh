#!/usr/bin/env bash
#
# One-time setup of the Seth Enterprises price panel on an Oracle Cloud "Always Free" VM
# running Ubuntu 24.04 or newer (Ampere A1 Arm or AMD E2.1.Micro).
#
# Installs PHP-FPM, Caddy (automatic HTTPS), SQLite and Composer from Ubuntu's own repositories,
# opens ports 80/443 in the VM firewall, deploys the app from GitHub and sets up daily backups.
# Safe to run again: it skips what is already done.
#
# Run as the default "ubuntu" user:
#   curl -fsSLO https://raw.githubusercontent.com/jatin160995/SethEnterprises/main/deploy/oracle/setup.sh
#   bash setup.sh
#
# Optional overrides: DOMAIN, OWNER_EMAIL, STAFF_EMAIL, SAMPLE_DATA=yes|no, REPO_URL, BRANCH, APP_DIR.

set -euo pipefail

REPO_URL="${REPO_URL:-https://github.com/jatin160995/SethEnterprises.git}"
BRANCH="${BRANCH:-main}"
APP_DIR="${APP_DIR:-/var/www/seth}"
APP_HOME="/var/lib/seth-home"   # HOME for the www-data user (composer cache, git config)
BACKUP_DIR="/var/backups/seth"

step() { printf '\n\033[1;33m==> %s\033[0m\n' "$*"; }
info() { printf '    %s\n' "$*"; }
fail() { printf '\n\033[1;31mERROR: %s\033[0m\n' "$*" >&2; exit 1; }

# Runs a command as www-data, which owns the app and runs PHP-FPM.
as_app() { sudo -u www-data env HOME="$APP_HOME" COMPOSER_HOME="$APP_HOME/.composer" "$@"; }

ask() { # ask VAR "Question" "default"
    local var="$1" question="$2" default="$3" answer
    if [[ -n "${!var:-}" ]]; then return; fi
    if [[ -r /dev/tty ]]; then
        read -r -p "$question [$default]: " answer </dev/tty || true
    fi
    printf -v "$var" '%s' "${answer:-$default}"
}

[[ $EUID -ne 0 ]] || fail "Run this as the normal 'ubuntu' user (it uses sudo where needed), not as root."
command -v apt-get >/dev/null || fail "This script is for Ubuntu."
sudo -v

# ---------------------------------------------------------------------------------------------
step "Questions (press Enter to accept the default)"

PUBLIC_IP="$(curl -fsS --max-time 10 https://api.ipify.org || true)"
DEFAULT_DOMAIN="${PUBLIC_IP:+${PUBLIC_IP//./-}.sslip.io}"
info "Without your own domain, a free <ip>.sslip.io address is used (it points to this server)."
info "With a domain, first add a DNS 'A' record pointing to ${PUBLIC_IP:-this server's public IP}."
ask DOMAIN "Website address" "${DEFAULT_DOMAIN:-}"
[[ -n "$DOMAIN" ]] || fail "No website address given and the public IP could not be detected."
DOMAIN="${DOMAIN#http://}"; DOMAIN="${DOMAIN#https://}"; DOMAIN="${DOMAIN%%/*}"
ask OWNER_EMAIL "Owner login email" "owner@${DOMAIN}"
ask STAFF_EMAIL "First staff login email" "staff@${DOMAIN}"
ask SAMPLE_DATA "Load the sample products? (yes/no)" "no"

# ---------------------------------------------------------------------------------------------
step "Swap space (lets Composer run on 1 GB machines)"
if [[ "$(swapon --show --noheadings | wc -l)" -eq 0 ]]; then
    sudo fallocate -l 2G /swapfile
    sudo chmod 600 /swapfile
    sudo mkswap /swapfile >/dev/null
    sudo swapon /swapfile
    grep -q '^/swapfile ' /etc/fstab || echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab >/dev/null
    info "2 GB swap file added."
else
    info "Swap already present."
fi

# ---------------------------------------------------------------------------------------------
step "Installing PHP, Caddy, SQLite, Composer (this takes a few minutes)"
export DEBIAN_FRONTEND=noninteractive
echo iptables-persistent iptables-persistent/autosave_v4 boolean true | sudo debconf-set-selections
echo iptables-persistent iptables-persistent/autosave_v6 boolean true | sudo debconf-set-selections
sudo apt-get update -qq
sudo apt-get install -y -qq \
    git unzip curl sqlite3 caddy composer iptables-persistent \
    php-fpm php-cli php-sqlite3 php-mbstring php-xml php-intl php-zip php-curl php-bcmath >/dev/null

PHP_VERSION="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
php -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);' || fail "PHP $PHP_VERSION is too old (8.3+ needed). Use Ubuntu 24.04 or newer."
PHP_FPM="php${PHP_VERSION}-fpm"
PHP_SOCKET="/run/php/php${PHP_VERSION}-fpm.sock"
info "PHP $PHP_VERSION, $(caddy version | cut -d' ' -f1) Caddy, Composer $(composer --version 2>/dev/null | awk '{print $3}')"

# Bigger Excel uploads and a little more memory for imports/exports.
sudo tee "/etc/php/${PHP_VERSION}/fpm/conf.d/99-seth.ini" >/dev/null <<'INI'
upload_max_filesize = 20M
post_max_size = 25M
memory_limit = 256M
expose_php = Off
INI

# ---------------------------------------------------------------------------------------------
step "Opening ports 80 and 443 in the VM firewall"
# Oracle's Ubuntu images reject everything except SSH with an iptables REJECT rule.
for port in 80 443; do
    if sudo iptables -C INPUT -p tcp --dport "$port" -m state --state NEW -j ACCEPT 2>/dev/null; then
        info "Port $port already open."
        continue
    fi
    reject_line="$(sudo iptables -L INPUT --line-numbers -n | awk '$2 == "REJECT" {print $1; exit}')"
    if [[ -n "$reject_line" ]]; then
        sudo iptables -I INPUT "$reject_line" -p tcp --dport "$port" -m state --state NEW -j ACCEPT
    else
        sudo iptables -A INPUT -p tcp --dport "$port" -m state --state NEW -j ACCEPT
    fi
    info "Port $port opened."
done
sudo netfilter-persistent save >/dev/null 2>&1 || true

# ---------------------------------------------------------------------------------------------
step "Downloading the app into $APP_DIR"
cd /   # www-data cannot read /home/ubuntu, and git needs a readable working directory
sudo mkdir -p "$APP_HOME" "$BACKUP_DIR" "$(dirname "$APP_DIR")"
sudo chown www-data:www-data "$APP_HOME" "$BACKUP_DIR"
if [[ -d "$APP_DIR/.git" ]]; then
    as_app git -C "$APP_DIR" pull --ff-only origin "$BRANCH"
else
    sudo mkdir -p "$APP_DIR"
    sudo chown www-data:www-data "$APP_DIR"
    as_app git clone --branch "$BRANCH" "$REPO_URL" "$APP_DIR"
fi
cd "$APP_DIR"

step "Installing PHP packages"
as_app composer install --no-dev --optimize-autoloader --no-interaction --no-progress

# ---------------------------------------------------------------------------------------------
step "Configuring .env"
FIRST_INSTALL=no
[[ -f database/database.sqlite ]] || FIRST_INSTALL=yes
[[ -f .env ]] || as_app cp .env.example .env

set_env() { # set_env KEY VALUE  (replaces or appends; values are quoted)
    local key="$1" value="$2"
    as_app sed -i "/^#\?\s*${key}=/d" .env
    printf '%s="%s"\n' "$key" "$value" | as_app tee -a .env >/dev/null
}
set_env APP_ENV production
set_env APP_DEBUG false
set_env APP_URL "https://${DOMAIN}"
set_env LOG_LEVEL warning
set_env DB_CONNECTION sqlite
set_env DB_DATABASE "${APP_DIR}/database/database.sqlite"
set_env SESSION_SECURE_COOKIE true
set_env OWNER_EMAIL "$OWNER_EMAIL"
set_env STAFF_EMAIL "$STAFF_EMAIL"
set_env SEED_SAMPLE_CATALOG "$([[ "$SAMPLE_DATA" =~ ^[Yy] ]] && echo true || echo false)"
# Passwords are never stored in .env on the server: the seeder generates and prints them once.
set_env OWNER_PASSWORD ""
set_env STAFF_PASSWORD ""
# .env is readable by www-data only, so check the key as www-data. Never replace an existing key.
if ! as_app grep -qE '^APP_KEY="?base64:' .env; then
    as_app php artisan key:generate --force
fi
as_app chmod 640 .env

# ---------------------------------------------------------------------------------------------
step "Setting up the database"
as_app touch database/database.sqlite
as_app php artisan config:clear >/dev/null   # the seeder reads .env directly; cached config would hide it
as_app php artisan migrate --force
if [[ "$FIRST_INSTALL" == yes ]]; then
    printf '\n\033[1;32m    Save these passwords now. They are shown only once:\033[0m\n'
    as_app php artisan db:seed --force
else
    info "Existing database kept (logins and products unchanged)."
fi

step "Optimising"
as_app php artisan optimize
as_app php artisan filament:optimize

# ---------------------------------------------------------------------------------------------
step "Web server (Caddy, automatic HTTPS)"
sudo tee /etc/caddy/Caddyfile >/dev/null <<CADDY
${DOMAIN} {
    root * ${APP_DIR}/public
    encode zstd gzip
    php_fastcgi unix/${PHP_SOCKET}
    file_server
    header -Server
}
CADDY
sudo usermod -aG www-data caddy   # lets Caddy use PHP-FPM's socket
sudo systemctl enable --now "$PHP_FPM" caddy >/dev/null 2>&1
sudo systemctl restart "$PHP_FPM"
sudo systemctl restart caddy

# ---------------------------------------------------------------------------------------------
step "Daily database backup (kept 14 days in $BACKUP_DIR)"
sudo tee /etc/cron.d/seth-backup >/dev/null <<CRON
# Seth Enterprises: daily SQLite backup at 02:15 server time, keep 14 days.
15 2 * * * www-data sqlite3 ${APP_DIR}/database/database.sqlite ".backup '${BACKUP_DIR}/db-\$(date +\%F).sqlite'" && find ${BACKUP_DIR} -name 'db-*.sqlite' -mtime +14 -delete
CRON
info "Copy them off the server now and then (see the guide)."

# ---------------------------------------------------------------------------------------------
step "Checking the site"
ok=no
for _ in $(seq 1 20); do
    code="$(curl -s -o /dev/null -w '%{http_code}' --resolve "${DOMAIN}:443:127.0.0.1" "https://${DOMAIN}/login" || true)"
    if [[ "$code" == 200 ]]; then ok=yes; break; fi
    sleep 3
done

if [[ "$ok" == yes ]]; then
    printf '\n\033[1;32mDone! Open https://%s and sign in as %s\033[0m\n' "$DOMAIN" "$OWNER_EMAIL"
else
    printf '\n\033[1;31mThe app is installed, but https://%s did not answer yet.\033[0m\n' "$DOMAIN"
    info "Most likely the HTTPS certificate could not be issued. Check:"
    info " 1. Oracle console: the subnet's security list allows TCP 80 and 443 from 0.0.0.0/0."
    info " 2. With your own domain: its A record points to ${PUBLIC_IP:-this server}."
    info " 3. Caddy's log: sudo journalctl -u caddy -n 50 --no-pager"
    info "Then run: sudo systemctl restart caddy"
fi
info "To update later: bash ${APP_DIR}/deploy/oracle/update.sh"
