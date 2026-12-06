#!/usr/bin/env bash
# =============================================================================
# seed-pool-vm.sh VMID NAME IP  -- add one pooled lab or exam VM.
#
# Clones the template, gives the VM a static address on the lab network, puts
# it into the clean state every pooled VM starts from, and takes the disk-only
# baseline snapshot it is reset to after use.  Re-running on an existing VMID
# refreshes its baseline.  Run it from the host that runs the broker.
#
# Required settings (environment):
#   TEMPLATE_VMID     the template to clone (see build-rocky-template.sh)
#   STORAGE           Proxmox storage for the new disks
#   PVE_SSH_TARGET    how to reach the Proxmox host, for example root@pve1.example.com
#   GRADER_KEY        private key the template trusts for the student account
#   STUDENT_PASSWORD  console password to set for the student account
# Optional: PVE_SSH_PORT (22), POOL (LMS), SNAPSHOT (clean-baseline),
#   LAB_GW (the .1 address of the VM's network), LAB_REPO (local mirror URL),
#   GRADER_JUMP (defaults to the Proxmox host), HOOKSCRIPT (isolation
#   hookscript volume, default local:snippets/lms-vm-isolate.sh; it must be
#   installed on the Proxmox host first.  HOOKSCRIPT=none seeds without it).
#   PVE_KNOWN_HOSTS (default /opt/lms-kvm/etc/known_hosts): while this file
#   exists, the Proxmox host must present a key listed in it.  PVE_SSH_KEY:
#   identity for the Proxmox host (default: the calling account's own).
#
# Author: Tim Rice
# =============================================================================
set -uo pipefail

VMID="${1:?usage: seed-pool-vm.sh VMID NAME IP}"
NAME="${2:?need a name, e.g. lab-12}"
IP="${3:?need an isolated-LAN IP, e.g. 10.0.20.212}"

need() { [ -n "${!1:-}" ] || { echo "seed: $1 is not set. $2" >&2; exit 2; }; }
need TEMPLATE_VMID    "Set it to the VMID of the template to clone."
need STORAGE          "Set it to the Proxmox storage for the new disks."
need PVE_SSH_TARGET   "Set it to the Proxmox host, for example root@pve1.example.com."
need GRADER_KEY       "Set it to the private key the template trusts."
need STUDENT_PASSWORD "Choose the console password for the student account, and enter the same one in the LMS."
TEMPLATE="$TEMPLATE_VMID"
SNAP="${SNAPSHOT:-clean-baseline}"
# Without the isolation hookscript every pool VM can reach every other one.
HOOK="${HOOKSCRIPT:-local:snippets/lms-vm-isolate.sh}"
[ "$HOOK" = "none" ] && HOOK=""
GW="${LAB_GW:-${IP%.*}.1}"                        # lab network gateway
REPO="${LAB_REPO:-}"           # local package mirror; empty keeps the image's own repos
POOL="${POOL:-LMS}"            # Proxmox resource pool the pooled VMs belong to
POOL="${POOL%%,*}"             # the broker may watch several pools; new VMs join the first
PVE_SSH_PORT="${PVE_SSH_PORT:-22}"
KEY="$GRADER_KEY"
JUMP="${GRADER_JUMP:-${PVE_SSH_TARGET}:${PVE_SSH_PORT}}"

# These values go into ssh command lines run as root on the Proxmox host, so
# each is held to one strict shape, tested on the whole value: a line-by-line
# test would pass a value that hides a second line.
bad() { echo "seed: $1" >&2; exit 2; }
# only VALUE CHARS MAX: not empty, at most MAX long, no character outside CHARS.
only() {
    local LC_ALL=C
    [ "${#1}" -le "$3" ] || return 1
    case "$1" in ''|*[!$2]*) return 1 ;; esac
}
only "$VMID" '0-9' 9 && [[ "$VMID" =~ ^[1-9][0-9]{2,8}$ ]] \
    || bad "VMID must be a number from 100 up"
only "$NAME" 'a-z0-9-' 31 && [[ "$NAME" =~ ^[a-z][a-z0-9-]*$ ]] \
    || bad "NAME must be lowercase letters, digits and dashes, starting with a letter (31 at most)"
