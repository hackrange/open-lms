#!/usr/bin/env bash
# =============================================================================
# LMS Platform - one-shot installer for Ubuntu 22.04 LTS and later
#
# Author: Tim Rice
#
# Usage:
#   curl -fsSL https://raw.githubusercontent.com/hackrange/open-lms/main/install.sh | sudo bash
#
# Options go after "bash -s --" (see --help for the full list):
#   curl -fsSL https://raw.githubusercontent.com/hackrange/open-lms/main/install.sh \
#     | sudo bash -s -- --tls --domain lms.example.com --email you@example.com
#
#   - Fresh server: installs Docker and the LMS, optionally nginx with TLS.
#   - Already installed: upgrades in place; data and settings are kept.
#   - --re-install: deletes the instance and ALL of its data, then installs
#     fresh. Asks for confirmation.
#   - --commit <sha>: build only this exact commit.
#
# To check this script before running it, see install.sh.sha256.
#
# The { } wrapper makes "curl | bash" read the whole file before running any.
# =============================================================================
{
set -euo pipefail

# --------------------------------------------------------------------- config
REPO_URL="${LMS_REPO_URL:-https://github.com/hackrange/open-lms.git}"
INSTALL_DIR="${LMS_DIR:-/data/docker/lms}"
DEFAULT_VERSION="main"
DEFAULT_PORT="8080"
SERVICE_NAME="lms"
CONTAINER_NAME="lms"
INTERNAL_PORT="8080"
NGINX_SITE="lms"
LAB_NETWORK="guac-net"
MIN_UBUNTU="22.04"
MIN_FREE_KB=10000000          # the image build needs room: 10 GB
# Oldest Compose that knows the "!override" tag used in the override file.
MIN_COMPOSE="2.24.4"
# Docker's package signing key fingerprint, from
# https://docs.docker.com/engine/install/ubuntu/. A mismatch is refused.
DOCKER_KEY_FPR="9DC858229FC7DD38854AE2D88D81803C0EBFCD88"
# Optional: a different ACME directory (a private CA or a test server).
ACME_SERVER="${LMS_ACME_SERVER:-}"

# Root-only: holds package and build output.
LOG_FILE="/var/log/lms-setup-$(date +%Y%m%d-%H%M%S).log"

LMS_VERSION="${DEFAULT_VERSION}"
HOST_PORT="${DEFAULT_PORT}"
PUBLISH_IP="127.0.0.1"
EXPOSE="host"          # host | network
TRUSTED_PROXIES="${LMS_TRUSTED_PROXIES:-}"   # proxies whose X-Forwarded-For is believed
USE_NGINX=false
USE_TLS=false
TLS_STAGING=false
DOMAIN=""
TLS_EMAIL=""
ASSUME_YES=false
OPTS_GIVEN=false       # a deployment setting (port, domain, TLS...) was given
VERSION_GIVEN=false
KEEP_OVERRIDE=false
SOURCE_LOCAL=false
OLD_COMMIT=""
NEW_COMMIT=""
NEW_COMMIT_FULL=""
MODE="install"         # install | upgrade | reinstall
WANT_REINSTALL=false
PIN_COMMIT="${LMS_COMMIT:-}"
OS_ID=""
OS_VERSION_ID=""
OS_CODENAME=""

# ---------------------------------------------------------------- output utils
c_reset=$'\033[0m'; c_red=$'\033[31m'; c_grn=$'\033[32m'; c_ylw=$'\033[33m'; c_cyn=$'\033[36m'
log()    { echo "${c_cyn}[lms]${c_reset} $*" | tee -a "$LOG_FILE"; }
info()   { echo "      $*" | tee -a "$LOG_FILE"; }
warn()   { echo "${c_ylw}[warn]${c_reset} $*" | tee -a "$LOG_FILE"; }
success(){ echo "${c_grn}$*${c_reset}" | tee -a "$LOG_FILE"; }
fail()   { echo "${c_red}[error]${c_reset} $*" | tee -a "$LOG_FILE" >&2; exit 1; }
header() { echo | tee -a "$LOG_FILE"; echo "${c_cyn}== $* ==${c_reset}" | tee -a "$LOG_FILE"; }

usage() {
    cat <<USAGE
LMS Platform installer (Ubuntu ${MIN_UBUNTU} LTS or later)

Usage: curl -fsSL <url>/install.sh | sudo bash -s -- [options]
       sudo bash install.sh [options]

On a server that already runs the LMS this UPGRADES it in place and keeps all
data and settings. Use --re-install to wipe it and start over.

  -v, --version <ref>   Git branch or tag to deploy (default: ${DEFAULT_VERSION};
                        an upgrade stays on the version already installed)
      --commit <sha>    Refuse to build anything but this exact git commit
  -p, --port <port>     Host port the app is published on (default: ${DEFAULT_PORT})
  -e, --expose <mode>   host (127.0.0.1, default) or network (all interfaces)
      --trusted-proxies <list>
                        with --expose network: the load balancer or proxy
                        addresses (or CIDR ranges, comma separated) allowed to
                        state the visitor's address. Without it none is.
      --nginx           Install an nginx reverse proxy in front
      --no-nginx        Do not install nginx (default)
  -d, --domain <fqdn>   Public host name for nginx / TLS, e.g. lms.example.com
      --tls             Obtain a Let's Encrypt certificate (implies --nginx)
      --email <addr>    Contact email for Let's Encrypt (expiry notices)
      --staging         Use the Let's Encrypt staging CA (test certificates that
                        browsers do not trust; avoids the production rate limits)
      --upgrade         Upgrade an existing install (the default when one is found)
      --re-install      DELETE the existing install and ALL of its data (users,
                        courses, uploaded media, database, settings), then
                        install fresh. Asks for confirmation.
  -y, --yes             Non-interactive; never prompt (also confirms --re-install)
  -h, --help            Show this help

Environment:
  LMS_REPO_URL     Git URL to clone from (default: the public repository)
  LMS_DIR          Install directory (default: /data/docker/lms)
  LMS_ACME_SERVER  ACME directory URL of a different certificate authority
  LMS_COMMIT       Same as --commit

If you run this script from inside a copy of the source (a downloaded archive or
an existing clone), that copy is used and nothing is cloned.
USAGE
}

