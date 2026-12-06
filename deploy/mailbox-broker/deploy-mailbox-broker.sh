#!/usr/bin/env bash
# =============================================================================
# Install or update the LMS mailbox broker on an iRedMail server.
# Author: Tim Rice
#
# Usage: deploy-mailbox-broker.sh root@mail.example.com example.net 203.0.113.185
#
# Idempotent. The first run saves a new broker token to TOKEN_FILE (never
# printed); later runs keep the existing env file and token.
# =============================================================================
set -euo pipefail

HOST="${1:?ssh target, e.g. root@mail.example.com}"
DOMAIN="${2:?mail domain, e.g. example.net}"
LMS_IP="${3:?LMS egress IP allowed to reach the broker}"
HERE="$(cd "$(dirname "$0")" && pwd)"
TOKEN_FILE="${TOKEN_FILE:-/root/.lms-mailbox-broker.token}"

[[ "$DOMAIN" =~ ^[a-z0-9.-]+$ ]] || { echo "bad domain" >&2; exit 1; }
[[ "$LMS_IP" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] || { echo "bad IP" >&2; exit 1; }

ssh "$HOST" 'install -d -m 755 /opt/lms-mailbox-broker'
scp -q "$HERE/mailbox-broker.py" "$HOST:/opt/lms-mailbox-broker/mailbox-broker.py"
scp -q "$HERE/lms-mailbox-broker.service" "$HOST:/etc/systemd/system/lms-mailbox-broker.service"
sed "s/LMS_SOURCE_IP/$LMS_IP/" "$HERE/lms-mailbox.tmpl" | ssh "$HOST" 'cat > /etc/nginx/templates/lms-mailbox.tmpl'

# Capture the token from the remote output; never print it.
NEWTOK="$(umask 077; mktemp)"
trap 'rm -f "$NEWTOK"' EXIT
ssh "$HOST" DOMAIN="$DOMAIN" bash -s <<'REMOTE' | (tee >(grep '^BROKER_TOKEN=' | cut -d= -f2 > "$NEWTOK") | grep -v '^BROKER_TOKEN=')
set -euo pipefail
chmod 644 /opt/lms-mailbox-broker/mailbox-broker.py
ENV=/etc/lms-mailbox-broker.env
if [[ ! -f "$ENV" ]]; then
    DBPW="$(openssl rand -hex 24)"
    TOKEN="$(openssl rand -hex 32)"
    # Only the rows this broker needs, and nothing it does not.
    mysql <<SQL
CREATE USER IF NOT EXISTS 'lms_mailbox'@'127.0.0.1' IDENTIFIED BY '$DBPW';
ALTER USER 'lms_mailbox'@'127.0.0.1' IDENTIFIED BY '$DBPW';
GRANT SELECT ON vmail.domain TO 'lms_mailbox'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE ON vmail.mailbox TO 'lms_mailbox'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE ON vmail.forwardings TO 'lms_mailbox'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
    umask 077
    cat > "$ENV" <<EOF
MAILBOX_DOMAIN=$DOMAIN
BROKER_TOKEN=$TOKEN
DB_HOST=127.0.0.1
DB_USER=lms_mailbox
DB_PASSWORD=$DBPW
STORAGE_BASE=/var/vmail/vmail1
EOF
    chmod 600 "$ENV"
    echo "BROKER_TOKEN=$TOKEN"
fi

# Unread counts for the LMS sidebar: Dovecot's doveadm HTTP API on loopback,
# with a key kept only in the root-owned env file and this Dovecot snippet.
# dovecot.conf already does !include_try /etc/dovecot/iredmail/*.conf.
if ! grep -q '^DOVEADM_API_KEY=' "$ENV"; then
    (umask 077; echo "DOVEADM_API_KEY=$(openssl rand -hex 32)" >> "$ENV")
fi
DAPI_KEY="$(grep '^DOVEADM_API_KEY=' "$ENV" | cut -d= -f2)"
DAPI=/etc/dovecot/iredmail/lms-doveadm-api.conf
install -d -m 755 /etc/dovecot/iredmail
OLD_DAPI="$(cat "$DAPI" 2>/dev/null || true)"
(umask 077; cat > "$DAPI" <<DOVECOT
# LMS mailbox broker: unread counts for the LMS sidebar. Loopback only.
# Managed by deploy-mailbox-broker.sh; the key is also in $ENV.
doveadm_api_key = $DAPI_KEY
service doveadm {
  inet_listener http {
    address = 127.0.0.1
    port = 8095
  }
}
DOVECOT
)
if ! doveconf -n >/dev/null; then
    if [[ -n "$OLD_DAPI" ]]; then printf '%s\n' "$OLD_DAPI" > "$DAPI"; else rm -f "$DAPI"; fi
    echo "dovecot config test failed; left Dovecot as it was" >&2; exit 1
fi
systemctl reload dovecot
for i in 1 2 3 4 5; do ss -ltn | grep -q '127.0.0.1:8095 ' && break; sleep 1; done
ss -ltn | grep -q '127.0.0.1:8095 ' || echo "warning: doveadm HTTP API is not listening on 127.0.0.1:8095" >&2

CONF=/etc/nginx/sites-enabled/00-default-ssl.conf
if ! grep -q 'templates/lms-mailbox.tmpl' "$CONF"; then
    cp -a "$CONF" "$CONF.pre-lms-mailbox"
    # Add the include as the first line inside the HTTPS server block.
    sed -i '0,/^server {/s//server {\n    include \/etc\/nginx\/templates\/lms-mailbox.tmpl;/' "$CONF"
fi
nginx -t || { [[ -f "$CONF.pre-lms-mailbox" ]] && cp -a "$CONF.pre-lms-mailbox" "$CONF"; echo "nginx config test failed; restored the original" >&2; exit 1; }
systemctl daemon-reload
systemctl enable --now lms-mailbox-broker
systemctl restart lms-mailbox-broker
systemctl reload nginx
sleep 1
systemctl --no-pager --lines=3 status lms-mailbox-broker | sed -n 1,6p || true
systemctl is-active --quiet lms-mailbox-broker || { echo "lms-mailbox-broker is not running; see journalctl -u lms-mailbox-broker" >&2; exit 1; }
REMOTE
sleep 1
if [[ -s "$NEWTOK" ]]; then
    (umask 077; cp "$NEWTOK" "$TOKEN_FILE")
    echo "New broker token saved to $TOKEN_FILE (mode 600). Enter it on LMS Integrations > Student Mailboxes, then delete the file."
else
    echo "Existing broker token kept."
fi
