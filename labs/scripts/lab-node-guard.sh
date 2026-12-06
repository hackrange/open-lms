#!/usr/bin/env bash
# =============================================================================
# Lab node guard: the host firewall rules a lab node needs.
#
# Assume a learner inside a lab is hostile.  This script:
#   1. limits the published ports to the LMS address(es), in DOCKER-USER (ufw
#      rules do not close ports Docker publishes);
#   2. refuses new connections from a lab network to the node itself;
#   3. enforces the approved private networks: lab-privnet reaches only those;
#      lab-egress reaches the public internet plus, with the limit on, only
#      the approved private networks;
#   4. keeps labs on a shared network apart from each other, and refuses new
#      connections from a lab to the node's own containers (broker, guacd,
#      gateway) except to the gateway on lab-aptnet (LAB_ISOLATE=off turns
#      this off).  If that filter cannot be loaded the script exits non-zero,
#      with the other rules in place.
#
# Settings come from /etc/lms-lab-guard.conf (or the environment):
#   LMS_ADDRS   addresses allowed to reach the published ports (space separated
#               IPv4 or CIDR).  REQUIRED: the script refuses to run without it.
#   GUARD_PORTS published ports to protect            (default "8080 8443 9000 9443")
#   LAB_NETS    lab networks by name    (default lab-net lab-egress lab-aptnet
#               lab-fwnet lab-privnet, plus every network labeled lab.group or
#               lab.pair)
#   LAB_DIR     where the lab stack is installed       (default /opt/lms-labs)
#
# The chains are rebuilt in one atomic step.  IPv4 only.
#
# Author: Tim Rice
# =============================================================================
set -euo pipefail

CONF="${LAB_GUARD_CONF:-/etc/lms-lab-guard.conf}"
# shellcheck disable=SC1090
[ -f "$CONF" ] && . "$CONF"

LMS_ADDRS="${LMS_ADDRS:-}"
GUARD_PORTS="${GUARD_PORTS:-8080 8443 9000 9443}"
LAB_NETS="${LAB_NETS:-lab-net lab-egress lab-aptnet lab-fwnet lab-privnet}"
EGRESS_NET="${EGRESS_NET:-lab-egress}"
PRIV_NET="${PRIV_NET:-lab-privnet}"
APT_NET="${APT_NET:-lab-aptnet}"
LAB_DIR="${LAB_DIR:-/opt/lms-labs}"
PRIVATE_LIST="${PRIVATE_LIST:-$LAB_DIR/aptproxy/lab.d/private-net.list}"
FWD="LAB_GUARD_FWD"; SRC="LAB_GUARD_SRC"; INP="LAB_GUARD_IN"
PRV="LAB_GUARD_PRIV"; EGR="LAB_GUARD_EGR"

log() { echo "[lab-guard] $*"; }
die() { echo "[lab-guard] ERROR: $*" >&2; exit 1; }

[ -n "$LMS_ADDRS" ] || die "LMS_ADDRS is not set in $CONF. Nothing was changed."
for a in $LMS_ADDRS; do
    [[ "$a" =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}(/[0-9]{1,2})?$ ]] \
        || die "LMS_ADDRS entry '$a' is not an IPv4 address or CIDR"
done
for p in $GUARD_PORTS; do
    case "$p" in ''|*[!0-9]*) die "GUARD_PORTS entry '$p' is not a port number" ;; esac
done

# Bridge interface of a Docker network, or nothing if it does not exist.
bridge_of() {
    local info br
    info="$(docker network inspect "$1" --format \
        '{{.Driver}} {{.Id}} {{with index .Options "com.docker.network.bridge.name"}}{{.}}{{end}}' 2>/dev/null || true)"
    [ -n "$info" ] || return 0
    # shellcheck disable=SC2086
    set -- $info
    [ "$1" = "bridge" ] || return 0
    br="${3:-br-${2:0:12}}"
    [[ "$br" =~ ^[A-Za-z0-9_.-]{1,15}$ ]] && echo "$br"
    return 0
}