need_arg() { [ -n "${2:-}" ] || fail "Option $1 requires a value."; }

parse_args() {
    while [ $# -gt 0 ]; do
        case "$1" in
            -v|--version) need_arg "$1" "${2:-}"; LMS_VERSION="$2"; VERSION_GIVEN=true; shift 2;;
            --commit)     need_arg "$1" "${2:-}"; PIN_COMMIT="$2"; shift 2;;
            --upgrade)    shift;;
            --re-install|--reinstall) WANT_REINSTALL=true; shift;;
            -p|--port)    need_arg "$1" "${2:-}"; HOST_PORT="$2"; OPTS_GIVEN=true; shift 2;;
            -e|--expose)  need_arg "$1" "${2:-}"; EXPOSE="$2"; OPTS_GIVEN=true; shift 2;;
            --trusted-proxies) need_arg "$1" "${2:-}"; TRUSTED_PROXIES="$2"; OPTS_GIVEN=true; shift 2;;
            --nginx)      USE_NGINX=true; OPTS_GIVEN=true; shift;;
            --no-nginx)   USE_NGINX=false; OPTS_GIVEN=true; shift;;
            -d|--domain)  need_arg "$1" "${2:-}"; DOMAIN="$2"; OPTS_GIVEN=true; shift 2;;
            --tls)        USE_TLS=true; USE_NGINX=true; OPTS_GIVEN=true; shift;;
            --email)      need_arg "$1" "${2:-}"; TLS_EMAIL="$2"; OPTS_GIVEN=true; shift 2;;
            --staging)    TLS_STAGING=true; OPTS_GIVEN=true; shift;;
            -y|--yes)     ASSUME_YES=true; shift;;
            -h|--help)    usage; exit 0;;
            *) usage; fail "Unknown option: $1";;
        esac
    done
}

# /dev/tty exists even with no terminal attached, so open it to test.
have_tty() { [ "$ASSUME_YES" = false ] && { : </dev/tty; } 2>/dev/null; }
ask()      { local p="$1" d="$2" a; read -r -p "$p [$d]: " a </dev/tty || true; echo "${a:-$d}"; }
ask_yn()   { local p="$1" d="$2" a; read -r -p "$p ($d): " a </dev/tty || true; a="${a:-$d}"; [[ "$a" =~ ^[Yy] ]]; }

# ver_ge A B: true when version A is the same as or newer than version B.
ver_ge()   { [ "$(printf '%s\n%s\n' "$2" "$1" | sort -V | head -n1)" = "$2" ]; }

# True when something already listens on TCP port $1.
port_busy() {
    local l; l="$(ss -H -ltn 2>/dev/null | awk '{print $4}' || true)"
    grep -qE "[:.]$1\$" <<<"$l"
}

preflight() {
    header "Preflight checks"
    [ "$(id -u)" -eq 0 ] || fail "Please run as root (put sudo in front of the command)."
    [ -r /etc/os-release ] || fail "Cannot read /etc/os-release."
    # Subshells, so os-release cannot overwrite this script's variables.
    OS_ID="$( . /etc/os-release; echo "${ID:-}" )"
    OS_VERSION_ID="$( . /etc/os-release; echo "${VERSION_ID:-}" )"
    OS_CODENAME="$( . /etc/os-release; echo "${VERSION_CODENAME:-}" )"

    [ "$OS_ID" = "ubuntu" ] || fail "This installer supports Ubuntu ${MIN_UBUNTU} LTS or later. Detected: ${OS_ID:-unknown}."
    [[ "$OS_VERSION_ID" =~ ^[0-9]+\.[0-9]+$ ]] || fail "Cannot read the Ubuntu version (${OS_VERSION_ID:-empty})."
    ver_ge "$OS_VERSION_ID" "$MIN_UBUNTU" \
        || fail "Ubuntu ${OS_VERSION_ID} is too old. Ubuntu ${MIN_UBUNTU} LTS or later is required."
    case "$OS_VERSION_ID" in
        22.04|24.04|26.04) info "Ubuntu ${OS_VERSION_ID} LTS detected.";;
        *) warn "Ubuntu ${OS_VERSION_ID} is not a tested LTS release; continuing.";;
    esac

    case "$(uname -m)" in
        x86_64|aarch64) :;;
        *) warn "Untested CPU architecture: $(uname -m).";;
    esac

    command -v systemctl >/dev/null 2>&1 || fail "systemd is required (systemctl was not found)."

    local avail_kb; avail_kb="$(df --output=avail / | tail -1 | tr -d ' ')"
    [ "${avail_kb:-0}" -ge "$MIN_FREE_KB" ] || fail "At least 10 GB of free disk space is required on /."
    local mem_kb; mem_kb="$(awk '/^MemTotal:/ {print $2}' /proc/meminfo 2>/dev/null || echo 0)"
    [ "${mem_kb:-0}" -ge 1800000 ] || warn "Less than 2 GB of memory. 4 GB or more is recommended."
    log "Preflight OK."
}

# Waits for the apt lock; a fresh server is often still updating itself.
apt_quiet() {
    DEBIAN_FRONTEND=noninteractive apt-get -qq -o DPkg::Lock::Timeout=600 "$@" </dev/null >>"$LOG_FILE" 2>&1
}

install_base() {
    header "Step 1/6: base packages"
    apt_quiet update || fail "apt-get update failed. Check this server's internet access. See $LOG_FILE."
    apt_quiet install -y ca-certificates curl gnupg git iproute2 openssl \
        || fail "Could not install the base packages. See $LOG_FILE."
    log "Base packages installed."
}

