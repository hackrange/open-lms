#!/bin/sh
# Start guacd listening on ONE address: the one on the network Guacamole uses.
#
# guacd has no login, so its port must never be reachable from the lab network.
# The lab network is internal (no default route), so the source address for an
# outside destination is the Guacamole one.  Set GUACD_BIND to choose by hand.
#
# Author: Tim Rice
set -eu

BIND="${GUACD_BIND:-}"
if [ -z "$BIND" ]; then
    # 192.0.2.1 is a documentation address; nothing is sent to it.
    BIND="$(ip -4 route get 192.0.2.1 2>/dev/null | sed -n 's/.* src \([0-9.]*\).*/\1/p' | head -n 1)"
fi
# Fail closed: never fall back to every address.
case "$BIND" in
    ''|0.0.0.0|*[!0-9.]*)
        echo "guacd-start: could not pick a listen address (set GUACD_BIND)" >&2
        exit 1 ;;
esac

printf '%s\n' "$BIND" > /tmp/guacd-bind
echo "guacd-start: listening on $BIND only"
exec /opt/guacamole/sbin/guacd -f -b "$BIND" -L "${LOG_LEVEL:-info}" "$@"
