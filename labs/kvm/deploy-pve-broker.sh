#!/usr/bin/env bash
# =============================================================================
# deploy-pve-broker.sh -- install the LMS Proxmox exam/practice broker on a
# Proxmox host.  The broker pulls its Proxmox and console config from the LMS,
# so add a matching row (same token) under Admin -> Live Labs -> Proxmox servers.
#
# Run as root on the Proxmox host, from this repo's labs/kvm directory:
#   sudo ./deploy-pve-broker.sh \
#        --token   <broker-token>                       \
#        --lms-url https://lms.example.com/api/pve-node-config.php \
#        --jump    root@thisproxmox.example.com:22     \
#        --allow-from 203.0.113.10                     \
#        [--subnet 10.0.20.] [--port 9440] [--bind 0.0.0.0] [--plain-http]
#
# --allow-from is the LMS host's address; no other caller may connect.
# --plain-http is only for a broker on the LMS host itself; otherwise the broker
# serves HTTPS and the script prints the certificate fingerprint for the LMS form.
#
# Idempotent: safe to re-run.  Author: Tim Rice
# =============================================================================
set -euo pipefail

TOKEN="" ; LMS_URL="" ; JUMP="" ; SUBNET="10.0.20." ; PORT="9440" ; BIND="0.0.0.0"
ALLOW_FROM="" ; PLAIN=0
while [ $# -gt 0 ]; do
    case "$1" in
        --token)   TOKEN="$2";   shift 2;;
        --lms-url) LMS_URL="$2"; shift 2;;
        --jump)    JUMP="$2";    shift 2;;
        --subnet)  SUBNET="$2";  shift 2;;
        --port)    PORT="$2";    shift 2;;
        --bind)    BIND="$2";    shift 2;;
        --allow-from) ALLOW_FROM="$2"; shift 2;;
        --plain-http) PLAIN=1;   shift;;
        *) echo "unknown option: $1" >&2; exit 1;;
    esac
done

log() { printf '\n\033[1;36m[pve-broker]\033[0m %s\n' "$*"; }
die() { printf '\n\033[1;31m[pve-broker] ERROR:\033[0m %s\n' "$*" >&2; exit 1; }
[ "$(id -u)" -eq 0 ] || die "run as root (sudo)."
HERE="$(cd "$(dirname "$0")" && pwd)"

[ -n "$TOKEN" ]   || read -rsp "Broker token (X-Broker-Token, must match the LMS row): " TOKEN; echo
[ -n "$LMS_URL" ] || read -rp  "LMS config URL (https://.../api/pve-node-config.php): " LMS_URL
[ -n "$JUMP" ]    || read -rp  "Grader jump host (root@thisproxmox:22): " JUMP
[ -n "$TOKEN" ] && [ -n "$LMS_URL" ] && [ -n "$JUMP" ] || die "token, LMS URL and jump host are required."
[ -n "$ALLOW_FROM" ] || read -rp "Address the LMS connects from (only it may reach the broker): " ALLOW_FROM
[[ "$ALLOW_FROM" =~ ^[0-9A-Fa-f:.,/\ ]+$ ]] || die "--allow-from must be addresses or CIDRs, comma separated."
# These are written to the broker's settings file, one per line, and the jump
# host is later used in ssh commands: whole value, characters first.
case "$TOKEN$LMS_URL" in *[[:space:][:cntrl:]]*) die "the token and the LMS URL may not hold spaces or line breaks." ;; esac
case "$JUMP" in -*|*[!A-Za-z0-9_.@:-]*) die "--jump must look like root@host or root@host:22." ;; esac
case "$SUBNET" in *[!0-9.]*) die "--subnet must be an address prefix such as 10.0.20." ;; esac
case "$PORT" in ''|*[!0-9]*) die "--port must be a number." ;; esac
case "$BIND" in ''|*[!0-9A-Fa-f:.]*) die "--bind must be an IP address." ;; esac

# jq is for the grader
{ command -v python3 && command -v jq && command -v ssh; } >/dev/null 2>&1 \
    || { apt-get update -qq && apt-get install -y -qq python3 openssh-client jq; }

# ---- 1. install the broker + grader + exam definitions ----------------------
install -d -m 0755 /opt/lms-kvm/bin /opt/lms-kvm/etc /opt/lms-kvm/exams
install -m 0755 "$HERE/bin/pve-broker.py"         /opt/lms-kvm/bin/pve-broker.py
install -m 0755 "$HERE/bin/grade-exam"            /opt/lms-kvm/bin/grade-exam
install -m 0755 "$HERE/proxmox/seed-pool-vm.sh"   /opt/lms-kvm/bin/seed-pool-vm.sh
if [ -d "$HERE/exams" ]; then cp -f "$HERE/exams/"*.json /opt/lms-kvm/exams/ 2>/dev/null || true; fi

# ---- 2. grader SSH key ------------------------------------------------------
if [ ! -f /opt/lms-kvm/etc/grader_key ]; then
    log "generating grader SSH key..."
    ssh-keygen -t ed25519 -N '' -f /opt/lms-kvm/etc/grader_key -q