configure() {
    # An upgrade with no deployment options keeps the settings already there.
    if [ "$MODE" = upgrade ] && [ "$OPTS_GIVEN" = false ]; then
        KEEP_OVERRIDE=true
        local bind p
        bind="$(docker port "$CONTAINER_NAME" "${INTERNAL_PORT}/tcp" 2>/dev/null | head -n1 || true)"
        p="${bind##*:}"
        [[ "$p" =~ ^[0-9]+$ ]] && HOST_PORT="$p"
        case "$bind" in 127.*|"") :;; *) EXPOSE="network";; esac
        log "Keeping the current settings (port ${HOST_PORT})."
        return 0
    fi
    if [ "$MODE" = upgrade ]; then
        log "Applying the options given on the command line as the new settings."
    fi

    if have_tty && [ "$OPTS_GIVEN" = false ]; then
        header "Configuration"
        info "Press Enter to accept the answer shown in [brackets]."
        [ "$VERSION_GIVEN" = true ] || LMS_VERSION="$(ask 'Version (git branch or tag)' "$LMS_VERSION")"
        HOST_PORT="$(ask 'Host port for the app' "$HOST_PORT")"
        if ask_yn 'Set up an nginx reverse proxy in front? Needed for HTTPS' 'y/N'; then
            USE_NGINX=true
            DOMAIN="$(ask 'Public host name, e.g. lms.example.com (blank for none)' "$DOMAIN")"
            if [ -n "$DOMAIN" ] && ask_yn 'Obtain a free Let'\''s Encrypt certificate (HTTPS)?' 'y/N'; then
                USE_TLS=true
                TLS_EMAIL="$(ask 'Your email address, for certificate expiry notices' "$TLS_EMAIL")"
            fi
        elif ask_yn 'Make the app reachable from other machines on the network?' 'y/N'; then
            EXPOSE="network"
        fi
    fi

    [[ "$HOST_PORT" =~ ^[0-9]+$ ]] && [ "$HOST_PORT" -ge 1 ] && [ "$HOST_PORT" -le 65535 ] \
        || fail "Invalid port: $HOST_PORT"
    [[ "$LMS_VERSION" =~ ^[A-Za-z0-9._/-]+$ ]] || fail "Invalid version: $LMS_VERSION"
    case "$EXPOSE" in
        host)    PUBLISH_IP="127.0.0.1";;
        network) PUBLISH_IP="0.0.0.0";;
        *) fail "--expose must be 'host' or 'network'.";;
    esac
    # nginx fronts the app, so the app itself stays on loopback.
    [ "$USE_NGINX" = true ] && PUBLISH_IP="127.0.0.1"

    # Published to the network, no X-Forwarded-For is believed unless the
    # operator names the proxies.
    [[ "$TRUSTED_PROXIES" =~ ^[0-9A-Fa-f.:/,\ ]*$ ]] || fail "--trusted-proxies must be addresses or CIDR ranges separated by commas."
    if [ "$PUBLISH_IP" != "127.0.0.1" ] && [ -z "$TRUSTED_PROXIES" ]; then
        TRUSTED_PROXIES="127.0.0.1"
        warn "The app is published to the network and no --trusted-proxies were given: forwarded visitor addresses will not be believed. If a load balancer fronts the LMS, run again with --trusted-proxies <its address>." 2>/dev/null || true
    fi

    if [ -n "$DOMAIN" ]; then
        DOMAIN="$(echo "$DOMAIN" | tr '[:upper:]' '[:lower:]')"
        [[ "$DOMAIN" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] \
            || fail "Not a valid host name: $DOMAIN (use a name like lms.example.com, with no http:// and no path)."
    fi
    if [ "$USE_TLS" = true ]; then
        [ -n "$DOMAIN" ] || fail "--tls requires --domain."
        [ -n "$TLS_EMAIL" ] || fail "--tls requires --email."
        [[ "$TLS_EMAIL" =~ ^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$ ]] || fail "Not a valid email address: $TLS_EMAIL"
    fi
    if [ "$EXPOSE" = "network" ] && [ "$USE_NGINX" = false ]; then
        warn "The app will answer plain HTTP on every network interface. Put a TLS proxy"
        warn "in front before real users sign in, or re-run with --tls."
    fi
}

docker_ready() {
    command -v docker >/dev/null 2>&1 && docker info >/dev/null 2>&1
}

compose_ready() {
    local v
    v="$(docker compose version --short 2>/dev/null | sed 's/^v//')" || return 1
    [ -n "$v" ] && ver_ge "$v" "$MIN_COMPOSE"
}

add_docker_repo() {
    install -m 0755 -d /etc/apt/keyrings
    local keytmp; keytmp="$(mktemp)"
    curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o "$keytmp" \
        || { rm -f "$keytmp"; fail "Could not download Docker's signing key. Check this server's internet access."; }
    # Trust the key only when it is the one Docker publishes.
    local fprs; fprs="$(gpg --show-keys --with-colons "$keytmp" 2>/dev/null | awk -F: '$1=="fpr"{print $10}' || true)"
    if ! grep -qx "$DOCKER_KEY_FPR" <<<"$fprs"; then
        rm -f "$keytmp"
        fail "Docker's signing key did not match the expected fingerprint (${DOCKER_KEY_FPR}). Nothing was installed. Try again later, or check your network for interference."
    fi
    rm -f /etc/apt/keyrings/docker.gpg
    gpg --dearmor -o /etc/apt/keyrings/docker.gpg < "$keytmp" || { rm -f "$keytmp"; fail "Could not store Docker's signing key."; }
    rm -f "$keytmp"
    chmod a+r /etc/apt/keyrings/docker.gpg
    info "Docker signing key fingerprint verified."
    # Fall back to an LTS repository when this release has none yet.
    local codename="" c
    for c in "$OS_CODENAME" noble jammy; do
        [ -n "$c" ] || continue
        if curl -fsSL "https://download.docker.com/linux/ubuntu/dists/${c}/Release" >/dev/null 2>&1; then
            codename="$c"; break
        fi
    done
    [ -n "$codename" ] || fail "Could not reach download.docker.com."
    echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.gpg] https://download.docker.com/linux/ubuntu ${codename} stable" \
        > /etc/apt/sources.list.d/docker.list
    apt_quiet update || fail "apt-get update failed after adding the Docker repository. See $LOG_FILE."
}

