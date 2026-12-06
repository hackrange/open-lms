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
#        [--subnet 10.0.20.] [--port 9440] [--bind ADDRESS] [--plain-http]
#        [--user lms-broker | --run-as-root]
#
# --allow-from is the LMS host's address; no other caller may connect.
# --bind is the one local address to listen on. Left out, it is the address this
# host uses to reach the first --allow-from address; 0.0.0.0 only when that
# cannot be worked out, or when asked for.
# --plain-http is only for a broker on the LMS host itself; otherwise the broker
# serves HTTPS and the script prints the certificate fingerprint for the LMS form.
# The broker runs as the unprivileged user --user (created when missing).
# --run-as-root keeps the old arrangement, where it runs as root and uses root's
# own SSH identity.
#
# SSH host keys: /opt/lms-kvm/etc/known_hosts pins the jump host (the Proxmox
# host).  While that file exists, seeding and grading accept no other key.  The
# script writes it when the jump host is this machine; for a remote one, record
# the key yourself (the command is printed at the end).
#
# Idempotent: safe to re-run, but a re-run restarts the broker, so not while an
# exam is being graded.  Author: Tim Rice
# =============================================================================
set -euo pipefail

TOKEN="" ; LMS_URL="" ; JUMP="" ; SUBNET="10.0.20." ; PORT="9440" ; BIND=""
ALLOW_FROM="" ; PLAIN=0 ; RUN_USER="lms-broker" ; AS_ROOT=0 ; USER_GIVEN=0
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
        --user)    RUN_USER="$2"; USER_GIVEN=1; shift 2;;
        --run-as-root) AS_ROOT=1; USER_GIVEN=1; shift;;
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
case "$BIND" in *[!0-9A-Fa-f:.]*) die "--bind must be an IP address." ;; esac
case "$RUN_USER" in ''|[!a-z_]*|*[!a-z0-9_-]*) die "--user must be a plain account name." ;; esac
[ "${#RUN_USER}" -le 31 ] || die "--user is too long."
[ "$RUN_USER" != root ] || die "use --run-as-root to run the broker as root."
# An install that runs as root stays that way until --user is given: the
# unprivileged account needs its own key authorized on the Proxmox host first.
if [ "$USER_GIVEN" = 0 ] && grep -qx 'User=root' /etc/systemd/system/lms-pve-broker.service 2>/dev/null; then
    AS_ROOT=1
    printf '\n\033[1;33m[pve-broker] NOTE:\033[0m this install runs the broker as root and is left that way. Re-run with --user lms-broker to move it to an unprivileged account.\n' >&2
fi
[ "$AS_ROOT" = 1 ] && RUN_USER=root

# No --bind: keep the address of an earlier run, else listen only on the
# address this host reaches the LMS from.
[ -n "$BIND" ] || BIND="$(sed -n 's/^BROKER_BIND=//p' /etc/lms-pve-broker.env 2>/dev/null | head -n 1 || true)"
case "$BIND" in *[!0-9A-Fa-f:.]*) die "BROKER_BIND in /etc/lms-pve-broker.env is not an IP address." ;; esac
if [ -z "$BIND" ]; then
    FIRST="${ALLOW_FROM%%[, ]*}"; FIRST="${FIRST%%/*}"
    BIND="$(ip -o route get "$FIRST" 2>/dev/null | sed -n 's/.* src \([0-9]\{1,3\}\(\.[0-9]\{1,3\}\)\{3\}\)\( .*\)\{0,1\}$/\1/p' | head -n 1 || true)"
    if [ -z "$BIND" ]; then
        BIND="0.0.0.0"
        printf '\n\033[1;33m[pve-broker] WARNING:\033[0m could not work out which local address faces %s; listening on every address. Pass --bind to narrow it.\n' "$FIRST" >&2
    fi
fi

# jq is for the grader
{ command -v python3 && command -v jq && command -v ssh; } >/dev/null 2>&1 \
    || { apt-get update -qq && apt-get install -y -qq python3 openssh-client jq; }

