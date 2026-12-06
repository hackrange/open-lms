#!/usr/bin/env bash
# =============================================================================
# deploy_broker.sh - turn a fresh Ubuntu machine into an LMS live-lab node.
# Prints the block to paste into the LMS at Admin -> Integrations -> Live Labs.
#
# Run from inside the copied labs/ directory, as root:
#   sudo ./deploy_broker.sh
#
# Idempotent: safe to re-run.  Author: Tim Rice
# =============================================================================
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
cd "$HERE"

log()  { printf '\n\033[1;32m[deploy]\033[0m %s\n' "$*"; }
die()  { printf '\n\033[1;31m[deploy] ERROR:\033[0m %s\n' "$*" >&2; exit 1; }
[ "$(id -u)" -eq 0 ] || die "Please run as root (sudo ./deploy_broker.sh)."

# ---------------------------------------------------------------- 1. Docker ---
if ! command -v docker >/dev/null 2>&1; then
    log "Installing Docker Engine + Compose..."
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -qq
    apt-get install -y -qq ca-certificates curl gnupg openssl
    install -m 0755 -d /etc/apt/keyrings
    curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
    # Trust the signing key only if it has Docker's published fingerprint.
    DOCKER_KEY_FPR="${DOCKER_KEY_FPR:-9DC858229FC7DD38854AE2D88D81803C0EBFCD88}"
    if ! gpg --show-keys --with-colons /etc/apt/keyrings/docker.asc 2>/dev/null | awk -F: '$1 == "fpr" {print $10}' | grep -qx "${DOCKER_KEY_FPR}"; then
        rm -f /etc/apt/keyrings/docker.asc
        echo "ERROR: the Docker signing key that was downloaded does not have the expected fingerprint. Nothing was installed." >&2
        exit 1
    fi
    chmod a+r /etc/apt/keyrings/docker.asc
    . /etc/os-release
    echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu ${VERSION_CODENAME} stable" \
        > /etc/apt/sources.list.d/docker.list
    apt-get update -qq
    apt-get install -y -qq docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
    systemctl enable --now docker
else
    command -v openssl >/dev/null 2>&1 || { apt-get update -qq && apt-get install -y -qq openssl curl; }
fi
log "Docker ready: $(docker --version)"

# ------------------------------------------------ 1b. Docker address space ---
# Move Docker off its default 172.17-172.31 range, which can overlap a site's
# practice networks: docker0 on 10.100.0.1/24, one /24 per network from
# 10.100.128.0/17.  10.100.200.0/24 stays free for pve-net.
DAEMON_JSON=/etc/docker/daemon.json
NEED_DOCKER_RESTART=0
if [ ! -f "$DAEMON_JSON" ]; then
    log "Pinning Docker's address space to 10.100.0.0/16..."
    cat > "$DAEMON_JSON" <<'DAEMON'
{
  "bip": "10.100.0.1/24",
  "default-address-pools": [
    { "base": "10.100.128.0/17", "size": 24 }
  ]
}
DAEMON
    NEED_DOCKER_RESTART=1
elif ! grep -q '10\.100\.' "$DAEMON_JSON"; then
    # Never overwrite a daemon.json somebody else wrote.
    log "NOTE: $DAEMON_JSON exists but does not pin 10.100.0.0/16."
    log "      Leaving it untouched. Merge these keys in by hand, then re-run:"
    log '        "bip": "10.100.0.1/24",'
    log '        "default-address-pools": [{ "base": "10.100.128.0/17", "size": 24 }]'
fi

if [ "$NEED_DOCKER_RESTART" = 1 ]; then
    # A restart does not renumber existing networks, so remove them first;
    # steps 3 and 7 recreate them in the new pool.
    if [ -f docker-compose.labs.yml ] && [ -n "$(docker ps -aq 2>/dev/null)" ]; then
        log "Removing the existing stack so its networks are renumbered..."
        docker compose -f docker-compose.labs.yml -f docker-compose.remote.yml down 2>/dev/null || true
    fi
    for n in guac-net lab-egress lab-net sockproxy-net lab-aptnet \
             $(docker network ls --filter name=anslab- -q 2>/dev/null); do
        docker network rm "$n" >/dev/null 2>&1 || true
    done
    log "Restarting Docker onto the new address space..."
    systemctl restart docker
    for i in $(seq 1 30); do docker info >/dev/null 2>&1 && break; sleep 1; done
fi
log "docker0: $(ip -4 -o addr show docker0 2>/dev/null | awk '{print $4}' || echo 'not up yet')"

# --------------------------------------------------------------- 2. Secrets ---
if [ ! -f .env ]; then
    log "Generating secrets (.env)..."
    cat > .env <<EOF
JSON_SECRET_KEY=$(openssl rand -hex 16)
GUAC_DB_PASSWORD=$(openssl rand -hex 16)
BROKER_SECRET=$(openssl rand -hex 24)
GUAC_ADMIN_PASSWORD=$(openssl rand -hex 12)
EOF
    chmod 600 .env