install_docker() {
    header "Step 2/6: Docker"
    if docker_ready && compose_ready && docker buildx version >/dev/null 2>&1; then
        log "Docker $(docker version --format '{{.Server.Version}}' 2>/dev/null) and Compose $(docker compose version --short 2>/dev/null) already present."
        return
    fi

    if docker_ready; then
        # Leave a working engine alone; add only the missing plugins.
        log "Docker is installed; adding the Compose and Buildx plugins."
        add_docker_repo
        apt_quiet install -y docker-compose-plugin docker-buildx-plugin \
            || fail "Could not install the Docker Compose plugin. See $LOG_FILE."
    else
        log "Installing Docker Engine from Docker's own repository."
        add_docker_repo
        # Remove distro packages that conflict with Docker's own.
        local pkg
        for pkg in docker.io docker-doc docker-compose docker-compose-v2 podman-docker containerd runc; do
            apt_quiet remove -y "$pkg" || true
        done
        apt_quiet install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin \
            || fail "Docker installation failed. See $LOG_FILE."
        systemctl enable --now docker >>"$LOG_FILE" 2>&1 || true
        local i
        for i in $(seq 1 30); do docker info >/dev/null 2>&1 && break; sleep 2; done
    fi

    docker_ready || fail "Docker is installed but not running. Try: systemctl status docker   (log: $LOG_FILE)"
    compose_ready || fail "Docker Compose ${MIN_COMPOSE} or newer is required. See $LOG_FILE."
    docker buildx version >/dev/null 2>&1 || fail "The Docker Buildx plugin is missing. See $LOG_FILE."
    log "Docker $(docker version --format '{{.Server.Version}}') with Compose $(docker compose version --short) is ready."
}

# The directory this script was started from, when it sits inside the source.
local_source_dir() {
    local self="${BASH_SOURCE[0]:-}"
    [ -n "$self" ] && [ -f "$self" ] || return 1
    local dir; dir="$(cd "$(dirname "$self")" && pwd)"
    [ -f "$dir/docker-compose.yml" ] && [ -f "$dir/Dockerfile" ] && [ -d "$dir/src/web" ] || return 1
    echo "$dir"
}

resolve_install_dir() {
    local here=""
    here="$(local_source_dir)" || here=""
    if [ -n "$here" ] && [ -z "${LMS_DIR:-}" ]; then
        INSTALL_DIR="$here"
        SOURCE_LOCAL=true
    fi
}

# Compose names volumes after the project, which is the directory name.
compose_project() {
    basename "$INSTALL_DIR" | tr '[:upper:]' '[:lower:]' | sed 's/[^a-z0-9_-]//g'
}

# Is the LMS already on this server? Sets MODE.
detect_mode() {
    local installed=false wd=""
    if command -v docker >/dev/null 2>&1 && docker info >/dev/null 2>&1; then
        if docker inspect "$CONTAINER_NAME" >/dev/null 2>&1; then
            wd="$(docker inspect -f '{{ index .Config.Labels "com.docker.compose.project.working_dir" }}' "$CONTAINER_NAME" 2>/dev/null || true)"
            if [ -n "$wd" ] && [ "$wd" != "$INSTALL_DIR" ]; then
                if [ -z "${LMS_DIR:-}" ] && [ "$SOURCE_LOCAL" = false ] && [ -f "$wd/docker-compose.yml" ]; then
                    INSTALL_DIR="$wd"      # upgrade it where it was installed
                else
                    fail "A container named '$CONTAINER_NAME' already runs from $wd, not from $INSTALL_DIR. Run the installer from $wd, or remove that container first."
                fi
            fi
            installed=true
        elif docker volume inspect "$(compose_project)_mariadb_data" >/dev/null 2>&1; then
            installed=true
        fi
    fi

    if [ "$installed" = true ]; then
        [ "$WANT_REINSTALL" = true ] && MODE="reinstall" || MODE="upgrade"
    else
        MODE="install"
        [ "$WANT_REINSTALL" = false ] || info "Nothing is installed yet, so --re-install is a normal install."
    fi
}

# Get a yes for anything that is not a plain first install.
confirm_mode() {
    case "$MODE" in
    upgrade)
        header "Existing install found: UPGRADE"
        info "The LMS is already installed in ${INSTALL_DIR}."
        info "This run will UPGRADE it in place:"
        info "  1. fetch the newest code and build a new image (the site stays up),"
        info "  2. back up the database to /persistent/backups inside the container,"
        info "  3. restart on the new image (about 15 seconds of downtime)."
        info "Users, courses, media, settings and certificates are kept."
        info "It will NOT be re-installed. To wipe it and start over, use --re-install."
        if have_tty; then
            ask_yn 'Upgrade now?' 'Y/n' || { info "Nothing was changed."; exit 0; }
        fi
        ;;
    reinstall)
        header "RE-INSTALL: this deletes the existing LMS"
        warn "You asked for --re-install. This will PERMANENTLY DELETE:"
        warn "  - every user account, group and role"
        warn "  - every course, lesson, quiz, grade, certificate and progress record"
        warn "  - every uploaded video, document and image in the media library"
        warn "  - all settings: branding, email, single sign-on, lab nodes, firewall rules"
        warn "  - the encryption key, so older backups of THIS instance can only be"
        warn "    restored if you saved that key somewhere else"
        warn "It then installs a brand-new, empty LMS with a new admin password."
        warn "A last database dump is saved under /root first. Uploaded media is NOT saved."
        warn "If you only want the newest version, stop here and run without --re-install."
        if have_tty; then
            local a=""
            read -r -p "Type DELETE (in capitals) to continue, anything else to stop: " a </dev/tty || true
            [ "$a" = "DELETE" ] || { info "Nothing was changed."; exit 0; }
        elif [ "$ASSUME_YES" = false ]; then
            fail "--re-install deletes all data and needs confirmation. Run it in a terminal, or add --yes if you are sure."
        fi
        ;;
    esac
}

