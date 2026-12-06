#!/usr/bin/env bash
# =============================================================================
# Hide (or restore) SOGo's Domain Address Book on the mail server.
# Author: Tim Rice
#
# Usage: hide-sogo-directory.sh root@mail.example.com          hide
#        hide-sogo-directory.sh root@mail.example.com --undo   restore
#
# Sets isAddressBook = NO on the login source so webmail stops listing every
# mailbox in the domain. Restarts SOGo, which signs webmail users out.
# =============================================================================
set -euo pipefail

HOST="${1:?ssh target, e.g. root@mail.example.com}"
MODE="${2:-hide}"
[[ "$MODE" == "hide" || "$MODE" == "--undo" ]] || { echo "unknown option: $MODE" >&2; exit 1; }

ssh "$HOST" MODE="$MODE" bash -s <<'REMOTE'
set -euo pipefail
CONF=/etc/sogo/sogo.conf
if [[ "$MODE" == "--undo" ]]; then FROM=NO; TO=YES; else FROM=YES; TO=NO; fi
# Only the active SQL source carries this displayName; the LDAP example is
# commented out and named Global Address Book, so it is never touched.
PATTERN='(\n\s*)isAddressBook = '"$FROM"';(\s*\n\s*displayName = "Domain Address Book";)'

count=$(perl -0ne 'my $n = 0; $n++ while /'"$PATTERN"'/g; print $n' "$CONF")
if [[ "$count" == "0" ]]; then
    if perl -0ne 'exit(/isAddressBook = '"$TO"';\s*\n\s*displayName = "Domain Address Book";/ ? 0 : 1)' "$CONF"; then
        echo "Domain Address Book already isAddressBook = $TO; nothing to do."
        exit 0
    fi
    echo "could not find the Domain Address Book source in $CONF; change it by hand." >&2
    exit 1
elif [[ "$count" != "1" ]]; then
    echo "found $count Domain Address Book sources in $CONF; change it by hand." >&2
    exit 1
fi

BACKUP="$CONF.pre-hide-directory.$(date +%Y%m%d%H%M%S)"
cp -a "$CONF" "$BACKUP"
perl -0pi -e 's/'"$PATTERN"'/${1}isAddressBook = '"$TO"';${2}/' "$CONF"

# Same restart as install-sogo-theme.sh: the init script's stop can leave sogod
# workers holding port 20000, so wait for them and confirm SOGo stays up.
restart_sogo() {
    systemctl stop sogo || true
    for i in $(seq 1 10); do pgrep -x sogod >/dev/null || break; sleep 1; done
    pkill -x sogod || true
    sleep 1
    systemctl start sogo
}
sogo_answers() {
    local i
    for i in $(seq 1 20); do
        code=$(curl -sk -o /dev/null -w '%{http_code}' https://127.0.0.1/SOGo/ || true)
        [[ "$code" == "200" ]] && break
        sleep 1
    done
    [[ "$code" == "200" ]] || return 1
    sleep 5
    code=$(curl -sk -o /dev/null -w '%{http_code}' https://127.0.0.1/SOGo/ || true)
    [[ "$code" == "200" ]] && ss -ltn | grep -q ':20000\b'
}
restart_sogo
if ! sogo_answers; then
    echo "SOGo did not come back (HTTP $code); restoring the previous sogo.conf" >&2
    cp -a "$BACKUP" "$CONF"
    restart_sogo
    exit 1
fi
if [[ "$MODE" == "--undo" ]]; then
    echo "Domain Address Book restored; webmail lists domain mailboxes again."
else
    echo "Domain Address Book hidden; compose no longer suggests other mailboxes."
fi
echo "Previous sogo.conf saved as $BACKUP"
REMOTE
