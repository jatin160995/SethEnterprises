#!/usr/bin/env bash
#
# Free Let's Encrypt certificate for sethenterprises.in + www, for GoDaddy cPanel without AutoSSL.
# Let's Encrypt checks domain ownership by fetching a file over HTTP; this script uploads that file
# over SFTP and removes it afterwards. Certificates last 90 days: run this again every ~60 days.
#
#   bash deploy/godaddy/ssl.sh                 # get or renew the certificate
#   bash deploy/godaddy/ssl.sh issue --dry-run # rehearse against Let's Encrypt's test server
#   bash deploy/godaddy/ssl.sh copy cert       # copy the certificate to the clipboard
#   bash deploy/godaddy/ssl.sh copy key        # copy the private key to the clipboard
#   bash deploy/godaddy/ssl.sh copy bundle     # copy the CA bundle to the clipboard
#   bash deploy/godaddy/ssl.sh status          # show the certificate the live site is using
#
# Then in cPanel: Security > SSL/TLS > Manage SSL sites > Install an SSL Website, pick sethenterprises.in,
# paste the three parts into Certificate (CRT), Private Key (KEY), Certificate Authority Bundle (CABUNDLE)
# and click Install Certificate.
#
# Needs: certbot (brew install certbot) and the SSH key unlocked (ssh-add).
# Certbot's files, including the private key, stay in deploy/godaddy/.local/letsencrypt (git-ignored).

set -euo pipefail

SSH_TARGET="${SSH_TARGET:-kizl4i1i5oe6@184.168.96.211}"
DOMAINS=(sethenterprises.in www.sethenterprises.in)
WEBROOT="public_html"   # the document root of both names on the server

HERE="$(cd "$(dirname "$0")" && pwd)"
LE_DIR="$HERE/.local/letsencrypt"
LIVE="$LE_DIR/config/live/${DOMAINS[0]}"

sftp_batch() { sftp -o BatchMode=yes -o ConnectTimeout=30 -b - "$SSH_TARGET" >/dev/null; }

ACTION="${1:-issue}"
shift || true

case "$ACTION" in
    auth-hook)
        # Called by certbot with CERTBOT_TOKEN and CERTBOT_VALIDATION set.
        tmp="$(mktemp)"
        printf '%s' "$CERTBOT_VALIDATION" > "$tmp"
        # "-mkdir" may report that the folder already exists; that is expected, so hide it.
        sftp_batch 2> >(grep -v 'remote mkdir' >&2) <<SFTP
-mkdir $WEBROOT/.well-known
-mkdir $WEBROOT/.well-known/acme-challenge
put $tmp $WEBROOT/.well-known/acme-challenge/$CERTBOT_TOKEN
chmod 644 $WEBROOT/.well-known/acme-challenge/$CERTBOT_TOKEN
SFTP
        rm -f "$tmp"
        ;;

    cleanup-hook)
        sftp_batch <<SFTP || true
-rm $WEBROOT/.well-known/acme-challenge/$CERTBOT_TOKEN
SFTP
        ;;

    issue)
        command -v certbot >/dev/null || { echo "Install certbot first: brew install certbot" >&2; exit 1; }
        ssh-add -l >/dev/null 2>&1 || { echo "Unlock the SSH key first: ssh-add --apple-use-keychain /path/to/id_rsa" >&2; exit 1; }
        mkdir -p "$LE_DIR"
        chmod 700 "$HERE/.local" "$LE_DIR"
        args=()
        for d in "${DOMAINS[@]}"; do args+=(-d "$d"); done
        certbot certonly \
            --config-dir "$LE_DIR/config" --work-dir "$LE_DIR/work" --logs-dir "$LE_DIR/logs" \
            --manual --preferred-challenges http \
            --manual-auth-hook "bash '$HERE/ssl.sh' auth-hook" \
            --manual-cleanup-hook "bash '$HERE/ssl.sh' cleanup-hook" \
            --key-type rsa --rsa-key-size 2048 \
            --agree-tos --register-unsafely-without-email \
            --non-interactive --keep-until-expiring \
            "${args[@]}" "$@"   # extra certbot options, e.g. --dry-run (rehearsal against Let's Encrypt staging)
        [[ " $* " == *" --dry-run "* ]] && exit 0
        echo
        openssl x509 -in "$LIVE/cert.pem" -noout -subject -ext subjectAltName -enddate
        echo
        echo "Next: install it in cPanel (SSL/TLS > Manage SSL sites). Copy each part with:"
        echo "  bash deploy/godaddy/ssl.sh copy cert | key | bundle"
        ;;

    copy)
        case "${1:-}" in
            cert) file="$LIVE/cert.pem" ;;
            key) file="$LIVE/privkey.pem" ;;
            bundle) file="$LIVE/chain.pem" ;;
            *) echo "Usage: ssl.sh copy cert|key|bundle" >&2; exit 1 ;;
        esac
        pbcopy < "$file"
        echo "Copied $(basename "$file") to the clipboard."
        ;;

    status)
        echo | openssl s_client -connect "${DOMAINS[0]}:443" -servername "${DOMAINS[1]}" 2>/dev/null \
            | openssl x509 -noout -issuer -subject -enddate
        ;;

    *)
        echo "Usage: ssl.sh [issue|copy cert|copy key|copy bundle|status]" >&2
        exit 1
        ;;
esac
