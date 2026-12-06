#!/usr/bin/env bash
#
# build-rocky-template.sh - build the Rocky Linux cloud-init template that the
# exam VMs are cloned from.  Run on the Proxmox host (it uses `qm`).
#
# Re-running destroys and recreates the given VMID.  Keep the template VMID
# outside the broker's student VMID allowlist.
#
# Requires qm, qemu-img, curl, and libguestfs-tools when WITH_GUI/WITH_TOOLS is on.
#
# Author: Tim Rice
set -euo pipefail

# --- configuration (override via environment) -------------------------------
TEMPLATE_VMID="${TEMPLATE_VMID:-9000}"       # MUST be outside the student allowlist range
TEMPLATE_NAME="${TEMPLATE_NAME:-rocky10-lab-template}"
RHEL_VER="${RHEL_VER:-10}"                    # RHEL major version to mirror
DISTRO="${DISTRO:-rocky}"                     # rocky | alma
STORAGE="${STORAGE:-local-lvm}"              # Proxmox storage for the disk
BRIDGE="${BRIDGE:-vmbr0}"
MEM="${MEM:-4096}"
CORES="${CORES:-2}"
ROOT_GROW="${ROOT_GROW:-+8G}"                # grow the root disk (GUI needs room)
WITH_GUI="${WITH_GUI:-1}"                    # 1 = install GNOME (graphical exam env)
WITH_TOOLS="${WITH_TOOLS:-1}"                # 1 = preinstall common exam packages
WORKDIR="${WORKDIR:-/var/lib/vz/template/qcow}"

# Every setting ends up in a qm command line or a file path: each is tested on
# the whole value, characters first.
bad() { echo "template: $1" >&2; exit 1; }
# only VALUE CHARS MAX: not empty, at most MAX long, no character outside CHARS.
only() {
    local LC_ALL=C
    [ "${#1}" -le "$3" ] || return 1
    case "$1" in ''|*[!$2]*) return 1 ;; esac
}
only "$TEMPLATE_VMID" '0-9' 9 && [[ "$TEMPLATE_VMID" =~ ^[1-9][0-9]{2,8}$ ]] \
    || bad "TEMPLATE_VMID must be a number from 100 up"
only "$TEMPLATE_NAME" 'A-Za-z0-9.-' 63 && [[ "$TEMPLATE_NAME" =~ ^[A-Za-z0-9] ]] \
    || bad "TEMPLATE_NAME must be letters, digits, dots and dashes"
only "$RHEL_VER" '0-9.' 5 && [[ "$RHEL_VER" =~ ^[0-9] ]] || bad "RHEL_VER must be a version number such as 10"
only "$STORAGE" 'A-Za-z0-9_.-' 61 && [[ "$STORAGE" =~ ^[A-Za-z0-9] ]] || bad "STORAGE is not a valid storage name"
only "$BRIDGE" 'A-Za-z0-9_.-' 15 && [[ "$BRIDGE" =~ ^[A-Za-z] ]] || bad "BRIDGE is not a valid bridge name"
only "$MEM" '0-9' 7 || bad "MEM must be a number of megabytes"
only "$CORES" '0-9' 3 || bad "CORES must be a number"
[ -z "$ROOT_GROW" ] || { only "$ROOT_GROW" '0-9+KMGT' 12 && [[ "$ROOT_GROW" =~ ^\+?[0-9]+[KMGT]?$ ]]; } \
    || bad "ROOT_GROW must look like +8G"
only "$WORKDIR" 'A-Za-z0-9_./-' 200 && [[ "$WORKDIR" =~ ^/ ]] || bad "WORKDIR must be a plain absolute path"

case "$DISTRO" in
  rocky) IMG_URL="https://download.rockylinux.org/pub/rocky/${RHEL_VER}/images/x86_64/Rocky-${RHEL_VER}-GenericCloud-Base.latest.x86_64.qcow2" ;;
  alma)  IMG_URL="https://repo.almalinux.org/almalinux/${RHEL_VER}/cloud/x86_64/images/AlmaLinux-${RHEL_VER}-GenericCloud-latest.x86_64.qcow2" ;;
  *) echo "unknown DISTRO=$DISTRO" >&2; exit 1 ;;
esac

log() { printf '\033[1;36m[template]\033[0m %s\n' "$*"; }
command -v qm >/dev/null || { echo "run this on the Proxmox host (qm not found)" >&2; exit 1; }

mkdir -p "$WORKDIR"
IMG="$WORKDIR/$(basename "$IMG_URL")"

