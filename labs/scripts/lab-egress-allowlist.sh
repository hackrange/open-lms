#!/usr/bin/env bash
# =============================================================================
# Filtered-lab egress allowlist.
#
# A lab in net_mode 'filtered' joins the NATed network lab-fwnet.  This script
# limits that subnet to: replies on connections the lab opened, the lab
# services host, and traffic inside the subnet.  Everything else is rejected.
#
# The rules live in their own chain, appended to DOCKER-USER, and are rebuilt
# from scratch on every run.
#
# Author: Tim Rice
# =============================================================================
set -euo pipefail

CHAIN="LAB_EGRESS"
FW_NET="${FW_NET:-lab-fwnet}"
# Space separated, IP or CIDR.
LAB_SERVICES="${LAB_SERVICES:-10.0.0.30}"

log() { echo "[lab-egress] $*"; }

# No subnet means the network does not exist on this node: nothing to guard.
subnet="$(docker network inspect "$FW_NET" \
            --format '{{range .IPAM.Config}}{{.Subnet}}{{end}}' 2>/dev/null || true)"
if [ -z "$subnet" ]; then
  log "network $FW_NET does not exist here, nothing to do"
  if iptables -L "$CHAIN" -n >/dev/null 2>&1; then
    while iptables -C DOCKER-USER -j "$CHAIN" 2>/dev/null; do
      iptables -D DOCKER-USER -j "$CHAIN"
    done
    iptables -F "$CHAIN"; iptables -X "$CHAIN"
    log "removed the stale $CHAIN chain"
  fi
  exit 0
fi

iptables -N "$CHAIN" 2>/dev/null || true
iptables -F "$CHAIN"

# Replies; without this the reject below kills every allowed flow.
iptables -A "$CHAIN" -m conntrack --ctstate RELATED,ESTABLISHED -j RETURN

# Traffic inside the subnet (a lab and its companion).
iptables -A "$CHAIN" -s "$subnet" -d "$subnet" -j RETURN

for dst in $LAB_SERVICES; do
  iptables -A "$CHAIN" -s "$subnet" -d "$dst" -j RETURN
  log "allow $subnet -> $dst"
done

# Approved private networks, when opened to every lab (all=1).  Each line is
# validated again here: the file is written from inside a container.
PRIVATE_LIST="${PRIVATE_LIST:-${LAB_DIR:-/opt/lms-labs}/aptproxy/lab.d/private-net.list}"
if [ -f "$PRIVATE_LIST" ] && grep -qx 'all=1' "$PRIVATE_LIST"; then
  n=0
  while IFS= read -r line; do
    if [[ "$line" =~ ^([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})/([0-9]{1,2})$ ]] \
       && [ "${BASH_REMATCH[1]}" -le 255 ] && [ "${BASH_REMATCH[2]}" -le 255 ] \
       && [ "${BASH_REMATCH[3]}" -le 255 ] && [ "${BASH_REMATCH[4]}" -le 255 ] \
       && [ "${BASH_REMATCH[5]}" -ge 8 ] && [ "${BASH_REMATCH[5]}" -le 32 ] && [ "$n" -lt 64 ]; then
      iptables -A "$CHAIN" -s "$subnet" -d "$line" -j RETURN
      log "allow $subnet -> $line (approved private network)"
      n=$((n + 1))
    fi
  done < "$PRIVATE_LIST"
fi

# REJECT rather than DROP, so a mistyped host fails at once instead of hanging.
iptables -A "$CHAIN" -s "$subnet" -j REJECT --reject-with icmp-port-unreachable
log "reject $subnet -> everything else"

while iptables -C DOCKER-USER -j "$CHAIN" 2>/dev/null; do
  iptables -D DOCKER-USER -j "$CHAIN"
done
iptables -A DOCKER-USER -j "$CHAIN"
log "chain installed for $subnet"