only "$IP" '0-9.' 15 && [[ "$IP" =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}$ ]] \
    || bad "IP must be a literal IPv4 address"
only "$TEMPLATE" '0-9' 9 && [[ "$TEMPLATE" =~ ^[1-9][0-9]{2,8}$ ]] \
    || bad "TEMPLATE_VMID must be a number from 100 up"
only "$STORAGE" 'A-Za-z0-9_.-' 61 && [[ "$STORAGE" =~ ^[A-Za-z0-9] ]] \
    || bad "STORAGE is not a valid storage name"
only "$GW" '0-9.' 15 && [[ "$GW" =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}$ ]] \
    || bad "LAB_GW must be a literal IPv4 address"
# Typed on a console and passed on a command line: plain characters only.
only "$STUDENT_PASSWORD" 'A-Za-z0-9._@%+=-' 64 && [ "${#STUDENT_PASSWORD}" -ge 6 ] \
    || bad "STUDENT_PASSWORD must be 6 to 64 letters, digits or . _ @ % + = -"
if [ -n "$REPO" ]; then
    only "$REPO" 'A-Za-z0-9._:/-' 200 && [[ "$REPO" =~ ^https?://[A-Za-z0-9] ]] \
        || bad "LAB_REPO must be a plain http(s) URL"
fi
only "$POOL" 'A-Za-z0-9_.-' 61 && [[ "$POOL" =~ ^[A-Za-z0-9] ]] \
    || bad "POOL is not a valid pool name"
only "$SNAP" 'A-Za-z0-9_-' 40 && [[ "$SNAP" =~ ^[A-Za-z][A-Za-z0-9_-]+$ ]] \
    || bad "SNAPSHOT must be 2 to 40 letters, digits, dashes or underscores, starting with a letter"
if [ -n "$HOOK" ]; then
    only "$HOOK" 'A-Za-z0-9_.:/-' 120 && [[ "$HOOK" =~ ^[A-Za-z0-9][A-Za-z0-9_.-]*:snippets/[A-Za-z0-9][A-Za-z0-9_.-]*$ ]] \
        || bad "HOOKSCRIPT must look like local:snippets/name.sh, or none"
fi
only "$PVE_SSH_PORT" '0-9' 5 || bad "PVE_SSH_PORT must be a number"
only "$PVE_SSH_TARGET" 'A-Za-z0-9_.@-' 255 \
    && [[ "$PVE_SSH_TARGET" =~ ^[A-Za-z0-9_][A-Za-z0-9_.-]*@[A-Za-z0-9][A-Za-z0-9.-]*$ ]] \
    || bad "PVE_SSH_TARGET must look like user@host"
only "$JUMP" 'A-Za-z0-9_.@:-' 255 && [[ "$JUMP" =~ ^[A-Za-z0-9_] ]] \
    || bad "GRADER_JUMP must look like user@host or user@host:port"
only "$KEY" 'A-Za-z0-9_./-' 255 && [[ "$KEY" =~ ^[A-Za-z0-9_./] ]] \
    || bad "GRADER_KEY must be a plain file path"
[ -f "$KEY" ] || bad "GRADER_KEY does not name a file"

# PVE_KNOWN_HOSTS pins the Proxmox host: while that file exists, only a key
# listed in it is accepted.  PVE_SSH_KEY is the identity for that host; without
# it the calling account's own identity is used.
KNOWN_HOSTS="${PVE_KNOWN_HOSTS:-/opt/lms-kvm/etc/known_hosts}"
PVE_KEY="${PVE_SSH_KEY:-}"
only "$KNOWN_HOSTS" 'A-Za-z0-9_./-' 255 && [[ "$KNOWN_HOSTS" =~ ^/ ]] \
    || bad "PVE_KNOWN_HOSTS must be a plain absolute file path"
PVE_ID=()
if [ -n "$PVE_KEY" ]; then
    only "$PVE_KEY" 'A-Za-z0-9_./-' 255 && [[ "$PVE_KEY" =~ ^/ ]] && [ -f "$PVE_KEY" ] \
        || bad "PVE_SSH_KEY must be a plain absolute path to a key file"
    PVE_ID=(-i "$PVE_KEY" -o IdentitiesOnly=yes)
fi
# The guest is reached only through the Proxmox host.  A fresh clone has a new
# host key each time, so the guest's own key is not checked or saved.
SSH=(ssh -i "$KEY" -o StrictHostKeyChecking=no -o UserKnownHostsFile=/dev/null
     -o BatchMode=yes -o LogLevel=ERROR -o ConnectTimeout=15)
if [ -s "$KNOWN_HOSTS" ]; then
    PVE=(ssh "${PVE_ID[@]}" -o StrictHostKeyChecking=yes -o "UserKnownHostsFile=$KNOWN_HOSTS"
         -o GlobalKnownHostsFile=/dev/null -o BatchMode=yes -o LogLevel=ERROR
         -p "$PVE_SSH_PORT" "$PVE_SSH_TARGET")
    # The hop is a command line: its parts were all held to plain characters above.
    JHOST="$JUMP"; JPORT=22
    case "$JUMP" in *:*) JHOST="${JUMP%:*}"; JPORT="${JUMP##*:}" ;; esac
    only "$JPORT" '0-9' 5 || bad "GRADER_JUMP has a port that is not a number"
    case "$JHOST" in *:*) bad "GRADER_JUMP must look like user@host or user@host:port" ;; esac
    HOP="ssh -o StrictHostKeyChecking=yes -o 'UserKnownHostsFile=$KNOWN_HOSTS' -o GlobalKnownHostsFile=/dev/null"
    HOP+=" -o BatchMode=yes -o ConnectTimeout=15 -o LogLevel=ERROR"
    [ -n "$PVE_KEY" ] && HOP+=" -i '$PVE_KEY' -o IdentitiesOnly=yes"
    HOP+=" -p $JPORT -W %h:%p '$JHOST'"
    SSH+=(-o "ProxyCommand=$HOP")