# ---- 0. the account the broker runs as --------------------------------------
STATE=/var/lib/lms-pve-broker
if [ "$AS_ROOT" = 0 ] && ! id "$RUN_USER" >/dev/null 2>&1; then
    log "creating the service account $RUN_USER..."
    useradd --system --user-group --home-dir "$STATE" --no-create-home --shell /usr/sbin/nologin "$RUN_USER"
fi
RUN_GROUP="$(id -gn "$RUN_USER")"

# ---- 1. install the broker + grader + exam definitions ----------------------
# Owned by root, readable by the broker's group: the broker can use its keys and
# the exam files (which hold the answers) but cannot change them.
install -d -m 0755 /opt/lms-kvm /opt/lms-kvm/bin
install -d -m 0750 -o root -g "$RUN_GROUP" /opt/lms-kvm/etc /opt/lms-kvm/exams
install -m 0755 "$HERE/bin/pve-broker.py"         /opt/lms-kvm/bin/pve-broker.py
install -m 0755 "$HERE/bin/grade-exam"            /opt/lms-kvm/bin/grade-exam
install -m 0755 "$HERE/proxmox/seed-pool-vm.sh"   /opt/lms-kvm/bin/seed-pool-vm.sh
if [ -d "$HERE/exams" ]; then
    for f in "$HERE/exams/"*.json; do
        [ -f "$f" ] && install -m 0640 -o root -g "$RUN_GROUP" "$f" /opt/lms-kvm/exams/
    done
fi

# ---- 2. grader SSH key ------------------------------------------------------
if [ ! -f /opt/lms-kvm/etc/grader_key ]; then
    log "generating grader SSH key..."
    ssh-keygen -t ed25519 -N '' -f /opt/lms-kvm/etc/grader_key -q
fi
# ssh refuses a private key its own user owns when the group can read it.
KEY_MODE=640; [ "$AS_ROOT" = 1 ] && KEY_MODE=600
chown root:"$RUN_GROUP" /opt/lms-kvm/etc/grader_key
if [ ! -s /opt/lms-kvm/etc/grader_key.pub ]; then
    chmod 600 /opt/lms-kvm/etc/grader_key
    ssh-keygen -y -f /opt/lms-kvm/etc/grader_key > /opt/lms-kvm/etc/grader_key.pub 2>/dev/null \
        || rm -f /opt/lms-kvm/etc/grader_key.pub
fi
chmod "$KEY_MODE" /opt/lms-kvm/etc/grader_key
if [ -f /opt/lms-kvm/etc/grader_key.pub ]; then
    chown root:"$RUN_GROUP" /opt/lms-kvm/etc/grader_key.pub; chmod 644 /opt/lms-kvm/etc/grader_key.pub
fi

# ---- 2a. SSH identity and pinned host key for the Proxmox (jump) host -------
PVE_KEY_ENV=""
if [ "$AS_ROOT" = 0 ]; then
    if [ ! -f /opt/lms-kvm/etc/pve_ssh_key ]; then
        log "generating the broker's SSH key for the Proxmox host..."
        ssh-keygen -t ed25519 -N '' -C "lms-pve-broker" -f /opt/lms-kvm/etc/pve_ssh_key -q
    fi
    chown root:"$RUN_GROUP" /opt/lms-kvm/etc/pve_ssh_key
    if [ ! -s /opt/lms-kvm/etc/pve_ssh_key.pub ]; then
        chmod 600 /opt/lms-kvm/etc/pve_ssh_key
        ssh-keygen -y -f /opt/lms-kvm/etc/pve_ssh_key > /opt/lms-kvm/etc/pve_ssh_key.pub \
            || die "could not read /opt/lms-kvm/etc/pve_ssh_key."
    fi
    chmod 640 /opt/lms-kvm/etc/pve_ssh_key
    chown root:"$RUN_GROUP" /opt/lms-kvm/etc/pve_ssh_key.pub; chmod 644 /opt/lms-kvm/etc/pve_ssh_key.pub
    PVE_KEY_ENV="PVE_SSH_KEY=/opt/lms-kvm/etc/pve_ssh_key"
