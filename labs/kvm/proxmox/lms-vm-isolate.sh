#!/bin/bash
# =============================================================================
# lms-vm-isolate.sh  -- Proxmox hookscript that walls each pooled lab or exam VM
# off from every other VM on the lab network.
#
# On start the VM's bridge port is isolated and pinned to its own MAC and IPv4
# address.  It may answer the gateway, open only GW_PORTS on it, and reach the
# package mirror; everything else, IPv6 included, is dropped.  Rules are removed
# on stop.  Fail closed: if the rules cannot be applied the link is taken down.
#
# Install (on the Proxmox host):
#   pvesm set local --content <existing>,snippets
#   install -m 755 lms-vm-isolate.sh /var/lib/vz/snippets/lms-vm-isolate.sh
#   qm set <VMID> --hookscript local:snippets/lms-vm-isolate.sh   (each pool VM)
# Settings: /etc/lms-vm-isolate.conf
#   MIRROR="10.0.0.250:8080"   package mirror the VMs may reach (empty: none)
#   GW_PORTS="udp/53 udp/123"  gateway ports the VMs may open (empty: none)
# Address and gateway come from the VM's cloud-init ipconfig0; only net0 is handled.
#
# Author: Tim Rice
# =============================================================================
set -uo pipefail

VMID="${1:-}"
PHASE="${2:-}"
CONF="${LMS_VM_ISOLATE_CONF:-/etc/lms-vm-isolate.conf}"
MIRROR=""
GW_PORTS=""
# shellcheck disable=SC1090
[ -f "$CONF" ] && . "$CONF"

log() { logger -t lms-vm-isolate "VM $VMID: $*"; echo "lms-vm-isolate: VM $VMID: $*" >&2; }

[[ "$VMID" =~ ^[0-9]{1,9}$ ]] || { log "bad VMID"; exit 1; }
OUT="LMSO$VMID"
IN="LMSI$VMID"
HOSTCH="LMSV$VMID"     # iptables chain: what the VM may open on this host

# The VM's bridge port: the firewall veth when net0 has firewall=1, else the tap.
port_of() {
    if [ -e "/sys/class/net/fwpr${VMID}p0" ]; then echo "fwpr${VMID}p0"
    elif [ -e "/sys/class/net/tap${VMID}i0" ]; then echo "tap${VMID}i0"
    fi
}

remove_rules() {
    local chain hook
    for chain in "$OUT" "$IN"; do
        for hook in FORWARD INPUT OUTPUT; do
            ebtables -L "$hook" 2>/dev/null | grep -E -- "-j $chain ?$" | while read -r rule; do
                # shellcheck disable=SC2086
                ebtables -D "$hook" $rule 2>/dev/null || true
            done
        done
        ebtables -F "$chain" 2>/dev/null || true
        ebtables -X "$chain" 2>/dev/null || true
    done
    iptables -S INPUT 2>/dev/null | grep -E -- "-j $HOSTCH\$" | while read -r _ rule; do
        # shellcheck disable=SC2086
        iptables -D $rule 2>/dev/null || true
    done
    iptables -F "$HOSTCH" 2>/dev/null || true
    iptables -X "$HOSTCH" 2>/dev/null || true
}

# What the VM at $1 may open on this host: GW_PORTS and ping.
host_rules() {
    local gp
    iptables -N "$HOSTCH" || return 1
    for gp in $GW_PORTS; do
        iptables -A "$HOSTCH" -p "${gp%/*}" --dport "${gp#*/}" -j RETURN || return 1
    done
    iptables -A "$HOSTCH" -p icmp --icmp-type echo-request -j RETURN &&
    iptables -A "$HOSTCH" -m conntrack --ctstate NEW,INVALID -j DROP &&
    iptables -I INPUT 1 -s "$1" -j "$HOSTCH"
}

fail_closed() {
    log "FAILED: $*. Taking the VM's network link down."
    local p
    p="$(port_of)"
    [ -n "$p" ] && ip link set dev "$p" down 2>/dev/null
    ip link set dev "tap${VMID}i0" down 2>/dev/null
    exit 0   # a non-zero exit in post-start would not stop the VM anyway
}