else
    echo "seed: WARNING: the Proxmox host's SSH key is not pinned ($KNOWN_HOSTS is missing or empty);" \
         "trusting the key on first use. Record it to pin it (see deploy-pve-broker.sh)." >&2
    # accept-new records the Proxmox host key on first use and refuses a changed one.
    PVE=(ssh "${PVE_ID[@]}" -o StrictHostKeyChecking=accept-new -o BatchMode=yes -o LogLevel=ERROR
         -p "$PVE_SSH_PORT" "$PVE_SSH_TARGET")
    SSH+=(-o "ProxyJump=$JUMP")
fi
SSH+=("student@$IP")

log() { printf '\n[seed %s] %s\n' "$VMID" "$*"; }

# --- 1. clone from the template (skip if the VMID already exists) ------------
# Never touch an existing VMID unless its name is the one we were given.
if "${PVE[@]}" "qm status $VMID" >/dev/null 2>&1; then
    existing="$("${PVE[@]}" "qm config $VMID | sed -n 's/^name: //p'" 2>/dev/null | tr -d '\r')"
    if [ "$existing" != "$NAME" ]; then
        log "REFUSING: VMID $VMID already exists as '$existing' (not '$NAME'); will not overwrite a foreign VM"
        exit 1
    fi
    # Only a VM already in the pool is refreshed; one outside it is not ours.
    "${PVE[@]}" "pvesh get '/pools/$POOL' --output-format json" 2>/dev/null \
        | tr -d ' \n' | grep -Eq "\"vmid\":\"?$VMID\"?[,}]" \
        || { log "REFUSING: VMID $VMID exists but is not a member of pool '$POOL' (or the pool could not be read); will not take over a VM from outside the pool"; exit 1; }
    log "VMID $VMID already exists as '$existing' -- refreshing its baseline (no clone)"
else
    log "cloning template $TEMPLATE -> $VMID ($NAME) on $STORAGE (qcow2), full clone"
    # qcow2 is required on a dir storage: raw disks cannot be snapshotted.
    "${PVE[@]}" "qm clone $TEMPLATE $VMID --name '$NAME' --full 1 --storage '$STORAGE' --format qcow2 --pool '$POOL'" \
        || { log "clone FAILED"; exit 1; }