# Approved private networks.  Lines are validated again here: the file is
# written from inside a container.  Fail closed: the limit is on unless the
# list says restrict=0.
restrict=1
cidrs=()
if [ -f "$PRIVATE_LIST" ]; then
    while IFS= read -r line; do
        case "$line" in
            restrict=1) restrict=1 ;;
            restrict=0) restrict=0 ;;
            ''|'#'*) ;;
            *)  if [[ "$line" =~ ^([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})\.([0-9]{1,3})/([0-9]{1,2})$ ]] \
                   && [ "${BASH_REMATCH[1]}" -le 255 ] && [ "${BASH_REMATCH[2]}" -le 255 ] \
                   && [ "${BASH_REMATCH[3]}" -le 255 ] && [ "${BASH_REMATCH[4]}" -le 255 ] \
                   && [ "${BASH_REMATCH[5]}" -ge 8 ] && [ "${BASH_REMATCH[5]}" -le 32 ] \
                   && [ "${#cidrs[@]}" -lt 64 ]; then
                    cidrs+=("$line")
                fi ;;
        esac
    done < "$PRIVATE_LIST"
fi
priv_br="$(bridge_of "$PRIV_NET")"
egr_br="$(bridge_of "$EGRESS_NET")"

# The node's own DNS servers.  Docker forwards lab lookups to them, so a
# private one must stay reachable when the limit is on.
resolvers=()
for f in /run/systemd/resolve/resolv.conf /etc/resolv.conf; do
    [ -r "$f" ] || continue
    while read -r kw addr _; do
        [ "$kw" = "nameserver" ] || continue
        [[ "$addr" =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}$ ]] || continue
        case "$addr" in 127.*) continue ;; esac
        resolvers+=("$addr")
    done < "$f"
done

bridges=()
names="$LAB_NETS"
names="$names $(docker network ls --filter label=lab.group --format '{{.Name}}' 2>/dev/null || true)"
names="$names $(docker network ls --filter label=lab.pair  --format '{{.Name}}' 2>/dev/null || true)"
for n in $names; do
    br="$(bridge_of "$n")"
    [ -n "$br" ] || continue
    bridges+=("$br")
done

{
    echo "*filter"
    # Naming a chain creates it if needed and empties it, in the same commit.
    echo ":$FWD - [0:0]"
    echo ":$SRC - [0:0]"
    echo ":$INP - [0:0]"
    echo ":$PRV - [0:0]"
    echo ":$EGR - [0:0]"
    # Only published ports are DNATed; match on the port the client asked for.
    for p in $GUARD_PORTS; do
        echo "-A $FWD -p tcp -m conntrack --ctstate DNAT --ctdir ORIGINAL --ctorigdstport $p -j $SRC"
    done
    for a in $LMS_ADDRS; do
        echo "-A $SRC -s $a -j RETURN"
    done
    echo "-A $SRC -j DROP"

    # lab-privnet: the approved list and nothing else.
    if [ -n "$priv_br" ]; then
        echo "-A $FWD -i $priv_br -j $PRV"
        echo "-A $PRV -m conntrack --ctstate RELATED,ESTABLISHED -j RETURN"
        for c in ${cidrs[@]+"${cidrs[@]}"}; do
            echo "-A $PRV -d $c -j RETURN"
        done
        echo "-A $PRV -j REJECT --reject-with icmp-port-unreachable"
    fi

    if [ -n "$egr_br" ] && [ "$restrict" != 1 ]; then
        # Limit off: still refuse link-local, which holds the cloud metadata
        # service (169.254.169.254).
        echo "-A $FWD -i $egr_br -j $EGR"
        echo "-A $EGR -d 169.254.0.0/16 -j REJECT --reject-with icmp-port-unreachable"
    fi
    if [ -n "$egr_br" ] && [ "$restrict" = 1 ]; then
        echo "-A $FWD -i $egr_br -j $EGR"
        echo "-A $EGR -m conntrack --ctstate RELATED,ESTABLISHED -j RETURN"
        echo "-A $EGR -o $egr_br -j RETURN"
        for r in ${resolvers[@]+"${resolvers[@]}"}; do
            echo "-A $EGR -d $r -p udp --dport 53 -j RETURN"
            echo "-A $EGR -d $r -p tcp --dport 53 -j RETURN"
        done
        for c in ${cidrs[@]+"${cidrs[@]}"}; do
            echo "-A $EGR -d $c -j RETURN"
        done
        for c in 10.0.0.0/8 172.16.0.0/12 192.168.0.0/16 169.254.0.0/16 100.64.0.0/10; do
            echo "-A $EGR -d $c -j REJECT --reject-with icmp-port-unreachable"
        done
    fi
    # Refuse new connections to the node; a ping of the lab's gateway is answered.
    for br in ${bridges[@]+"${bridges[@]}"}; do
        echo "-A $INP -i $br -p icmp --icmp-type echo-request -j ACCEPT"
        echo "-A $INP -i $br -m conntrack --ctstate NEW -j REJECT --reject-with icmp-port-unreachable"
    done
    echo "COMMIT"
} | iptables-restore --noflush