# Returns non-zero when no dump could be taken.
backup_database() {
    [ "$(docker inspect --format='{{.State.Running}}' "$CONTAINER_NAME" 2>/dev/null || echo false)" = "true" ] || return 1
    docker exec "$CONTAINER_NAME" /usr/local/bin/lms-db-backup.sh >>"$LOG_FILE" 2>&1 || return 1
    docker exec "$CONTAINER_NAME" test -s /persistent/backups/latest.sql.gz
}

# --re-install: save one last dump on the host, then remove container and data.
wipe_existing() {
    header "Removing the existing install"
    local keep; keep="/root/lms-before-reinstall-$(date +%Y%m%d-%H%M%S).sql.gz"
    if backup_database && ( umask 077; docker cp "$CONTAINER_NAME:/persistent/backups/latest.sql.gz" "$keep" ) >>"$LOG_FILE" 2>&1; then
        chmod 600 "$keep"
        log "Last database dump saved to ${keep}."
    else
        warn "Could not take a last database dump (the container may not be running)."
        if have_tty; then
            ask_yn 'Delete everything anyway?' 'y/N' || { info "Nothing was changed."; exit 0; }
        fi
    fi
    if [ -f "$INSTALL_DIR/docker-compose.yml" ]; then
        ( cd "$INSTALL_DIR" && docker compose down -v --remove-orphans ) >>"$LOG_FILE" 2>&1 || true
    fi
    docker rm -f "$CONTAINER_NAME" >>"$LOG_FILE" 2>&1 || true
    local v
    for v in persistent mariadb_data; do
        docker volume rm "$(compose_project)_${v}" >>"$LOG_FILE" 2>&1 || true
    done
    docker volume inspect "$(compose_project)_mariadb_data" >/dev/null 2>&1 \
        && fail "Could not remove the old data volumes. See $LOG_FILE."
    rm -f "$INSTALL_DIR/docker-compose.override.yml"
    log "The old instance and its data are gone."
    MODE="install"
}

fetch_source() {
    header "Step 3/6: source"
    if [ -d "$INSTALL_DIR/.git" ]; then
        OLD_COMMIT="$(git -C "$INSTALL_DIR" rev-parse --short HEAD 2>/dev/null || true)"
        # An upgrade follows the version that is installed unless told otherwise.
        if [ "$VERSION_GIVEN" = false ]; then
            local cur; cur="$(git -C "$INSTALL_DIR" symbolic-ref -q --short HEAD 2>/dev/null || true)"
            if [ -n "$cur" ]; then
                LMS_VERSION="$cur"
            elif [ "$MODE" = upgrade ]; then
                LMS_VERSION=""
                warn "This install is pinned to a fixed tag or commit, so there is nothing newer to fetch. Pass --version <ref> to move to another version."
            fi
        fi
        log "Updating the source in $INSTALL_DIR."
        GIT_TERMINAL_PROMPT=0 git -C "$INSTALL_DIR" fetch --all --tags --quiet >>"$LOG_FILE" 2>&1 \
            || warn "Could not fetch updates; building what is already there."
        [ -z "$LMS_VERSION" ] || checkout_version
    elif [ "$SOURCE_LOCAL" = true ]; then
        log "Using the source in $INSTALL_DIR as it is (it is not a git checkout, so there is nothing to fetch)."
    else
        [ -z "$(ls -A "$INSTALL_DIR" 2>/dev/null)" ] \
            || fail "$INSTALL_DIR exists and is not an LMS checkout. Move it away or set LMS_DIR to another directory."
        mkdir -p "$(dirname "$INSTALL_DIR")"
        log "Cloning $REPO_URL into $INSTALL_DIR."
        GIT_TERMINAL_PROMPT=0 git clone --quiet "$REPO_URL" "$INSTALL_DIR" >>"$LOG_FILE" 2>&1 \
            || fail "Could not clone $REPO_URL. Check the address and this server's internet access. If the repository is private, set LMS_REPO_URL to an address that includes an access token, or copy the source to this server and run install.sh from inside it."
        checkout_version
    fi
    [ -f "$INSTALL_DIR/docker-compose.yml" ] || fail "The source in $INSTALL_DIR is missing docker-compose.yml."
    [ -f "$INSTALL_DIR/Dockerfile" ] || fail "The source in $INSTALL_DIR is missing the Dockerfile."
    verify_source
}

checkout_version() {
    git -C "$INSTALL_DIR" checkout --quiet "$LMS_VERSION" >>"$LOG_FILE" 2>&1 \
        || fail "Version '$LMS_VERSION' was not found, or local edits in $INSTALL_DIR are in the way (see: git -C $INSTALL_DIR status). Available versions: git -C $INSTALL_DIR branch -r; git -C $INSTALL_DIR tag"
    # On a branch, move to its newest commit. A tag stays where it is.
    if git -C "$INSTALL_DIR" symbolic-ref -q HEAD >/dev/null 2>&1; then
        GIT_TERMINAL_PROMPT=0 git -C "$INSTALL_DIR" pull --ff-only --quiet >>"$LOG_FILE" 2>&1 \
            || warn "Could not fast-forward '$LMS_VERSION' (local commits or edits?); building the commit that is checked out."
    fi
}

