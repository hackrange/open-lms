#!/usr/bin/env bash
#
# deploy_kvm_node.sh - stand up a KVM lab node for RHCSA/RHCE performance labs.
#
# Run as root on a fresh Debian/Ubuntu server, bare metal preferred.  Installs
# libvirt + QEMU, a Rocky golden image, the lab network and the provision,
# teardown and grading scripts.  Without /dev/kvm the VMs fall back to slow
# software emulation (testing only).
#
# Safe to re-run.  Configure via the LMS_KVM_* environment variables below.
#
# Author: Tim Rice
set -euo pipefail

# --- configuration (override via environment) -------------------------------
# DISTRO: rocky or alma (RHEL itself needs a subscription per machine).
BASE="${LMS_KVM_BASE:-/opt/lms-kvm}"
DISTRO="${LMS_KVM_DISTRO:-rocky}"        # rocky | alma
# RHEL major version the exam targets.  Version 10 needs an x86-64-v3 CPU.
ROCKY_VER="${LMS_KVM_RHEL_VER:-10}"
case "$DISTRO" in
  rocky) GOLD_URL="${LMS_KVM_GOLD_URL:-https://download.rockylinux.org/pub/rocky/${ROCKY_VER}/images/x86_64/Rocky-${ROCKY_VER}-GenericCloud-Base.latest.x86_64.qcow2}" ;;
  alma)  GOLD_URL="${LMS_KVM_GOLD_URL:-https://repo.almalinux.org/almalinux/${ROCKY_VER}/cloud/x86_64/images/AlmaLinux-${ROCKY_VER}-GenericCloud-latest.x86_64.qcow2}" ;;
  *)     echo "unknown DISTRO=$DISTRO (use rocky or alma)" >&2; exit 1 ;;
esac
NET_NAME="${LMS_KVM_NET:-labnet-rh}"
NET_BRIDGE="${LMS_KVM_NET_BRIDGE:-virbr-rh}"
NET_SUBNET="${LMS_KVM_NET_SUBNET:-192.168.86}"   # a /24; .1 is the host, .2-.254 DHCP
BROKER_PORT="${LMS_KVM_BROKER_PORT:-9443}"
BROKER_BIND="${LMS_KVM_BROKER_BIND:-0.0.0.0}"

SRC_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

log() { printf '\033[1;36m[kvm-deploy]\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33m[kvm-deploy] WARNING:\033[0m %s\n' "$*" >&2; }
die() { printf '\033[1;31m[kvm-deploy] ERROR:\033[0m %s\n' "$*" >&2; exit 1; }

[ "$(id -u)" -eq 0 ] || die "run as root (sudo $0)"

# --- 1. packages ------------------------------------------------------------
log "installing virtualization packages ..."
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq \
    qemu-kvm libvirt-daemon-system libvirt-clients virtinst \
    qemu-utils cloud-image-utils libguestfs-tools \
    curl jq python3 >/dev/null
systemctl enable --now libvirtd >/dev/null 2>&1 || true

# --- 2. virtualization acceleration check -----------------------------------
if [ -e /dev/kvm ]; then
    ACCEL="kvm"; VIRT_TYPE="kvm"
    log "hardware virtualization present (/dev/kvm) -> using KVM acceleration."
else
    ACCEL="tcg"; VIRT_TYPE="qemu"
    warn "/dev/kvm NOT found: this host cannot hardware-accelerate VMs."
    warn "Falling back to software emulation (TCG) -- usable for testing only."
    warn "For real student use, run on bare metal, or enable NESTED virt on the"
    warn "parent hypervisor and expose the CPU vmx/svm flags to this machine."
fi

# --- 3. directories ---------------------------------------------------------
log "creating ${BASE} ..."
mkdir -p "$BASE"/{images,overlays,seeds,bin,etc,log}
chmod 0755 "$BASE"

# --- 4. golden image --------------------------------------------------------
GOLD="$BASE/images/rocky-${ROCKY_VER}-golden.qcow2"
if [ -f "$GOLD" ]; then
    log "golden image already present: $GOLD"
else
    log "downloading Rocky ${ROCKY_VER} cloud image (this is large) ..."
    curl -fL --retry 3 -o "$GOLD.tmp" "$GOLD_URL" || die "download failed: $GOLD_URL"
    # Best-effort checksum check.
    SUM_URL="$(dirname "$GOLD_URL")/Rocky-${ROCKY_VER}-GenericCloud-Base.latest.x86_64.qcow2.CHECKSUM"
    if curl -fsL -o "$BASE/images/CHECKSUM" "$SUM_URL" 2>/dev/null; then
        want="$(awk '/SHA256/ && /qcow2\)/ {print $NF}' "$BASE/images/CHECKSUM" | head -1)"
        if [ -n "$want" ]; then
            got="$(sha256sum "$GOLD.tmp" | awk '{print $1}')"
            [ "$want" = "$got" ] || die "checksum mismatch (want $want got $got)"
            log "checksum verified."
        fi
    else
        warn "could not fetch CHECKSUM; skipping verification."
    fi
    mv "$GOLD.tmp" "$GOLD"