fi
# Publish on one address only, or the ports also answer on the lab networks' gateways.
if ! grep -q '^NODE_BIND_ADDR=' .env; then
    echo "NODE_BIND_ADDR=$(hostname -I | awk '{print $1}')" >> .env
fi
set -a; . ./.env; set +a

# -------------------------------------------------------------- 3. Networks ---
log "Creating networks..."
for n in guac-net lab-egress; do
    docker network inspect "$n" >/dev/null 2>&1 || docker network create "$n" >/dev/null
done
for n in lab-net sockproxy-net lab-aptnet; do
    docker network inspect "$n" >/dev/null 2>&1 || docker network create --internal "$n" >/dev/null
done

# ------------------------------------------ 3b. Seed the gateway rule config ---
# Seed the Kali rule so apt works before the LMS's first rule sync.
mkdir -p aptproxy/lab.d
if [ ! -f aptproxy/lab.d/rules.conf ]; then
    log "Seeding default gateway rules (Kali package mirrors on port 3128)..."
    cat > aptproxy/lab.d/rules.conf <<'RULES'
# Default lab internet-access rules (seeded by deploy_broker.sh).
# The LMS overwrites this on its first rule sync.
http_port 3128 name=kali-mirrors
acl port_kali-mirrors myportname kali-mirrors
acl dom_kali-mirrors dstdomain .kali.org .kali.download .debian.org
http_access allow port_kali-mirrors dom_kali-mirrors
RULES
fi

# ------------------------------------------- 3c. Host firewall allow-list ------
# Only on a node that also runs the LMS and the Proxmox exam broker; a pure
# lab node has no /etc/host-firewall and skips this.
FW_ALLOW=/etc/host-firewall/allow_all.txt
if [ -f "$FW_ALLOW" ]; then
    if ! grep -q '^10\.100\.200\.0/24' "$FW_ALLOW"; then
        log "Allow-listing the LMS pve-net (10.100.200.0/24) on the host firewall..."
        cat >> "$FW_ALLOW" <<'FWRULE'

# --- LMS container -> host Proxmox exam broker (port 9440). Pinned subnet of
# --- the compose "pve-net" network, which only the LMS joins.
10.100.200.0/24
FWRULE
    fi
    [ -x /etc/host-firewall/fw-apply.sh ] && /etc/host-firewall/fw-apply.sh --force >/dev/null 2>&1 || true
fi

# ------------------------------------------------------ 4. TLS cert for guac ---
if [ ! -f guac-tls/certs/tls.crt ]; then
    log "Generating self-signed TLS cert for the Guacamole front..."
    mkdir -p guac-tls/certs
    openssl req -x509 -newkey rsa:2048 -nodes -days 3650 \
        -keyout guac-tls/certs/tls.key -out guac-tls/certs/tls.crt \
        -subj "/CN=lms-lab-node" >/dev/null 2>&1
fi

# ----------------------------------------------------------- 5. Lab images ----
log "Building lab images (this can take several minutes on first run)..."
docker build -t kali-lab-ssh:latest images/kali-lab-ssh >/dev/null
docker build -t kali-lab-gui:latest images/kali-lab-gui >/dev/null

# ------------------------------------------------- 6. Guacamole DB schema ------
if [ ! -f guacamole/initdb/001-initdb.sql ]; then
    log "Generating the Guacamole database schema..."
    mkdir -p guacamole/initdb
    docker run --rm guacamole/guacamole:latest /opt/guacamole/bin/initdb.sh --postgresql \
        > guacamole/initdb/001-initdb.sql
fi
# readable by the postgres container user
chmod -R a+rX guacamole/initdb

# ------------------------------------------------------- 7. Bring it up --------
log "Starting the lab node stack..."
docker compose -f docker-compose.labs.yml -f docker-compose.remote.yml --env-file .env up -d --build

log "Waiting for Guacamole to come online..."
for i in $(seq 1 40); do
    code=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8082/ 2>/dev/null || echo 000)
    [ "$code" = "200" ] && break
    sleep 3
done

# ------------------------------------------- 8. Rotate the Guacamole admin -----
# Not best effort: stop unless guacadmin/guacadmin is shown to be refused.
default_guac_token() {
    curl -s --data-urlencode "username=guacadmin" --data-urlencode "password=guacadmin" \
        http://127.0.0.1:8082/api/tokens 2>/dev/null | grep -o '"authToken":"[^"]*"' | cut -d'"' -f4 || true
}
if [ "${code:-000}" != "200" ]; then
    echo "ERROR: the Guacamole gateway did not come up, so the default administrator login could not be checked or changed." >&2
    echo "       Fix the gateway (docker compose logs guacamole) and run this installer again." >&2
    exit 1