# --- 1. fetch the cloud image -----------------------------------------------
if [ ! -f "$IMG" ]; then
    log "downloading $IMG_URL ..."
    curl -fL --retry 3 -o "$IMG.tmp" "$IMG_URL"
    # Verify against IMG_SHA256 when set, else the checksum file published
    # next to the image (which does not protect against a compromised mirror).
    GOT_SHA="$(sha256sum "$IMG.tmp" | awk '{print $1}')"
    WANT_SHA="${IMG_SHA256:-}"
    if [ -z "$WANT_SHA" ]; then
        WANT_SHA="$(curl -fsL --retry 3 "${IMG_URL}.CHECKSUM" 2>/dev/null | grep -Eo '[0-9a-f]{64}' | head -1 || true)"
        [ -n "$WANT_SHA" ] || WANT_SHA="$(curl -fsL --retry 3 "$(dirname "$IMG_URL")/CHECKSUM" 2>/dev/null | grep -F "$(basename "$IMG_URL")" | grep -Eo '[0-9a-f]{64}' | head -1 || true)"
    fi
    if [ -z "$WANT_SHA" ]; then
        rm -f "$IMG.tmp"
        echo "No checksum available for $IMG_URL. Set IMG_SHA256=<sha256> and run again." >&2; exit 1
    fi
    if [ "$GOT_SHA" != "$WANT_SHA" ]; then
        rm -f "$IMG.tmp"
        echo "Checksum mismatch for the cloud image: got $GOT_SHA, expected $WANT_SHA. Nothing was installed." >&2; exit 1
    fi
    log "cloud image checksum verified: $GOT_SHA"
    mv "$IMG.tmp" "$IMG"
fi
# Work on a copy; keep the download.
BUILD="$WORKDIR/build-${TEMPLATE_VMID}.qcow2"
cp -f "$IMG" "$BUILD"

# --- 2. customize the image (GNOME + exam tools) ----------------------------
if [ "$WITH_GUI" = "1" ] || [ "$WITH_TOOLS" = "1" ]; then
    command -v virt-customize >/dev/null || { echo "install libguestfs-tools for GUI/tools baking" >&2; exit 1; }
    ARGS=()
    if [ "$WITH_TOOLS" = "1" ]; then
        ARGS+=(--install "vim,bash-completion,tar,rsync,firewalld,httpd,nfs-utils,chrony,lvm2,policycoreutils-python-utils,setroubleshoot-server,cronie,podman,man-db,man-pages")
        ARGS+=(--run-command "systemctl enable firewalld chronyd crond")
    fi
    if [ "$WITH_GUI" = "1" ]; then
        log "baking in the GNOME desktop (this is large and slow) ..."
        ARGS+=(--run-command 'dnf -y group install "Server with GUI" || dnf -y groupinstall "Server with GUI"')
        ARGS+=(--run-command 'systemctl set-default graphical.target')
    fi
    log "running virt-customize ..."
    virt-customize -a "$BUILD" \
        "${ARGS[@]}" \
        --run-command 'systemctl enable qemu-guest-agent' \
        --run-command 'dnf clean all' \
        --selinux-relabel
fi

# --- 3. (re)create the VM and import the disk -------------------------------
if qm status "$TEMPLATE_VMID" >/dev/null 2>&1; then
    log "removing existing VMID $TEMPLATE_VMID ..."
    qm stop "$TEMPLATE_VMID" >/dev/null 2>&1 || true
    qm destroy "$TEMPLATE_VMID" --purge >/dev/null 2>&1 || true
fi

log "creating VM $TEMPLATE_VMID ($TEMPLATE_NAME) ..."
# --cpu host for the RHEL 10 x86-64-v3 baseline; std VGA for the VNC console.
qm create "$TEMPLATE_VMID" \
    --name "$TEMPLATE_NAME" \
    --memory "$MEM" --cores "$CORES" --cpu host \
    --machine q35 --bios seabios \
    --net0 "virtio,bridge=$BRIDGE" \
    --scsihw virtio-scsi-single \
    --serial0 socket --vga std \
    --ostype l26 --agent enabled=1

log "importing disk ..."
# PVE 8+ imports directly as scsi0.
qm set "$TEMPLATE_VMID" --scsi0 "${STORAGE}:0,import-from=${BUILD}"
qm set "$TEMPLATE_VMID" --ide2 "${STORAGE}:cloudinit"
qm set "$TEMPLATE_VMID" --boot "order=scsi0"
[ -n "$ROOT_GROW" ] && qm resize "$TEMPLATE_VMID" scsi0 "$ROOT_GROW"

# --- 4. convert to a template -----------------------------------------------
log "converting to template ..."
qm template "$TEMPLATE_VMID"
rm -f "$BUILD"

log "DONE.  Template $TEMPLATE_VMID ready."
echo
echo "  Set the broker's PVE_TEMPLATE_VMID=$TEMPLATE_VMID"
echo "  Ensure $TEMPLATE_VMID is OUTSIDE PVE_ALLOWED_MIN..PVE_ALLOWED_MAX."
echo "  The broker clones this per student and sets ciuser/cipassword/sshkeys."