fi
KNOWN=/opt/lms-kvm/etc/known_hosts
JUMP_HOSTPORT="${JUMP#*@}"
JUMP_HOST="${JUMP_HOSTPORT%%:*}"
JUMP_PORT=22
case "$JUMP_HOSTPORT" in *:*) JUMP_PORT="${JUMP_HOSTPORT##*:}" ;; esac
case "$JUMP_PORT" in ''|*[!0-9]*) die "--jump has a port that is not a number." ;; esac
KNOWN_NAME="$JUMP_HOST"; [ "$JUMP_PORT" = 22 ] || KNOWN_NAME="[$JUMP_HOST]:$JUMP_PORT"
if [ ! -s "$KNOWN" ]; then
    # This machine's own key needs no trust on first use; a remote one is left to the operator.
    case "$JUMP_HOST" in
        *[!0-9.]*) JUMP_ADDR="$(getent ahostsv4 "$JUMP_HOST" 2>/dev/null | awk 'NR==1 {print $1}' || true)" ;;
        *)         JUMP_ADDR="$JUMP_HOST" ;;
    esac
    # Pinned only when that address and port really answer with this key (a forwarded port may not).
    if [ -n "$JUMP_ADDR" ] && ip -o -4 addr show 2>/dev/null | awk '{print $4}' | cut -d/ -f1 | grep -Fxq "$JUMP_ADDR" \
        && [ -r /etc/ssh/ssh_host_ed25519_key.pub ] \
        && ssh-keyscan -T 5 -t ed25519 -p "$JUMP_PORT" "$JUMP_ADDR" 2>/dev/null | awk '{print $3}' \
            | grep -Fxq "$(awk '{print $2}' /etc/ssh/ssh_host_ed25519_key.pub)"; then
        log "pinning this host's own SSH key for $KNOWN_NAME..."
        awk -v n="$KNOWN_NAME" '{print n, $1, $2}' /etc/ssh/ssh_host_ed25519_key.pub > "$KNOWN"
    fi
fi
if [ -e "$KNOWN" ]; then chown root:"$RUN_GROUP" "$KNOWN"; chmod 640 "$KNOWN"; fi

# ---- 2b. TLS certificate (the LMS pins it by fingerprint) -------------------
TLS_ENV=""
if [ "$PLAIN" = 0 ]; then
    if [ ! -f /opt/lms-kvm/etc/tls.crt ]; then
        log "generating the broker's TLS certificate..."
        openssl req -x509 -newkey rsa:2048 -nodes -days 3650 \
            -keyout /opt/lms-kvm/etc/tls.key -out /opt/lms-kvm/etc/tls.crt \
            -subj "/CN=lms-pve-broker" >/dev/null 2>&1
    fi
    chown root:"$RUN_GROUP" /opt/lms-kvm/etc/tls.key /opt/lms-kvm/etc/tls.crt
    chmod 640 /opt/lms-kvm/etc/tls.key
    TLS_ENV="BROKER_TLS_CERT=/opt/lms-kvm/etc/tls.crt
BROKER_TLS_KEY=/opt/lms-kvm/etc/tls.key"
fi

# ---- 3. environment (identity + local paths only; no Proxmox secrets) -------
# Keep the console password across re-runs.
STUDENT_PW="$(sed -n 's/^STUDENT_PASSWORD=//p' /etc/lms-pve-broker.env 2>/dev/null | head -1 || true)"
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
# While this file exists, the jump host must present a key listed in it.
PVE_KNOWN_HOSTS=$KNOWN
$PVE_KEY_ENV
# Console password given to the student account of every seeded VM. Enter the
# same value in the LMS (Admin -> Live Labs -> VM console login).
STUDENT_PASSWORD=$STUDENT_PW
EOF
chmod 600 "$ENVF"