# Exactly one jump to each chain, first in line.
iptables -N DOCKER-USER 2>/dev/null || true
[ "$(iptables -S DOCKER-USER | sed -n 2p)" = "-A DOCKER-USER -j $FWD" ] || {
    while iptables -D DOCKER-USER -j "$FWD" 2>/dev/null; do :; done
    iptables -I DOCKER-USER 1 -j "$FWD"
}
[ "$(iptables -S INPUT | sed -n 2p)" = "-A INPUT -j $INP" ] || {
    while iptables -D INPUT -j "$INP" 2>/dev/null; do :; done
    iptables -I INPUT 1 -j "$INP"
}
# ------------------------------------------------- labs kept apart ----------
# Containers on one bridge are switched, not routed, so the rules above never
# see them.  On each shared lab network a lab cannot reach another lab, and it
# only answers the node's own containers: it cannot open a connection to them.
# The one exception is the gateway on lab-aptnet, which checks the port itself.
isolated=0
iso_state="off"
iso_failed=0
if [ "${LAB_ISOLATE:-on}" != "off" ]; then
    if command -v nft >/dev/null 2>&1; then
        lab_ids=" $(docker ps -q --no-trunc --filter label=lab.managed 2>/dev/null | tr '\n' ' ')"
        rules=""
        for n in $LAB_NETS; do
            br="$(bridge_of "$n")"
            [ -n "$br" ] || continue
            infra=""
            while read -r cid addr; do
                [ -n "$cid" ] || continue
                case "$lab_ids" in *" $cid "*) continue ;; esac
                addr="${addr%%/*}"
                [[ "$addr" =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}$ ]] || continue
                infra="${infra:+$infra, }$addr"
            done < <(docker network inspect "$n" --format \
                '{{range $id, $c := .Containers}}{{$id}} {{$c.IPv4Address}}{{"\n"}}{{end}}' 2>/dev/null || true)
            rules="$rules        meta ibrname \"$br\" ether type arp accept
"
            if [ -n "$infra" ]; then
                rules="$rules        meta ibrname \"$br\" ip saddr { $infra } accept
"
                # A SYN without ACK opens a connection; everything else is a reply.
                [ "$n" = "$APT_NET" ] || rules="$rules        meta ibrname \"$br\" ip daddr { $infra } tcp flags & (syn | ack) == syn drop
"
                rules="$rules        meta ibrname \"$br\" ip daddr { $infra } ip protocol tcp accept
        meta ibrname \"$br\" ip daddr { $infra } icmp type { echo-reply, destination-unreachable } accept
"
            fi
            rules="$rules        meta ibrname \"$br\" drop
"
            isolated=$((isolated + 1))
        done
        # One transaction replaces the old table.
        if printf 'table bridge lab_guard\ndelete table bridge lab_guard\ntable bridge lab_guard {\n    chain forward {\n        type filter hook forward priority 0; policy accept;\n%s    }\n}\n' "$rules" | nft -f - 2>/dev/null; then
            iso_state="on ($isolated shared network(s))"
        else
            iso_state="FAILED to load (labs on a shared network can reach each other)"
            iso_failed=1
        fi
    else
        iso_state="NOT ACTIVE: the nft command is missing (install nftables)"
        iso_failed=1
    fi
else
    nft delete table bridge lab_guard 2>/dev/null || true
fi

[ "${LAB_GUARD_QUIET:-0}" = 1 ] || {
    log "labs kept apart from each other: $iso_state"
    log "ports $GUARD_PORTS limited to: $LMS_ADDRS; ${#bridges[@]} lab network(s) cut off from the host"
    log "approved private networks: ${cidrs[*]:-(none)}; Full internet limit: $([ "$restrict" = 1 ] && echo on || echo off)"
}

# Fail closed.  The rules above are already in place; only the exit code says
# the node is not ready.
[ "$iso_failed" = 0 ] || die "the filter that keeps labs apart is not in place: $iso_state. Install nftables and check that 'nft list ruleset' works, or set LAB_ISOLATE=off in $CONF to run without it."