fi
chmod 600 /opt/lms-kvm/etc/grader_key

# ---- 2b. TLS certificate (the LMS pins it by fingerprint) -------------------
TLS_ENV=""
if [ "$PLAIN" = 0 ]; then
    if [ ! -f /opt/lms-kvm/etc/tls.crt ]; then
        log "generating the broker's TLS certificate..."
        openssl req -x509 -newkey rsa:2048 -nodes -days 3650 \
            -keyout /opt/lms-kvm/etc/tls.key -out /opt/lms-kvm/etc/tls.crt \
            -subj "/CN=lms-pve-broker" >/dev/null 2>&1
    fi
    chmod 600 /opt/lms-kvm/etc/tls.key
    TLS_ENV="BROKER_TLS_CERT=/opt/lms-kvm/etc/tls.crt
BROKER_TLS_KEY=/opt/lms-kvm/etc/tls.key"
fi

# ---- 3. environment (identity + local paths only; no Proxmox secrets) -------
# Keep the console password across re-runs.
STUDENT_PW="$(sed -n 's/^STUDENT_PASSWORD=//p' /etc/lms-pve-broker.env 2>/dev/null | head -1)"
[ -n "$STUDENT_PW" ] || STUDENT_PW="$(head -c 48 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 14)"
ENVF=/etc/lms-pve-broker.env
umask 077
cat > "$ENVF" <<EOF
# LMS Proxmox broker -- Proxmox + console config is pulled from the LMS.
BROKER_TOKEN=$TOKEN
LMS_CONFIG_URL=$LMS_URL
LMS_CONFIG_TTL=60
GRADER_KEY=/opt/lms-kvm/etc/grader_key
GRADER_USER=student
GRADER_JUMP=$JUMP
GRADE_REBOOT=1
GRADE_EXAM=/opt/lms-kvm/bin/grade-exam
EXAM_DIR=/opt/lms-kvm/exams
PVE_GRADE_SUBNET=$SUBNET
BROKER_BIND=$BIND
BROKER_PORT=$PORT
BROKER_ALLOW_FROM=$ALLOW_FROM
$TLS_ENV
# Console password given to the student account of every seeded VM. Enter the
# same value in the LMS (Admin -> Live Labs -> VM console login).
STUDENT_PASSWORD=$STUDENT_PW
EOF
chmod 600 "$ENVF"

# ---- 4. systemd service -----------------------------------------------------
cat > /etc/systemd/system/lms-pve-broker.service <<'EOF'
[Unit]
Description=LMS Proxmox lab and exam broker
After=network-online.target
Wants=network-online.target

[Service]
EnvironmentFile=/etc/lms-pve-broker.env
ExecStart=/usr/bin/python3 /opt/lms-kvm/bin/pve-broker.py
Restart=on-failure
RestartSec=3
User=root
# The broker needs root for the grader key and SSH to Proxmox, so it is boxed
# in by systemd instead.
NoNewPrivileges=yes
PrivateTmp=yes
ProtectSystem=full
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectKernelLogs=yes
ProtectControlGroups=yes
ProtectClock=yes
ProtectHostname=yes
RestrictSUIDSGID=yes
RestrictRealtime=yes
RestrictNamespaces=yes
LockPersonality=yes
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX
SystemCallArchitectures=native
UMask=0077

[Install]
WantedBy=multi-user.target
EOF
systemctl daemon-reload
systemctl enable --now lms-pve-broker.service
sleep 2

log "DONE."
echo
SCHEME=https; [ "$PLAIN" = 1 ] && SCHEME=http
echo "  Broker listening on ${BIND}:${PORT} (${SCHEME}), callers allowed: ${ALLOW_FROM}."
if [ "$PLAIN" = 0 ]; then
    echo "  Certificate fingerprint (SHA-256), for the LMS form:"
    echo "    $(openssl x509 -in /opt/lms-kvm/etc/tls.crt -noout -fingerprint -sha256 | cut -d= -f2)"
fi
echo
echo "  Next steps:"
echo "   1. In the LMS: Admin -> Live Labs -> Proxmox servers -> Add a server,"
echo "      using the SAME broker token, this host's broker URL (${SCHEME}://<ip>:${PORT})"
[ "$PLAIN" = 0 ] && echo "      and the certificate fingerprint above."
echo "      Fill in the Proxmox host, API token, pool, template, snapshot and console login."
echo "   2. Add this grader public key to the exam-VM baseline (student's authorized_keys):"
echo "      ----8<----"
cat /opt/lms-kvm/etc/grader_key.pub | sed 's/^/      /'
echo "      ---->8----"
echo "   3. Console password for seeded VMs: ${STUDENT_PW}"
echo "      Enter it in the LMS under Admin -> Live Labs -> VM console login."
echo "   4. Seed the VM pool on this Proxmox with labs/kvm/proxmox/seed-pool-vm.sh,"
echo "      and register the VMIDs (exam_vm_pool.pve_node_id = this server's id)."