# ---- 4. systemd service -----------------------------------------------------
# Settings are read by systemd as root; the broker itself never opens the file.
UNITF=/etc/systemd/system/lms-pve-broker.service
cat > "$UNITF" <<EOF
[Unit]
Description=LMS Proxmox lab and exam broker
After=network-online.target
Wants=network-online.target
# The listen address may not exist yet at boot: keep trying.
StartLimitIntervalSec=0

[Service]
EnvironmentFile=/etc/lms-pve-broker.env
ExecStart=/usr/bin/python3 /opt/lms-kvm/bin/pve-broker.py
Restart=on-failure
RestartSec=3
User=$RUN_USER
Group=$RUN_GROUP
StateDirectory=lms-pve-broker
StateDirectoryMode=0700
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
EOF
if [ "$AS_ROOT" = 0 ]; then
    cat >> "$UNITF" <<'EOF'
ProtectHome=yes
CapabilityBoundingSet=
AmbientCapabilities=
EOF
fi
cat >> "$UNITF" <<'EOF'

[Install]
WantedBy=multi-user.target
EOF
# A root-run install leaves its cache owned by root; hand it over.
if [ -d "$STATE" ]; then chown -R "$RUN_USER":"$RUN_GROUP" "$STATE"; fi
systemctl daemon-reload
systemctl enable lms-pve-broker.service
systemctl restart lms-pve-broker.service
sleep 2

log "DONE."
echo
SCHEME=https; [ "$PLAIN" = 1 ] && SCHEME=http
echo "  Broker listening on ${BIND}:${PORT} (${SCHEME}), callers allowed: ${ALLOW_FROM}, running as ${RUN_USER}."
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
if [ -f /opt/lms-kvm/etc/grader_key.pub ]; then
    sed 's/^/      /' /opt/lms-kvm/etc/grader_key.pub
else
    echo "      (print it with: ssh-keygen -y -f /opt/lms-kvm/etc/grader_key)"
fi
echo "      ---->8----"
echo "   3. Console password for seeded VMs: ${STUDENT_PW}"
echo "      Enter it in the LMS under Admin -> Live Labs -> VM console login."
echo "   4. Seed the VM pool on this Proxmox with labs/kvm/proxmox/seed-pool-vm.sh,"
echo "      and register the VMIDs (exam_vm_pool.pve_node_id = this server's id)."
N=5
if [ "$AS_ROOT" = 0 ]; then
    echo "   $N. Let the broker log in to the Proxmox host: add ONE of these lines to"
    echo "      /root/.ssh/authorized_keys on ${JUMP_HOST}."
    echo "      Grading only (the key can do nothing but reach the exam VMs; seed pools by hand as root):"
    echo "        restrict,port-forwarding,command=\"/bin/false\" $(cat /opt/lms-kvm/etc/pve_ssh_key.pub)"
    echo "      Grading and seeding from the LMS (the key is then a root login on that host):"
    echo "        $(cat /opt/lms-kvm/etc/pve_ssh_key.pub)"
    N=6
fi
if [ -s "$KNOWN" ]; then
    echo "   $N. The jump host's SSH key is pinned in $KNOWN:"
    ssh-keygen -lf "$KNOWN" 2>/dev/null | sed 's/^/        /'
else
    echo "   $N. The jump host's SSH key is NOT pinned yet."
    if [ "$AS_ROOT" = 1 ]; then
        echo "      Until it is, seeding and grading trust the key root already knows for that host,"
        echo "      and the broker logs a warning each time. Record it:"
    else
        echo "      Grading and seeding do not work until it is recorded:"
    fi
    echo "        ssh-keyscan -t ed25519 -p ${JUMP_PORT} ${JUMP_HOST} > $KNOWN && chown root:${RUN_GROUP} $KNOWN && chmod 640 $KNOWN"
    echo "      then compare 'ssh-keygen -lf $KNOWN' with 'ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub'"
    echo "      run on ${JUMP_HOST} itself. No restart is needed."
fi