# A clean fsck plus an unmodified tree means the files are exactly the commit
# shown; --commit pins which one.
verify_source() {
    if [ ! -d "$INSTALL_DIR/.git" ]; then
        [ -z "$PIN_COMMIT" ] || fail "--commit needs a git checkout to verify against, and $INSTALL_DIR is not one."
        warn "The source is not a git checkout, so its integrity cannot be verified here."
        return 0
    fi
    git -C "$INSTALL_DIR" fsck --no-dangling --no-progress >>"$LOG_FILE" 2>&1 \
        || fail "The downloaded source failed its integrity check (git fsck). Delete $INSTALL_DIR and run the installer again."
    NEW_COMMIT_FULL="$(git -C "$INSTALL_DIR" rev-parse HEAD)"
    NEW_COMMIT="$(git -C "$INSTALL_DIR" rev-parse --short HEAD)"
    if [ -n "$(git -C "$INSTALL_DIR" status --porcelain --untracked-files=no 2>/dev/null)" ]; then
        if [ "$MODE" = install ] && [ "$SOURCE_LOCAL" = false ]; then
            fail "Files in $INSTALL_DIR do not match the downloaded commit. Delete it and run the installer again."
        fi
        warn "Some files in $INSTALL_DIR were edited locally and differ from commit ${NEW_COMMIT} (see: git -C $INSTALL_DIR status)."
    fi
    if [ -n "$PIN_COMMIT" ]; then
        [[ "$PIN_COMMIT" =~ ^[0-9a-f]{40}$ ]] || fail "--commit needs the full 40-character commit id."
        [ "$NEW_COMMIT_FULL" = "$PIN_COMMIT" ] \
            || fail "Commit check failed: expected ${PIN_COMMIT} but the source is at ${NEW_COMMIT_FULL}. Nothing was built."
        info "Commit matches the one you pinned."
    fi
    log "Source verified at commit ${NEW_COMMIT_FULL}."
}

# Refuse a port another program holds, unless it is this app's own container.
check_app_port() {
    local own_ports; own_ports="$(docker port "$CONTAINER_NAME" 2>/dev/null || true)"
    if port_busy "$HOST_PORT" && ! grep -q ":${HOST_PORT}\$" <<<"$own_ports"; then
        fail "Port ${HOST_PORT} is already in use on this server (see: ss -ltnp | grep :${HOST_PORT}). Choose another with --port."
    fi
}

build_image() {
    header "Step 4/6: build the image"
    info "This compiles the application image. The first build takes 5 to 15 minutes."
    ( cd "$INSTALL_DIR" && docker compose build ) >>"$LOG_FILE" 2>&1 \
        || fail "Image build failed. The last lines of $LOG_FILE say why."
    log "Image built."
}

check_web_ports() {
    local p
    for p in 80 443; do
        [ "$p" = 443 ] && [ "$USE_TLS" = false ] && continue
        if port_busy "$p" && ! pgrep -x nginx >/dev/null 2>&1; then
            fail "Port $p is already used by another program on this server (see: ss -ltnp | grep :$p). Stop it, or run without --nginx and point your own proxy at 127.0.0.1:${HOST_PORT}."
        fi
    done
}

# Give every server block of the LMS site the secret-free log format,
# including the redirect block certbot adds. Safe to run again.
ensure_safe_access_log() {
    local f="/etc/nginx/sites-available/${NGINX_SITE}.conf"
    [ -f "$f" ] || return 0
    if ! grep -q 'log_format lms_safe' "$f"; then
        {
            cat <<'BLK'
# Access log without secrets (no query string, no Referer, tickets masked).
map $uri $lms_log_uri {
    "~^/(?<lms_lp>lab|pve-vnc)/[a-f0-9]{32}(?<lms_lr>/.*)?$" "/$lms_lp/[ticket]$lms_lr";
    default $uri;
}
log_format lms_safe '$remote_addr - [$time_local] "$request_method $lms_log_uri $server_protocol" '
                    '$status $body_bytes_sent "$http_user_agent"';

BLK
            cat "$f"
        } > "$f.lmsnew" && mv "$f.lmsnew" "$f"
    fi
    sed -i -e '/access_log .* lms_safe;/d' \
           -e '/^[[:space:]]*server_name[[:space:]]/a\    access_log /var/log/nginx/access.log lms_safe;' "$f"
}

write_nginx_site() {
    local server_name="${DOMAIN:-_}"
    cat > "/etc/nginx/sites-available/${NGINX_SITE}.conf" <<NGINX
# Generated by the LMS installer. certbot adds the HTTPS lines below.
map \$http_upgrade \$lms_connection_upgrade {
    default upgrade;
    ''      close;
}

# Access log without secrets.  The usual "combined" format writes the whole
# request line and the Referer: password reset and sign-up links carry their
# token in the query string, and a lab or console address carries its access
# ticket in the path.  This format leaves out the query string and the
# Referer and masks the ticket.
map \$uri \$lms_log_uri {
    "~^/(?<lms_lp>lab|pve-vnc)/[a-f0-9]{32}(?<lms_lr>/.*)?\$" "/\$lms_lp/[ticket]\$lms_lr";
    default \$uri;
}
log_format lms_safe '\$remote_addr - [\$time_local] "\$request_method \$lms_log_uri \$server_protocol" '
                    '\$status \$body_bytes_sent "\$http_user_agent"';

server {
    listen 80;
    listen [::]:80;
    server_name ${server_name};
    server_tokens off;
    access_log /var/log/nginx/access.log lms_safe;

    # Course videos and backup archives are large. Stream them to the app
    # instead of buffering whole files on this side first.
    client_max_body_size 4G;
    client_body_timeout  3600s;
    send_timeout         3600s;

    location / {
        proxy_pass http://127.0.0.1:${HOST_PORT};
        proxy_http_version 1.1;
        proxy_set_header Host              \$host;
        proxy_set_header X-Real-IP         \$remote_addr;
        # This proxy is the first hop, so it states the client address itself.
        # Passing on a header the client sent would let the client choose the
        # address the application sees and logs.
        proxy_set_header X-Forwarded-For   \$remote_addr;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header Upgrade           \$http_upgrade;
        proxy_set_header Connection        \$lms_connection_upgrade;
        proxy_request_buffering off;
        proxy_buffering         off;
        proxy_connect_timeout 60s;
        proxy_read_timeout  3600s;
        proxy_send_timeout  3600s;
    }
}
NGINX
}

