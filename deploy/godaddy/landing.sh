#!/usr/bin/env bash
#
# Upload the static landing page (landing/) to the GoDaddy site root, public_html.
# It only adds or replaces the landing page's own files: /admin (the price panel) and
# .well-known (SSL verification) are never touched.
#
#   bash deploy/godaddy/landing.sh
#
# Needs the SSH key unlocked (ssh-add). Preview locally with: php -S 127.0.0.1:8090 -t landing

set -euo pipefail

SSH_TARGET="${SSH_TARGET:-kizl4i1i5oe6@184.168.96.211}"
SITE_URL="https://www.sethenterprises.in"
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
SRC="$ROOT/landing"

[[ -f "$SRC/index.html" ]] || { echo "Missing $SRC/index.html" >&2; exit 1; }
ssh-add -l >/dev/null 2>&1 || { echo "Unlock the SSH key first: ssh-add --apple-use-keychain /path/to/id_rsa" >&2; exit 1; }

batch="$(mktemp)"
trap 'rm -f "$batch"' EXIT
{
    echo "-mkdir public_html/assets"
    (cd "$SRC" && find . -type f ! -name '.DS_Store' | sed 's|^\./||' | sort) | while read -r f; do
        echo "put \"$SRC/$f\" \"public_html/$f\""
        echo "chmod 644 \"public_html/$f\""
    done
} > "$batch"

echo "Uploading $(grep -c '^put' "$batch") files to public_html..."
sftp -o BatchMode=yes -o ConnectTimeout=30 -b "$batch" "$SSH_TARGET" 2> >(grep -v 'remote mkdir' >&2) >/dev/null

code="$(curl -s -o /dev/null -w '%{http_code}' "$SITE_URL/")"
echo "Home page: HTTP $code"
[[ "$code" == 200 ]] || { echo "The home page did not return 200." >&2; exit 1; }
# The root .htaccess also applies to /admin: make sure the panel still opens.
admin="$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' "$SITE_URL/admin/")"
echo "Panel /admin/: HTTP $admin"
[[ "$admin" == "302 $SITE_URL/admin/login" ]] || { echo "/admin/ no longer redirects to the login page." >&2; exit 1; }
echo "Done: $SITE_URL/"