fi
TOKEN="$(default_guac_token)"
if [ -n "${TOKEN:-}" ]; then
    curl -s -o /dev/null -X PUT -H "Content-Type: application/json" \
        -d "{\"oldPassword\":\"guacadmin\",\"newPassword\":\"${GUAC_ADMIN_PASSWORD}\"}" \
        "http://127.0.0.1:8082/api/session/data/postgresql/users/guacadmin/password?token=${TOKEN}" || true
    if [ -n "$(default_guac_token)" ]; then
        echo "ERROR: the Guacamole administrator still accepts the default password guacadmin/guacadmin." >&2
        echo "       Change it by hand in the gateway (Settings, Users, guacadmin) and run this installer again." >&2
        exit 1
    fi
    log "Guacamole admin password rotated."
else
    log "Guacamole default administrator login is not accepted (already changed)."
fi

# ------------------------------------------------------ 9. Node firewall -------
# ufw cannot close ports Docker publishes.  lab-node-guard.sh limits them to
# the LMS address: pass LMS_HOST_IP=... or answer the prompt.
GUARD_CONF=/etc/lms-lab-guard.conf
GUARD_ON=0
if [ ! -f "$GUARD_CONF" ]; then
    LMS_IP="${LMS_HOST_IP:-}"
    if [ -z "$LMS_IP" ] && [ -t 0 ]; then
        read -rp "Address the LMS connects from (limits ports 8443 and 9443 to it): " LMS_IP
    fi
    if [[ "$LMS_IP" =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}(/[0-9]{1,2})?$ ]]; then
        printf '# Addresses allowed to reach this lab node'"'"'s published ports (the LMS host).\nLMS_ADDRS="%s"\n' "$LMS_IP" > "$GUARD_CONF"
        chmod 644 "$GUARD_CONF"
    fi
fi
# Fail closed: no guard, no install.  LAB_NODE_GUARD=off skips it for a node
# behind a firewall you manage yourself.
if [ ! -f "$GUARD_CONF" ] && [ "${LAB_NODE_GUARD:-on}" != "off" ]; then
    echo "ERROR: the node firewall needs the address the LMS connects from." >&2
    echo "       Run again with LMS_HOST_IP=<address>, or with LAB_NODE_GUARD=off to manage the firewall yourself." >&2
    exit 1
fi
if [ -f "$GUARD_CONF" ]; then
    # The guard's bridge filter needs the nft command.
    command -v nft >/dev/null 2>&1 || { apt-get update -qq && apt-get install -y -qq nftables; } || true
    install -m 755 scripts/lab-node-guard.sh /usr/local/sbin/lab-node-guard.sh
    install -m 644 scripts/lab-node-guard.service scripts/lab-node-guard.timer /etc/systemd/system/
    systemctl daemon-reload
    grep -q '^LAB_DIR=' "$GUARD_CONF" || printf 'LAB_DIR="%s"\n' "$HERE" >> "$GUARD_CONF"
    if /usr/local/sbin/lab-node-guard.sh; then
        systemctl enable --now lab-node-guard.timer lab-node-guard.service >/dev/null 2>&1 || true
        GUARD_ON=1
        # lab-privnet is NATed: create it only once the guard runs, then
        # reapply the guard at once, or it would be open internet.
        if ! docker network inspect lab-privnet >/dev/null 2>&1; then
            docker network create lab-privnet >/dev/null
            /usr/local/sbin/lab-node-guard.sh >/dev/null
        fi
    fi
fi

# ---------------------------------------------------- 10. Connection block -----
IP="${NODE_BIND_ADDR:-$(hostname -I | awk '{print $1}')}"
# The LMS pins this node's self-signed certificate by its SHA-256 fingerprint.
TLS_FP="$(openssl x509 -in guac-tls/certs/tls.crt -noout -fingerprint -sha256 | cut -d= -f2)"
cat <<EOF

============================================================
  LAB NODE READY on $(hostname)  ($IP)

  Register it in the LMS:
    Admin -> Integrations -> Live Labs -> Add or update a node
  ----------------------------------------------------------
    Name:               $(hostname)
    Mode:               Remote
    Broker URL:         https://$IP:9443
    Broker shared secret: $BROKER_SECRET
    Guacamole URL:      https://$IP:8443
    Guacamole API URL:  https://$IP:8443
    Node certificate fingerprint (SHA-256):
                        $TLS_FP
    Guacamole JSON secret: $JSON_SECRET_KEY
    Capacity:           10
  ----------------------------------------------------------
    Guacamole admin console: https://$IP:8443   (guacadmin / $GUAC_ADMIN_PASSWORD)

  The Guacamole admin console is also on http://127.0.0.1:8082 on this node.
============================================================
EOF

if [ "$GUARD_ON" = 1 ]; then
    log "Node firewall is on: ports 8443 and 9443 answer only to the address(es) in $GUARD_CONF."
else
    printf '\n\033[1;31m[deploy] WARNING:\033[0m ports 8443 and 9443 are open to every host that can reach this node.\n' >&2
    echo "  Put the LMS address in $GUARD_CONF as  LMS_ADDRS=\"<LMS_HOST_IP>\"  and run this script again." >&2
    echo "  A ufw rule is not enough: Docker publishes ports ahead of ufw." >&2
fi