fi

# The guest agent lets the host read the VM's IP and shut it down cleanly.
if command -v virt-customize >/dev/null 2>&1; then
    log "preparing golden image (installing qemu-guest-agent) ..."
    virt-customize -a "$GOLD" \
        --install qemu-guest-agent \
        --run-command 'systemctl enable qemu-guest-agent' \
        >/dev/null 2>&1 || warn "virt-customize step failed (non-fatal); IP detection will use DHCP leases."
fi

# --- 5. isolated lab network (NAT so VMs can reach the internet for dnf) -----
if virsh net-info "$NET_NAME" >/dev/null 2>&1; then
    log "network $NET_NAME already defined."
else
    log "defining lab network $NET_NAME (${NET_SUBNET}.0/24, NAT) ..."
    sed -e "s/@NET_NAME@/$NET_NAME/g" \
        -e "s/@NET_BRIDGE@/$NET_BRIDGE/g" \
        -e "s/@SUBNET@/$NET_SUBNET/g" \
        "$SRC_DIR/networks/labnet-rh.xml" > "$BASE/etc/${NET_NAME}.xml"
    virsh net-define "$BASE/etc/${NET_NAME}.xml"
    virsh net-autostart "$NET_NAME"
    virsh net-start "$NET_NAME" || true
fi

# --- 6. install the per-session scripts + cloud-init templates ---------------
log "installing provision/teardown scripts and templates ..."
install -m 0755 "$SRC_DIR/bin/provision-vm"   "$BASE/bin/provision-vm"
install -m 0755 "$SRC_DIR/bin/teardown-vm"    "$BASE/bin/teardown-vm"
install -m 0755 "$SRC_DIR/bin/grade-exam"     "$BASE/bin/grade-exam"
cp "$SRC_DIR/cloud-init/user-data.tmpl" "$BASE/etc/user-data.tmpl"
cp "$SRC_DIR/cloud-init/meta-data.tmpl" "$BASE/etc/meta-data.tmpl"
mkdir -p "$BASE/exams"
cp "$SRC_DIR"/exams/*.json "$BASE/exams/" 2>/dev/null || true

cat > "$BASE/etc/kvm-lab.conf" <<EOF
# Generated by deploy_kvm_node.sh -- resolved lab node configuration.
LMS_KVM_BASE=$BASE
LMS_KVM_GOLD=$GOLD
LMS_KVM_NET=$NET_NAME
LMS_KVM_VIRT_TYPE=$VIRT_TYPE
LMS_KVM_ACCEL=$ACCEL
LMS_KVM_ROCKY_VER=$ROCKY_VER
EOF

# --- 7. grader keypair ------------------------------------------------------
# The exam grader logs into each VM with this key.
if [ ! -f "$BASE/etc/grader_key" ]; then
    ( umask 077; ssh-keygen -t ed25519 -N '' -f "$BASE/etc/grader_key" -C 'lms-exam-grader' >/dev/null )
    log "generated grader keypair at $BASE/etc/grader_key"
fi

log "DONE."
echo
echo "  Standalone libvirt KVM node ready.  Acceleration: $ACCEL"
echo "  Golden image : $GOLD"
echo "  Lab network  : $NET_NAME (${NET_SUBNET}.0/24, NAT)"
echo "  Grader key   : $BASE/etc/grader_key(.pub)"
echo
echo "  Self-test (provision an exam VM, grade a blank attempt, tear down):"
echo "    $BASE/bin/provision-vm --name selftest --exam example-exam | tee /tmp/vm.json | jq ."
echo "    IP=\$(jq -r .ip /tmp/vm.json)"
echo "    $BASE/bin/grade-exam --target \$IP --key $BASE/etc/grader_key --exam $BASE/exams/example-exam.json --no-hostkey --pretty"
echo "    $BASE/bin/teardown-vm selftest"
echo
echo "  NOTE: this is the STANDALONE libvirt backend (one KVM host, CLI-driven)."
echo "  For the Proxmox-managed backend (recommended), see labs/kvm/README.md and"
echo "  run bin/pve-broker.py against your Proxmox API with a strict VMID allowlist."