fi
"${PVE[@]}" "pvesh set '/pools/$POOL' --vms $VMID --allow-move 1 >/dev/null 2>&1" || true

# --- 2. static isolated-LAN IP + make sure the spare disk is present ---------
"${PVE[@]}" "qm set $VMID --ipconfig0 'ip=$IP/24,gw=$GW'" >/dev/null || { log "ipconfig set FAILED"; exit 1; }
"${PVE[@]}" "qm config $VMID | grep -q '^virtio2' || qm set $VMID --virtio2 '${STORAGE}:5,discard=on'" >/dev/null

# --- 3. boot and wait for SSH (cloud-init applies the IP + our lab key) ------
# Attach the hookscript before the first start and before the snapshot.
if [ -n "$HOOK" ]; then
    "${PVE[@]}" "f=\$(pvesm path '$HOOK' 2>/dev/null) && [ -x \"\$f\" ]" \
        || { log "the isolation hookscript $HOOK is not installed (or not executable) on the Proxmox host. Install lms-vm-isolate.sh there, or pass HOOKSCRIPT=none to seed without isolation."; exit 1; }
    "${PVE[@]}" "qm set $VMID --hookscript '$HOOK'" >/dev/null || { log "hookscript set FAILED"; exit 1; }
else
    log "WARNING: no isolation hookscript (HOOKSCRIPT=none). This VM can reach the other pool VMs."
fi
"${PVE[@]}" "qm start $VMID" >/dev/null 2>&1 || true
log "waiting for SSH at student@$IP ..."
ready=""
for _ in $(seq 1 60); do
    if "${SSH[@]}" "true" 2>/dev/null; then ready="1"; break; fi
    sleep 5
done
[ -z "$ready" ] && { log "SSH never came up -- aborting"; exit 1; }
# Let cloud-init finish, or its network reconfigure can drop the session.
log "waiting for cloud-init to settle ..."
"${SSH[@]}" "sudo cloud-init status --wait >/dev/null 2>&1 || true" 2>/dev/null || true
sleep 3

# --- 4. reproduce the clean-baseline inside the guest (idempotent) -----------
VOUT=$(timeout 300 "${SSH[@]}" "sudo bash -s '$REPO' '$STUDENT_PASSWORD'" <<'REMOTE'
set -e
REPO="$1"
STUDENT_PASSWORD="$2"
if [ -n "$REPO" ]; then
# local mirror (public mirrorlist repos are unreachable on an isolated network)
mkdir -p /etc/yum.repos.d/disabled
mv /etc/yum.repos.d/rocky*.repo /etc/yum.repos.d/disabled/ 2>/dev/null || true
cat > /etc/yum.repos.d/rocky-local.repo <<EOF
[baseos]
name=Rocky Linux 10 - BaseOS (local)
baseurl=$REPO/BaseOS/x86_64/os/
enabled=1
gpgcheck=1
gpgkey=file:///etc/pki/rpm-gpg/RPM-GPG-KEY-Rocky-10
countme=0
[appstream]
name=Rocky Linux 10 - AppStream (local)
baseurl=$REPO/AppStream/x86_64/os/
enabled=1
gpgcheck=1
gpgkey=file:///etc/pki/rpm-gpg/RPM-GPG-KEY-Rocky-10
countme=0
EOF
fi
dnf clean all >/dev/null 2>&1
dnf -q makecache >/dev/null 2>&1 || { echo "makecache FAILED (package repository unreachable?)"; exit 2; }
# firewalld running, http not allowed; strip test packages; warm the cache
dnf -y install firewalld >/dev/null 2>&1 || true
systemctl enable --now firewalld >/dev/null 2>&1 || true
firewall-cmd --permanent --remove-service=http >/dev/null 2>&1 || true
firewall-cmd --reload >/dev/null 2>&1 || true
dnf -y remove httpd tree >/dev/null 2>&1 || true
dnf -y makecache >/dev/null 2>&1 || true
# console=tty0 LAST so rescue/emergency/rd.break shells render on the VGA console
grubby --update-kernel=ALL --remove-args="console=tty0" >/dev/null 2>&1 || true
grubby --update-kernel=ALL --args="console=tty0" >/dev/null 2>&1 || true
grep -q 'console=tty0' /etc/default/grub 2>/dev/null || \
  sed -i 's/\(GRUB_CMDLINE_LINUX_DEFAULT="[^"]*\)"/\1 console=tty0"/' /etc/default/grub
# student console password (student already has NOPASSWD sudo)
printf 'student:%s\n' "$STUDENT_PASSWORD" | chpasswd
# SELinux permissive so "set enforcing" is real work
setenforce 0 2>/dev/null || true
sed -i 's/^SELINUX=.*/SELINUX=permissive/' /etc/selinux/config
# no swap in the baseline
swapoff -a 2>/dev/null || true
sync; sync; sleep 2
lc="$(grubby --info=DEFAULT 2>/dev/null | sed -n 's/^args=//p' | tr -d '"' | tr ' ' '\n' | grep '^console=' | tail -1)"
echo "  selinux_cfg=$(grep -E '^SELINUX=' /etc/selinux/config)"
echo "  passwd=$(passwd -S student | awk '{print $2}')"
echo "  last_console=$lc"
echo "  firewalld=$(systemctl is-active firewalld) http=$(firewall-cmd --permanent --list-services | tr ' ' '\n' | grep -qx http && echo ALLOWED || echo no)"
echo "  swap=$(swapon --show --noheadings || echo none)"
echo VERIFY_DONE
REMOTE
)
echo "$VOUT"
echo "$VOUT" | grep -q VERIFY_DONE || { log "baseline prep FAILED -- not snapshotting"; exit 1; }
echo "$VOUT" | grep -q "cfg=SELINUX=permissive" 2>/dev/null
echo "$VOUT" | grep -q "last_console=console=tty0" || { log "console=tty0 not last -- aborting"; exit 1; }
echo "$VOUT" | grep -q "passwd=P" || { log "student password not set -- aborting"; exit 1; }

