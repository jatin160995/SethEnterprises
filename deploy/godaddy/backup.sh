#!/usr/bin/env bash
#
# Back up the price panel's SQLite database from GoDaddy to this Mac.
#
#   bash deploy/godaddy/backup.sh
#
# The database is in use (logins and cache live in it too), so copying the file directly could catch
# it mid-write. Instead a one-time PHP script on the server takes a consistent snapshot with SQLite's
# VACUUM INTO, the snapshot is downloaded over SFTP, and both the script and the snapshot are removed
# from the server. The local copy is checked with "PRAGMA integrity_check", and logins and cache are
# cleared from it so it holds only business data.
#
# Backups go to deploy/godaddy/.local/backups/ (git-ignored). They contain purchase prices: keep them
# private. To keep them somewhere else, e.g. a Google Drive or iCloud folder:
#   BACKUP_DIR="$HOME/Library/Mobile Documents/com~apple~CloudDocs/Seth backups" bash deploy/godaddy/backup.sh
#
# Restore (rarely needed): put the site in maintenance first, then upload a backup over
# ~/seth-panel/database/database.sqlite with SFTP. Everyone has to sign in again afterwards.
#
# Needs the SSH key unlocked (ssh-add) and sqlite3 (built into macOS).

set -euo pipefail

SSH_TARGET="${SSH_TARGET:-kizl4i1i5oe6@184.168.96.211}"
SITE_URL="${SITE_URL:-https://www.sethenterprises.in/admin}"
REMOTE_HOME="/home/${SSH_TARGET%@*}"
REMOTE_DB="$REMOTE_HOME/seth-panel/database/database.sqlite"
HERE="$(cd "$(dirname "$0")" && pwd)"
BACKUP_DIR="${BACKUP_DIR:-$HERE/.local/backups}"

fail() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }
sftp_batch() { sftp -o BatchMode=yes -o ConnectTimeout=30 -b - "$SSH_TARGET"; }

command -v sqlite3 >/dev/null || fail "sqlite3 not found"
ssh-add -l >/dev/null 2>&1 || fail "No SSH key unlocked. Run: ssh-add --apple-use-keychain /path/to/id_rsa"

mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"
STAMP="$(date +%Y-%m-%d_%H%M%S)"
OUT="$BACKUP_DIR/seth-panel-$STAMP.sqlite"
TOKEN="$(openssl rand -hex 16)"
RUNNER="_backup-$TOKEN.php"
SNAPSHOT="$REMOTE_HOME/seth-backup-$TOKEN.sqlite"   # outside public_html: never web-reachable
WORK="$(mktemp -d "${TMPDIR:-/tmp}/seth-backup.XXXXXX")"
trap 'rm -rf "${WORK:?}"' EXIT

# 1. One-time snapshot script (deletes itself when it finishes).
cat > "$WORK/$RUNNER" <<PHP
<?php
header('Content-Type: text/plain');
try {
    \$db = new PDO('sqlite:$REMOTE_DB', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    \$db->exec('PRAGMA busy_timeout = 10000');
    \$db->exec("VACUUM INTO '$SNAPSHOT'");
    @chmod('$SNAPSHOT', 0600);
    echo 'SNAPSHOT OK ' . filesize('$SNAPSHOT') . "\n";
} catch (Throwable \$e) {
    @unlink('$SNAPSHOT');
    echo 'SNAPSHOT FAILED: ' . \$e->getMessage() . "\n";
} finally {
    @unlink(__FILE__);
}
PHP

echo "Taking a snapshot on the server..."
sftp_batch >/dev/null <<SFTP
put "$WORK/$RUNNER" public_html/admin/$RUNNER
chmod 644 public_html/admin/$RUNNER
SFTP
RESULT="$(curl -s --max-time 120 "$SITE_URL/$RUNNER" || true)"
if [[ "$RESULT" != "SNAPSHOT OK"* ]]; then
    printf 'rm public_html/admin/%s\nrm %s\n' "$RUNNER" "$SNAPSHOT" | sftp_batch >/dev/null 2>&1 || true
    fail "Snapshot failed on the server: ${RESULT:-no response}"
fi

# 2. Download it and remove it from the server.
echo "Downloading..."
sftp_batch >/dev/null <<SFTP
get "$SNAPSHOT" "$WORK/snapshot.sqlite"
rm "$SNAPSHOT"
SFTP

# 3. Check it, drop logins and cache, and store it.
[[ "$(sqlite3 "$WORK/snapshot.sqlite" 'PRAGMA integrity_check;')" == "ok" ]] || fail "The downloaded copy failed the integrity check"
sqlite3 "$WORK/snapshot.sqlite" <<'SQL'
DELETE FROM sessions;
DELETE FROM cache;
DELETE FROM cache_locks;
VACUUM;
SQL
[[ "$(sqlite3 "$WORK/snapshot.sqlite" 'PRAGMA integrity_check;')" == "ok" ]] || fail "The cleaned copy failed the integrity check"
mv "$WORK/snapshot.sqlite" "$OUT"
chmod 600 "$OUT"

count() { sqlite3 "$OUT" "SELECT COUNT(*) FROM $1;"; }
echo
echo "Backup saved: $OUT ($(du -h "$OUT" | cut -f1 | tr -d ' '))"
echo "  products: $(count products)   categories: $(count categories)   brands: $(count brands)   logins: $(count users)   price changes: $(count price_histories)"
echo "  backups in $(basename "$BACKUP_DIR")/: $(ls "$BACKUP_DIR"/seth-panel-*.sqlite | wc -l | tr -d ' ')"