setup_nginx() {
    [ "$USE_NGINX" = true ] || return 0
    header "Step 5/6: reverse proxy (nginx)"
    check_web_ports
    apt_quiet install -y nginx || fail "Could not install nginx. See $LOG_FILE."

    # Rewriting a certbot-edited site would drop its HTTPS lines.
    if [ -f "/etc/nginx/sites-available/${NGINX_SITE}.conf" ] \
       && grep -q 'managed by Certbot' "/etc/nginx/sites-available/${NGINX_SITE}.conf" \
       && grep -q "proxy_pass http://127.0.0.1:${HOST_PORT};" "/etc/nginx/sites-available/${NGINX_SITE}.conf"; then
        log "Keeping the existing nginx site (it already has a certificate)."
    else
        write_nginx_site
    fi
    ensure_safe_access_log
    ln -sf "/etc/nginx/sites-available/${NGINX_SITE}.conf" "/etc/nginx/sites-enabled/${NGINX_SITE}.conf"
    # Hide the nginx version on every site, unless the main config sets it.
    if ! grep -qE '^[[:space:]]*server_tokens[[:space:]]' /etc/nginx/nginx.conf 2>/dev/null; then
        echo 'server_tokens off;' > /etc/nginx/conf.d/lms-server-tokens.conf
    fi
    # With no host name this site answers for every name, so drop the stock one.
    [ -z "$DOMAIN" ] && rm -f /etc/nginx/sites-enabled/default
    nginx -t >>"$LOG_FILE" 2>&1 || fail "The nginx configuration test failed. See $LOG_FILE."
    systemctl enable nginx >>"$LOG_FILE" 2>&1 || true
    systemctl restart nginx >>"$LOG_FILE" 2>&1 || fail "nginx did not start. See: systemctl status nginx"
    log "nginx is proxying ${DOMAIN:-every host name} to 127.0.0.1:${HOST_PORT}."

    # Only when ufw is active.
    local ufw_state=""
    command -v ufw >/dev/null 2>&1 && ufw_state="$(ufw status 2>/dev/null || true)"
    if grep -q '^Status: active' <<<"$ufw_state"; then
        ufw allow 80/tcp >>"$LOG_FILE" 2>&1 || true
        ufw allow 443/tcp >>"$LOG_FILE" 2>&1 || true
        log "Opened ports 80 and 443 in ufw."
    fi

    [ "$USE_TLS" = true ] && setup_tls
    return 0
}

setup_tls() {
    header "TLS certificate (Let's Encrypt)"
    # Issuance needs the name to point at this server already.
    if ! getent ahosts "$DOMAIN" >/dev/null 2>&1; then
        USE_TLS=false
        warn "${DOMAIN} does not resolve in DNS yet, so no certificate can be issued."
        warn "Create an A record for it that points at this server, wait a few minutes,"
        warn "then run this installer again with the same options."
        return 0
    fi
    local resolved mine
    resolved="$(getent ahostsv4 "$DOMAIN" 2>/dev/null | awk '{print $1}' | sort -u | tr '\n' ' ')"
    mine="$(ip -4 -o addr show scope global 2>/dev/null | awk '{print $4}' | cut -d/ -f1 | tr '\n' ' ')"
    local match=false a
    for a in $resolved; do case " $mine " in *" $a "*) match=true;; esac; done
    [ "$match" = true ] || info "Note: ${DOMAIN} resolves to ${resolved:-nothing}, this server has ${mine:-no address}. That is normal behind NAT or a cloud floating IP."

    apt_quiet install -y certbot python3-certbot-nginx || fail "Could not install certbot. See $LOG_FILE."

    local -a extra=()
    [ "$TLS_STAGING" = true ] && extra+=(--staging)
    [ -n "$ACME_SERVER" ] && extra+=(--server "$ACME_SERVER")
    if certbot --nginx -d "$DOMAIN" -m "$TLS_EMAIL" --agree-tos --no-eff-email -n --redirect \
            --keep-until-expiring "${extra[@]}" >>"$LOG_FILE" 2>&1; then
        log "Certificate issued for ${DOMAIN}."
        ensure_safe_access_log
        if nginx -t >>"$LOG_FILE" 2>&1; then systemctl reload nginx >>"$LOG_FILE" 2>&1 || true; fi
        [ "$TLS_STAGING" = true ] && warn "This is a STAGING certificate; browsers will not trust it. Re-run without --staging for a real one."
        # Renewal runs from a systemd timer; reload nginx after each one.
        systemctl enable --now certbot.timer >>"$LOG_FILE" 2>&1 || true
        install -d -m 0755 /etc/letsencrypt/renewal-hooks/deploy
        printf '#!/bin/sh\nsystemctl reload nginx\n' > /etc/letsencrypt/renewal-hooks/deploy/reload-nginx.sh
        chmod 0755 /etc/letsencrypt/renewal-hooks/deploy/reload-nginx.sh
        if systemctl is-active --quiet certbot.timer 2>/dev/null; then
            info "Automatic renewal is on (systemctl list-timers certbot.timer)."
        else
            warn "The certbot renewal timer is not active. Check: systemctl status certbot.timer"
        fi
    else
        USE_TLS=false
        warn "Let's Encrypt did not issue a certificate, so the site will use plain HTTP for now."
        warn "The usual causes: the DNS name does not point here yet, or port 80 is"
        warn "blocked by a firewall. Fix that and run this installer again."
        warn "Details: grep -i -A5 certbot $LOG_FILE   and   /var/log/letsencrypt/letsencrypt.log"
    fi
}

write_override() {
    [ "$KEEP_OVERRIDE" = true ] && return 0
    local app_url=""
    if [ -n "$DOMAIN" ]; then
        [ "$USE_TLS" = true ] && app_url="https://${DOMAIN}" || app_url="http://${DOMAIN}"
    fi
    cat > "$INSTALL_DIR/docker-compose.override.yml" <<YML
# Generated by install.sh. Re-run the installer with options to
# change it; a run with no options leaves it alone.
services:
  ${SERVICE_NAME}:
    environment:
      APP_URL: "${app_url}"
      TRUSTED_PROXIES: "${TRUSTED_PROXIES}"
    ports: !override
      - "${PUBLISH_IP}:${HOST_PORT}:${INTERNAL_PORT}"
YML
}