apply_rules() {
    local cfg ipcfg ip gw mac port mip mport gp
    cfg="$(qm config "$VMID" 2>/dev/null)" || fail_closed "cannot read the VM config"
    ipcfg="$(printf '%s\n' "$cfg" | sed -n 's/^ipconfig0: //p')"
    ip="$(printf '%s' "$ipcfg" | sed -n 's/.*ip=\([0-9.]*\)\/.*/\1/p')"
    gw="$(printf '%s' "$ipcfg" | sed -n 's/.*gw=\([0-9.]*\).*/\1/p')"
    mac="$(printf '%s\n' "$cfg" | sed -n 's/^net0: [a-z0-9]*=\([0-9A-Fa-f:]\{17\}\),.*/\1/p' | tr 'A-F' 'a-f')"
    local re='^([0-9]{1,3}\.){3}[0-9]{1,3}$'
    [[ "$ip" =~ $re ]] || fail_closed "no static ip in ipconfig0"
    [[ "$gw" =~ $re ]] || fail_closed "no gw in ipconfig0"
    [[ "$mac" =~ ^([0-9a-f]{2}:){5}[0-9a-f]{2}$ ]] || fail_closed "no MAC on net0"
    mip=""; mport=""
    if [ -n "$MIRROR" ]; then
        mip="${MIRROR%:*}"; mport="${MIRROR##*:}"
        [[ "$mip" =~ $re ]] && [[ "$mport" =~ ^[0-9]{1,5}$ ]] || fail_closed "MIRROR must be IP:PORT"
    fi

    for gp in $GW_PORTS; do
        [[ "$gp" =~ ^(tcp|udp)/[0-9]{1,5}$ ]] || fail_closed "GW_PORTS entries must look like tcp/53 or udp/53"
    done

    # The port appears a moment after QEMU starts.
    port=""
    for _ in $(seq 1 20); do
        port="$(port_of)"
        [ -n "$port" ] && break
        sleep 0.5
    done
    [ -n "$port" ] || fail_closed "no bridge port found"

    remove_rules
    {
        ebtables -N "$OUT" -P DROP &&
        ebtables -A "$OUT" -s ! "$mac" -j DROP &&
        ebtables -A "$OUT" -p ARP --arp-ip-src ! "$ip" -j DROP &&
        ebtables -A "$OUT" -p ARP --arp-mac-src ! "$mac" -j DROP &&
        ebtables -A "$OUT" -p ARP -j RETURN &&
        ebtables -A "$OUT" -p IPv4 --ip-src ! "$ip" -j DROP &&
        ebtables -A "$OUT" -p IPv4 --ip-dst "$gw" -j RETURN &&

        # ebtables cannot tell an answer from a new connection, so iptables
        # drops new connections to the host except GW_PORTS.
        host_rules "$ip" &&
        { [ -z "$mip" ] || ebtables -A "$OUT" -p IPv4 --ip-dst "$mip" --ip-proto tcp --ip-dport "$mport" -j RETURN; } &&

        ebtables -N "$IN" -P DROP &&
        ebtables -A "$IN" -p ARP -j RETURN &&
        ebtables -A "$IN" -p IPv4 --ip-src "$gw" -j RETURN &&
        { [ -z "$mip" ] || ebtables -A "$IN" -p IPv4 --ip-src "$mip" --ip-proto tcp --ip-sport "$mport" -j RETURN; } &&

        # from the VM
        ebtables -I FORWARD 1 -i "$port" -j "$OUT" &&
        ebtables -I INPUT 1 -i "$port" -j "$OUT" &&
        # to the VM
        ebtables -I FORWARD 1 -o "$port" -j "$IN" &&
        ebtables -I OUTPUT 1 -o "$port" -j "$IN" &&

        bridge link set dev "$port" isolated on
    } || fail_closed "could not install the rules"

    log "isolated on $port (ip $ip, gateway $gw${mip:+, mirror $mip:$mport})"
}

case "$PHASE" in
    post-start) apply_rules ;;
    post-stop)  remove_rules ;;
    *) ;;
esac
exit 0