# --- 4b. record the VM's SSH host key where the learner cannot change it ------
# The grader requires this key later.  Stored in the VM's notes on the hypervisor.
HOSTKEY="$("${SSH[@]}" "cat /etc/ssh/ssh_host_ed25519_key.pub" 2>/dev/null | awk '{print $1" "$2}')"
# Read from the guest and placed in a root command line: whole value, one shape.
if only "$HOSTKEY" 'A-Za-z0-9+/= -' 200 && [[ "$HOSTKEY" =~ ^ssh-ed25519\ [A-Za-z0-9+/]{40,120}={0,2}$ ]]; then
    "${PVE[@]}" "qm set $VMID --description 'lms-hostkey: $HOSTKEY'" >/dev/null \
        || { log "could not record the SSH host key -- aborting"; exit 1; }
    log "SSH host key recorded"
else
    log "could not read the VM's SSH host key -- aborting"; exit 1
fi

# --- 5. graceful shutdown, then take the disk-only clean-baseline snapshot ---
log "shutting down cleanly for the snapshot"
"${PVE[@]}" "qm shutdown $VMID --timeout 90 --forceStop 1" >/dev/null 2>&1 || "${PVE[@]}" "qm stop $VMID" >/dev/null 2>&1
for _ in $(seq 1 45); do
    [ "$("${PVE[@]}" "qm status $VMID" 2>/dev/null | awk '{print $2}')" = "stopped" ] && break
    sleep 2
done
"${PVE[@]}" "qm delsnapshot $VMID '$SNAP'" >/dev/null 2>&1 || true
"${PVE[@]}" "qm snapshot $VMID '$SNAP' --description 'LMS pool baseline: the clean state this VM is reset to after each use'" >/dev/null 2>&1 || true
# `qm snapshot` can exit 0 when the storage rejected it, so confirm it exists.
if "${PVE[@]}" "qm listsnapshot $VMID 2>/dev/null | grep -q ' $SNAP '" ; then
    log "clean-baseline snapshot taken -- $NAME ($IP) ready"
else
    log "snapshot did NOT persist (are the disks qcow2?) -- FAILED"; exit 1
fi