start_container() {
    header "Step 6/6: start"
    # Compose refuses to start without the shared lab network.
    docker network inspect "$LAB_NETWORK" >/dev/null 2>&1 \
        || docker network create "$LAB_NETWORK" >>"$LOG_FILE" 2>&1 \
        || fail "Could not create the Docker network '$LAB_NETWORK'. See $LOG_FILE."

    check_app_port

    if [ "$MODE" = upgrade ]; then
        if backup_database; then
            log "Database backed up to /persistent/backups (inside the container)."
        elif [ "$(docker inspect --format='{{.State.Running}}' "$CONTAINER_NAME" 2>/dev/null || echo false)" = "true" ]; then
            fail "The pre-upgrade database backup failed, so nothing was changed. See $LOG_FILE."
        else
            warn "The container is not running, so no pre-upgrade backup was taken."
        fi
    fi

    write_override
    ( cd "$INSTALL_DIR" && docker compose up -d ) >>"$LOG_FILE" 2>&1 \
        || fail "Could not start the container. See $LOG_FILE."
    if [ "$MODE" = upgrade ]; then log "Restarted on the new image; waiting for it to become healthy."
    else log "Container started; waiting for it to become healthy (the first start sets up the database)."; fi

    local status="" i
    for i in $(seq 1 90); do
        status="$(docker inspect --format='{{.State.Health.Status}}' "$CONTAINER_NAME" 2>/dev/null || echo starting)"
        [ "$status" = "healthy" ] && break
        [ "$(docker inspect --format='{{.State.Running}}' "$CONTAINER_NAME" 2>/dev/null || echo false)" = "true" ] \
            || fail "The container stopped unexpectedly. Run: docker logs $CONTAINER_NAME"
        sleep 5
    done
    [ "$status" = "healthy" ] \
        || fail "The container did not become healthy within 7 minutes. Run: docker logs $CONTAINER_NAME"
}

show_summary() {
    local url=""
    if [ -f "$INSTALL_DIR/docker-compose.override.yml" ]; then
        url="$(grep -oE 'APP_URL: "[^"]+"' "$INSTALL_DIR/docker-compose.override.yml" | cut -d'"' -f2 || true)"
    fi
    if [ -z "$url" ]; then
        if [ "$USE_NGINX" = true ] || [ -e "/etc/nginx/sites-enabled/${NGINX_SITE}.conf" ]; then url="http://<this server's address>"
        elif [ "$EXPOSE" = "network" ]; then url="http://<this server's address>:${HOST_PORT}"
        else url="http://127.0.0.1:${HOST_PORT}"; fi
    fi

    echo | tee -a "$LOG_FILE"
    success "============================================================"
    if [ "$MODE" = upgrade ]; then success " LMS Platform was upgraded and is running."
    else success " LMS Platform is installed and running."; fi
    success "============================================================"
    info "URL:            ${url}"
    if [ "$MODE" = upgrade ]; then
        if [ -n "$OLD_COMMIT" ] && [ "$OLD_COMMIT" != "$NEW_COMMIT" ]; then
            info "Version:        ${OLD_COMMIT} -> ${NEW_COMMIT}"
        else
            info "Version:        ${NEW_COMMIT:-unchanged} (already the newest; the image was rebuilt)"
        fi
        info "Accounts, courses, media and settings were kept."
    else
        info "Admin username: admin"
        # The password goes to the screen only, never into the log file.
        local pw
        pw="$(docker exec "$CONTAINER_NAME" sh -c 'grep -m1 "^ADMIN_PASSWORD=" /persistent/.secrets/passwords 2>/dev/null' | cut -d= -f2- || true)"
        if [ -n "$pw" ]; then
            echo "      Admin password: ${pw}"
            info "Save it now. The first sign-in asks for a new password before anything else."
        else
            info "Admin password: run   docker exec ${CONTAINER_NAME} grep ADMIN_PASSWORD /persistent/.secrets/passwords"
        fi
    fi
    echo | tee -a "$LOG_FILE"
    info "Source and settings: ${INSTALL_DIR}"
    info "Upgrade later:       run this installer again"
    info "Reset a password:    sudo bash ${INSTALL_DIR}/pass_reset.sh -u admin"
    info "Container logs:      docker logs ${CONTAINER_NAME}"
    info "Install log:         ${LOG_FILE}"
    if [ -z "$(echo "$url" | grep -E '^https://' || true)" ]; then
        if [ "$USE_NGINX" = false ] && [ "$EXPOSE" = "host" ] && [ ! -e "/etc/nginx/sites-enabled/${NGINX_SITE}.conf" ]; then
            info "The app answers on this server only (127.0.0.1). For a public HTTPS site run:"
            info "  sudo bash ${INSTALL_DIR}/install.sh --tls --domain <name> --email <you>"
        else
            warn "This site is on plain HTTP. Passwords travel unencrypted until you add HTTPS:"
            warn "  sudo bash ${INSTALL_DIR}/install.sh --tls --domain <name> --email <you>"
        fi
    fi
}

main() {
    parse_args "$@"
    [ "$(id -u)" -eq 0 ] || { echo "Please run as root (put sudo in front of the command)." >&2; exit 1; }
    ( umask 077; : > "$LOG_FILE" )
    echo "LMS Platform installer - log: $LOG_FILE"
    preflight
    resolve_install_dir
    detect_mode
    confirm_mode
    install_base
    install_docker
    [ "$MODE" = reinstall ] && wipe_existing
    configure
    check_app_port
    [ "$USE_NGINX" = true ] && check_web_ports
    fetch_source
    build_image
    setup_nginx
    start_container
    show_summary
}

main "$@"
}
