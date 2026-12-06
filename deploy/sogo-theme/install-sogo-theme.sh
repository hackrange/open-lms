#!/usr/bin/env bash
# =============================================================================
# Install (or remove) the OpenLMS theme, logo, favicon and page title in SOGo.
# Author: Tim Rice
#
# Usage: install-sogo-theme.sh root@mail.example.com          install
#        install-sogo-theme.sh root@mail.example.com --undo   remove
#
# The logo and SOGo's precompiled theme CSS are replaced with dpkg-divert, so
# a package upgrade leaves ours in place. Applies to every domain on the
# server. Restarts SOGo, which signs webmail users out.
# =============================================================================
set -euo pipefail

HOST="${1:?ssh target, e.g. root@mail.example.com}"
MODE="${2:-install}"
HERE="$(cd "$(dirname "$0")" && pwd)"

if [[ "$MODE" == "install" ]]; then
    scp -q "$HERE/openlms-theme.js" "$HOST:/usr/lib/GNUstep/SOGo/WebServerResources/js/openlms-theme.js"
    scp -q "$HERE/openlms-logo.svg" "$HOST:/usr/lib/GNUstep/SOGo/WebServerResources/img/openlms-logo.svg"
    scp -q "$HERE/openlms-favicon.ico" "$HOST:/usr/lib/GNUstep/SOGo/WebServerResources/img/openlms-favicon.ico"
elif [[ "$MODE" != "--undo" ]]; then
    echo "unknown option: $MODE" >&2; exit 1
fi

ssh "$HOST" MODE="$MODE" bash -s <<'REMOTE'
set -euo pipefail
CONF=/etc/sogo/sogo.conf
WSR=/usr/lib/GNUstep/SOGo/WebServerResources
JS=$WSR/js/openlms-theme.js
LOGO=$WSR/img/sogo-full.svg
THEMECSS=$WSR/css/theme-default.css
# The sogo.conf settings this script owns, one exact line each.
SETTINGS=(
    '    SOGoUIAdditionalJSFiles = ("js/openlms-theme.js");'
    '    SOGoFaviconRelativeURL = "/SOGo.woa/WebServerResources/img/openlms-favicon.ico";'
    '    SOGoPageTitle = "OpenLMS Mail";'
)
BACKUP="$CONF.pre-openlms-theme.$(date +%Y%m%d%H%M%S)"

cp -a "$CONF" "$BACKUP"
if [[ "$MODE" == "--undo" ]]; then
    for line in "${SETTINGS[@]}"; do
        grep -vxF "$line" "$CONF" > "$CONF.tmp" || true
        cat "$CONF.tmp" > "$CONF"
        rm -f "$CONF.tmp"
    done
    for f in "$LOGO" "$THEMECSS"; do
        if dpkg-divert --list "$f" | grep -q .; then
            rm -f "$f"
            dpkg-divert --quiet --local --remove --rename --divert "$f.sogo" "$f"
        fi
    done
    rm -f "$JS" "$WSR/img/openlms-logo.svg" "$WSR/img/openlms-favicon.ico"
else
    chmod 644 "$JS" "$WSR/img/openlms-logo.svg" "$WSR/img/openlms-favicon.ico"
    for f in "$LOGO" "$THEMECSS"; do
        if ! dpkg-divert --list "$f" | grep -q .; then
            dpkg-divert --quiet --local --add --rename --divert "$f.sogo" "$f"
        fi
    done
    cp "$WSR/img/openlms-logo.svg" "$LOGO"
    echo '/* SOGo default theme disabled: js/openlms-theme.js generates the theme. See theme-default.css.sogo. */' > "$THEMECSS"
    chmod 644 "$LOGO" "$THEMECSS"
    for line in "${SETTINGS[@]}"; do
        key=$(echo "$line" | awk '{print $1}')
        if grep -q "^\s*$key\s*=" "$CONF" && ! grep -qxF "$line" "$CONF"; then
            echo "sogo.conf already sets $key to something else; change it by hand." >&2
            exit 1
        fi
        if ! grep -qxF "$line" "$CONF"; then
            # The whole file is one dictionary; add the setting just above its closing brace.
            last=$(grep -n '^}' "$CONF" | tail -1 | cut -d: -f1)
            [[ -n "$last" ]] || { echo "could not find the end of sogo.conf" >&2; exit 1; }
            sed -i "${last}i\\$line" "$CONF"
        fi
    done
fi

# The init script's stop can leave sogod workers holding port 20000. A new
# watchdog then cannot listen and exits, while the old workers answer for a few
# seconds more, enough to pass a single health check. So wait for every sogod
# to exit before starting, and require SOGo to still answer a few seconds later.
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
    echo "OpenLMS theme removed; SOGo is back on its default colors, logo and icon."
else
    echo "OpenLMS theme, logo and icon installed. Reload webmail (a hard refresh may be needed)."
fi
# A rerun that left sogo.conf untouched needs no backup; keep only real changes.
if cmp -s "$CONF" "$BACKUP"; then
    rm -f "$BACKUP"
    echo "sogo.conf unchanged; no backup kept."
else
    echo "Previous sogo.conf saved as $BACKUP"
fi
REMOTE
