#!/bin/bash
# =============================================================================
# LMS Platform - container entrypoint (PID 1)
#
# Author: Tim Rice
#
# Runs Apache, PHP, and MariaDB in one container with no external supervisor.
# =============================================================================
set -e

APP_ROOT="/var/www/html"
PERSIST="/persistent"
DB_NAME="lms"
DB_USER="lms_user"
DB_SOCK="/run/mysqld/mysqld.sock"
MARK_INIT="${PERSIST}/.initialized"
# Root-only folder on the persistent volume.
SECRETS_DIR="${PERSIST}/.secrets"
PASSWORD_FILE="${SECRETS_DIR}/passwords"
LEGACY_PASSWORD_FILE="/var/lib/mysql/.passwords"

log() { echo "[entrypoint] $*"; }

# For names inside folders the web user can write: a link or anything else
# unexpected at the name is removed first, so root never acts on a link's target.
real_dir() {
    if [ -L "$1" ] || { [ -e "$1" ] && [ ! -d "$1" ]; }; then rm -rf "$1"; fi
    mkdir -p "$1"
}
real_file() {
    if [ -L "$1" ] || { [ -e "$1" ] && [ ! -f "$1" ]; }; then rm -rf "$1"; fi
    touch "$1"
}

# --- 1. First-boot persistent seeding ---
mkdir -p "${PERSIST}/config" "${PERSIST}/branding" \
         "${PERSIST}/backups" "${PERSIST}/images" "${PERSIST}/logs" \
         "${PERSIST}/mail-attachments" "${PERSIST}/php-sessions"
real_dir "${PERSIST}/config/logs"

# PHP sessions live on the volume so a redeploy does not sign everyone out.
# Carry over any left in the in-container path.
if [ -d /var/lib/php/sessions ] && [ -n "$(ls -A /var/lib/php/sessions 2>/dev/null)" ]; then
    # Session files only, and never written through a link at the same name.
    find /var/lib/php/sessions -maxdepth 1 -type f -name 'sess_*' \
        -exec cp -a --remove-destination -t "${PERSIST}/php-sessions/" {} + 2>/dev/null || true
fi
chown -hR www-data:www-data "${PERSIST}/php-sessions"
chmod 700 "${PERSIST}/php-sessions"

if [ ! -f "${MARK_INIT}" ]; then
    log "First boot: seeding persistent volume."
    if [ ! -f "${PERSIST}/config/config.php" ]; then
        cp "${APP_ROOT}/config/config.sample.php" "${PERSIST}/config/config.php"
    fi
    if [ -d "${APP_ROOT}/assets/img/branding-defaults" ]; then
        cp -rn "${APP_ROOT}/assets/img/branding-defaults/." "${PERSIST}/branding/" 2>/dev/null || true
    fi
    touch "${MARK_INIT}"
fi

# --- 1b. Root-only secrets folder ---
# Must run before any ownership change below.
chown -h root:root "${PERSIST}"; chmod 755 "${PERSIST}"
if [ -L "${SECRETS_DIR}" ] || { [ -e "${SECRETS_DIR}" ] && [ ! -d "${SECRETS_DIR}" ]; }; then rm -rf "${SECRETS_DIR}"; fi
mkdir -p "${SECRETS_DIR}"
chown -h root:root "${SECRETS_DIR}"; chmod 700 "${SECRETS_DIR}"
# Stale copy of the secrets in the web user's folder.
rm -rf "${PERSIST}/config/.sensitive"

# --- 2. Link persistent state into the app tree (every boot) ---
ln -sf "${PERSIST}/config/config.php" "${APP_ROOT}/config/config.php"
rm -rf "${APP_ROOT}/config/logs"; ln -sf "${PERSIST}/config/logs" "${APP_ROOT}/config/logs"
# logs/ must be www-data-writable: the www-data cron jobs append to
# logs/cron.log.
mkdir -p "${PERSIST}/cache"
real_dir "${PERSIST}/cache/avatars"
real_dir "${PERSIST}/cache/teams-images"
# backups/ is www-data-writable for the admin Backup and Restore page.
mkdir -p "${PERSIST}/backups"
chown -hR www-data:www-data "${PERSIST}/images" "${PERSIST}/branding" "${PERSIST}/config" "${PERSIST}/logs" "${PERSIST}/cache" "${PERSIST}/backups" "${PERSIST}/mail-attachments"

# --- 3. Initialize and start MariaDB ---
mkdir -p /run/mysqld
chown -R mysql:mysql /run/mysqld /var/lib/mysql

if [ ! -d "/var/lib/mysql/mysql" ]; then
    log "Initializing MariaDB data directory."
    mariadb-install-db --user=mysql --datadir=/var/lib/mysql --auth-root-authentication-method=normal > /dev/null
fi

log "Starting MariaDB."
mariadbd-safe --datadir=/var/lib/mysql --socket="${DB_SOCK}" &
for i in $(seq 1 30); do
    if mariadb-admin --socket="${DB_SOCK}" ping > /dev/null 2>&1; then break; fi
    sleep 1
    if [ "$i" -eq 30 ]; then log "MariaDB failed to start."; exit 1; fi
done

# --- 4. Generate secrets once per database volume ---
gen_secret() { openssl rand -base64 48 | tr -d '/+=\n' | head -c "$1"; }
# read_secret_from FILE NAME. Never source the file; the character check
# also keeps the value safe in the SQL and config text below.
read_secret_from() {
    local v
    v="$(sed -n "s/^$2=//p" "$1" 2>/dev/null | head -n 1)"
    case "${v}" in ''|*[!A-Za-z0-9+/=]*) return 1 ;; esac
    [ "${#v}" -ge 8 ] && [ "${#v}" -le 128 ] || return 1
    printf '%s' "${v}"
}
read_secret() { read_secret_from "${PASSWORD_FILE}" "$1"; }
if [ -L "${PASSWORD_FILE}" ] || { [ -e "${PASSWORD_FILE}" ] && [ ! -f "${PASSWORD_FILE}" ]; }; then rm -rf "${PASSWORD_FILE}"; fi

# Move a secrets file from the legacy location, checking each value.
if [ ! -f "${PASSWORD_FILE}" ] && [ -f "${LEGACY_PASSWORD_FILE}" ] && [ ! -L "${LEGACY_PASSWORD_FILE}" ]; then
    log "Moving the secrets file into the root-only secrets folder."
    L_ROOT="$(read_secret_from "${LEGACY_PASSWORD_FILE}" MYSQL_ROOT_PASSWORD)" \
        && L_APP="$(read_secret_from "${LEGACY_PASSWORD_FILE}" MYSQL_APP_PASSWORD)" \
        && L_KEY="$(read_secret_from "${LEGACY_PASSWORD_FILE}" ENCRYPTION_KEY)" \
        || { log "The old secrets file holds a value that is not a generated secret. Refusing to start."; exit 1; }
    L_ADMIN="$(read_secret_from "${LEGACY_PASSWORD_FILE}" ADMIN_PASSWORD || true)"
    ( umask 077
      { echo "MYSQL_ROOT_PASSWORD=${L_ROOT}"; echo "MYSQL_APP_PASSWORD=${L_APP}"; echo "ENCRYPTION_KEY=${L_KEY}"
        [ -n "${L_ADMIN}" ] && echo "ADMIN_PASSWORD=${L_ADMIN}"; true; } > "${PASSWORD_FILE}.new" )
    mv -f "${PASSWORD_FILE}.new" "${PASSWORD_FILE}"
fi
rm -rf "${LEGACY_PASSWORD_FILE}"

# True when the database root has no password yet (database made this boot).
root_is_open() { mariadb --no-defaults --socket="${DB_SOCK}" -u root -e "SELECT 1" >/dev/null 2>&1; }

if [ ! -f "${PASSWORD_FILE}" ]; then
    # Only a new database may get new secrets.
    if ! root_is_open; then
        log "The database already has an administrator password, but the secrets file (${PASSWORD_FILE}) is missing."
        log "Restore ${SECRETS_DIR} from a backup of the persistent volume. Refusing to start."
        exit 1
    fi
    log "Generating database and application secrets."
    MYSQL_ROOT_PASSWORD="$(gen_secret 32)"
    MYSQL_APP_PASSWORD="$(gen_secret 32)"
    ENCRYPTION_KEY="$(openssl rand -base64 32)"
    ADMIN_PASSWORD="$(gen_secret 20)"
    ( umask 077
      { echo "MYSQL_ROOT_PASSWORD=${MYSQL_ROOT_PASSWORD}"; echo "MYSQL_APP_PASSWORD=${MYSQL_APP_PASSWORD}"
        echo "ENCRYPTION_KEY=${ENCRYPTION_KEY}"; echo "ADMIN_PASSWORD=${ADMIN_PASSWORD}"; } > "${PASSWORD_FILE}.new" )
    mv -f "${PASSWORD_FILE}.new" "${PASSWORD_FILE}"
fi
chown -h root:root "${PASSWORD_FILE}"; chmod 600 "${PASSWORD_FILE}"
MYSQL_ROOT_PASSWORD="$(read_secret MYSQL_ROOT_PASSWORD)" \
    && MYSQL_APP_PASSWORD="$(read_secret MYSQL_APP_PASSWORD)" \
    && ENCRYPTION_KEY="$(read_secret ENCRYPTION_KEY)" \
    || { log "The secrets file holds a value that is not a generated secret. Refusing to start."; exit 1; }
# Only used when the administrator account is created; may be absent.
ADMIN_PASSWORD="$(read_secret ADMIN_PASSWORD || true)"

if root_is_open; then
    mariadb --no-defaults --socket="${DB_SOCK}" -u root <<SQL
ALTER USER 'root'@'localhost' IDENTIFIED BY '${MYSQL_ROOT_PASSWORD}';
FLUSH PRIVILEGES;
SQL
fi

# So later mariadb calls need no inline password.
cat > /root/.my.cnf <<CNF
[client]
user=root
password=${MYSQL_ROOT_PASSWORD}
socket=${DB_SOCK}
CNF
chmod 600 /root/.my.cnf

# --- 5. Reconcile config with the database ---
# An existing config.php keeps its DB password and encryption key, so
# encrypted data stays readable; a new one gets the generated secrets.
CONFIG_PHP="${PERSIST}/config/config.php"
# config.php is writable by the web user: root must never execute it or
# follow a link at its name. Read it only as www-data.
if [ -L "${CONFIG_PHP}" ] || [ ! -f "${CONFIG_PHP}" ]; then
    log "FATAL: ${CONFIG_PHP} is missing or is not a regular file. Refusing to start."
    exit 1
fi
cfg_sed() { runuser -u www-data -- sed -i "$1" "${CONFIG_PHP}"; }
if grep -q "CHANGE_THIS_PASSWORD" "${CONFIG_PHP}"; then
    log "Injecting generated secrets into config.php."
    cfg_sed "s|CHANGE_THIS_PASSWORD|${MYSQL_APP_PASSWORD}|g"
    cfg_sed "s|CHANGE_THIS_TO_A_RANDOM_32_BYTE_BASE64_STRING|${ENCRYPTION_KEY}|g"
else
    log "Existing config.php found: adopting its DB password and encryption key."
    # CFG must be an environment assignment in front of the command, not a
    # trailing argument. Run as www-data, never root: this executes the file.
    CFG_DB_PASS="$(runuser -u www-data -- env CFG="${CONFIG_PHP}" php -r '$c=require getenv("CFG");echo $c["database"]["password"]??"";' 2>/dev/null || true)"
    # The value goes into SQL run as database root: accept only safe
    # password characters.
    case "${CFG_DB_PASS}" in
        '') ;;
        *[!A-Za-z0-9+/=._@%^~-]*)
            log "config.php holds a database password with characters that are not accepted; it was not adopted." ;;
        *)  if [ "${#CFG_DB_PASS}" -ge 8 ] && [ "${#CFG_DB_PASS}" -le 128 ]; then MYSQL_APP_PASSWORD="${CFG_DB_PASS}"; fi ;;
    esac
fi
# Public URL. Replaces only the shipped placeholder.
if [ -n "${APP_URL:-}" ]; then
    cfg_sed "s#https://your-domain.com#${APP_URL}#g"
fi

# -h and the test: never change the owner or mode of a link's target.
if [ ! -L "${CONFIG_PHP}" ]; then
    chown -h www-data:www-data "${CONFIG_PHP}"
    chmod 640 "${CONFIG_PHP}"
fi

# --- 6. Provision the schema or restore a dump (only when the DB is absent) ---
ensure_app_user() {
    mariadb <<SQL
CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${MYSQL_APP_PASSWORD}';
ALTER USER '${DB_USER}'@'localhost' IDENTIFIED BY '${MYSQL_APP_PASSWORD}';
GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'localhost';
FLUSH PRIVILEGES;
SQL
}

if ! mariadb -e "USE ${DB_NAME}" > /dev/null 2>&1; then
    mariadb -e "CREATE DATABASE ${DB_NAME} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    ensure_app_user
    LATEST_DUMP="${PERSIST}/backups/latest.sql.gz"
    if [ -f "${LATEST_DUMP}" ]; then
        log "Restoring database from ${LATEST_DUMP} (migration)."
        gunzip -c "${LATEST_DUMP}" | mariadb "${DB_NAME}"
    else
        log "Fresh install: loading schema_1.0.1.sql."
        # Make an admin password if the secrets file has none. An empty
        # value must never reach password_hash(); PW must be set in front of
        # the php command, not after it.
        if [ -z "${ADMIN_PASSWORD}" ] || [ "${#ADMIN_PASSWORD}" -lt 16 ]; then
            ADMIN_PASSWORD="$(gen_secret 20)"
            ( umask 077
              { grep -v '^ADMIN_PASSWORD=' "${PASSWORD_FILE}"; echo "ADMIN_PASSWORD=${ADMIN_PASSWORD}"; } > "${PASSWORD_FILE}.new" )
            mv -f "${PASSWORD_FILE}.new" "${PASSWORD_FILE}"
            chown -h root:root "${PASSWORD_FILE}"; chmod 600 "${PASSWORD_FILE}"
        fi
        [ "${#ADMIN_PASSWORD}" -ge 16 ] || { log "Could not generate an administrator password. Refusing to create the account."; exit 1; }
        ADMIN_HASH="$(PW="${ADMIN_PASSWORD}" php -r '$p=(string) getenv("PW"); if (strlen($p) < 16) { exit(1); } echo password_hash($p, PASSWORD_BCRYPT, ["cost"=>12]);')" || ADMIN_HASH=""
        case "${ADMIN_HASH}" in
            '$2y$'*) ;;
            *) log "Could not hash the administrator password. Refusing to create the account."; exit 1 ;;
        esac
        sed "s|CHANGEME_ADMIN_HASH|${ADMIN_HASH}|g" "${APP_ROOT}/init-db/schema_1.0.1.sql" | mariadb "${DB_NAME}"
        FRESH_INSTALL=1
        # A new schema has no migrations applied: drop stale markers.
        rm -f "${PERSIST}/sql_updates"/*.md5 2>/dev/null || true
        # Never log the password.
        log "=================================================================="
        log " Admin login:   admin"
        log " Admin password: generated. Read it once with:"
        log "   docker exec <container> grep ADMIN_PASSWORD ${PASSWORD_FILE}"
        log " The first sign-in must choose a new password."
        log "=================================================================="
    fi
else
    ensure_app_user
fi

# --- 7. Apply forward migrations (idempotent), tracked by md5 on the volume ---
TRACK_DIR="${PERSIST}/sql_updates"
mkdir -p "${TRACK_DIR}"
if [ -d "${APP_ROOT}/sql_updates" ]; then
    for f in $(ls "${APP_ROOT}/sql_updates"/*.sql 2>/dev/null | sort -V); do
        base="$(basename "$f")"
        sum="$(md5sum "$f" | awk '{print $1}')"
        stamp="${TRACK_DIR}/${base}.md5"
        if [ ! -f "${stamp}" ] || [ "$(cat "${stamp}")" != "${sum}" ]; then
            log "Applying migration ${base}."
            mariadb --force "${DB_NAME}" < "$f" || true
            echo "${sum}" > "${stamp}"
        fi
    done
fi

# The generated admin password must be changed at first sign-in.
if [ "${FRESH_INSTALL:-0}" = "1" ]; then
    mariadb "${DB_NAME}" -e "UPDATE users SET must_change_password = 1 WHERE username = 'admin'" || true
fi

# --- 7b. ModSecurity (Lockdown WAF) and proxy runtime files ---
# The WAF folder is root's. The web user owns only lms/ (rule files, read
# through a validator) and requests/ (its requests to root).
WAF_DIR="${PERSIST}/modsecurity"
if [ -L "${WAF_DIR}" ] || { [ -e "${WAF_DIR}" ] && [ ! -d "${WAF_DIR}" ]; }; then rm -rf "${WAF_DIR}"; fi
mkdir -p "${WAF_DIR}"
chown -h root:root "${WAF_DIR}"; chmod 755 "${WAF_DIR}"
# Remove links and anything unexpected, now that the folder is root's.
for d in lms audit_log requests; do
    if [ -L "${WAF_DIR}/${d}" ] || { [ -e "${WAF_DIR}/${d}" ] && [ ! -d "${WAF_DIR}/${d}" ]; }; then rm -rf "${WAF_DIR:?}/${d}"; fi
done
find "${WAF_DIR}" -mindepth 1 -maxdepth 1 ! -name lms ! -name audit_log ! -name requests -exec rm -rf {} + 2>/dev/null || true
mkdir -p "${WAF_DIR}/lms" "${WAF_DIR}/audit_log" "${WAF_DIR}/requests" /var/cache/modsecurity
chown -hR www-data:www-data "${WAF_DIR}/lms" "${WAF_DIR}/requests" /var/cache/modsecurity
chmod 750 "${WAF_DIR}/requests"
# Apache opens the audit log as root, so only root may write its directory.
# The web user reads it through the group.
AUDIT_DIR="${PERSIST}/modsecurity/audit_log"
AUDIT_FILE="${AUDIT_DIR}/modsec_audit.json"
chown root:www-data "${AUDIT_DIR}"; chmod 2750 "${AUDIT_DIR}"
find "${AUDIT_DIR}" -mindepth 1 ! -name modsec_audit.json -delete 2>/dev/null || true
if [ -L "${AUDIT_FILE}" ] || { [ -e "${AUDIT_FILE}" ] && [ ! -f "${AUDIT_FILE}" ]; }; then rm -rf "${AUDIT_FILE}"; fi
touch "${AUDIT_FILE}"
chown -h root:www-data "${AUDIT_FILE}"; chmod 640 "${AUDIT_FILE}"

# Part files for resumable uploads.
mkdir -p "${PERSIST}/uploads"
real_dir "${PERSIST}/uploads/parts"
chmod 700 "${PERSIST}/uploads/parts"
chown -hR www-data:www-data "${PERSIST}/uploads"

# HLS copies of captioned videos. Derived data; safe to delete.
mkdir -p "${PERSIST}/hls"
real_dir "${PERSIST}/hls/.work"
chmod 750 "${PERSIST}/hls" "${PERSIST}/hls/.work"
chown -hR www-data:www-data "${PERSIST}/hls"

# Lab proxy RewriteMap. Must exist before Apache starts.
mkdir -p "${PERSIST}/guacproxy"
real_file "${PERSIST}/guacproxy/routes.map"
# Pinned node certificates, input to lms-node-tls-sync.
real_dir "${PERSIST}/guacproxy/nodetls"
chown -hR www-data:www-data "${PERSIST}/guacproxy"
/usr/local/sbin/lms-node-tls-sync || true

# Exam console RewriteMaps. Must exist before Apache starts.
mkdir -p "${PERSIST}/pvevnc"
real_file "${PERSIST}/pvevnc/routes.map"
real_file "${PERSIST}/pvevnc/cookie.map"
chmod 640 "${PERSIST}/pvevnc/routes.map" "${PERSIST}/pvevnc/cookie.map"
chown -hR www-data:www-data "${PERSIST}/pvevnc"

# TRUSTED_PROXIES: addresses or CIDRs, comma or space separated. Unset trusts
# loopback and the container's gateway. Anything else is dropped, so the
# value cannot write Apache configuration.
{
    echo "# Written at start-up from TRUSTED_PROXIES. Do not edit."
    echo "RemoteIPInternalProxy 127.0.0.1"
    if [ -n "${TRUSTED_PROXIES:-}" ]; then
        for p in $(printf '%s' "${TRUSTED_PROXIES}" | tr ',' ' '); do
            if printf '%s' "${p}" | grep -Eq '^([0-9]{1,3}\.){3}[0-9]{1,3}(/([0-9]|[12][0-9]|3[0-2]))?$|^[0-9A-Fa-f:]{2,39}(/[0-9]{1,3})?$'; then
                echo "RemoteIPInternalProxy ${p}"
            else
                log "TRUSTED_PROXIES: ignoring '${p}' (not an address or range)." >&2
            fi
        done
    else
        GW=""
        GW_HEX="$(awk '$2 == "00000000" && $3 != "00000000" { print $3; exit }' /proc/net/route 2>/dev/null || true)"
        if printf '%s' "${GW_HEX}" | grep -Eq '^[0-9A-Fa-f]{8}$'; then
            GW="$((16#${GW_HEX:6:2})).$((16#${GW_HEX:4:2})).$((16#${GW_HEX:2:2})).$((16#${GW_HEX:0:2}))"
        fi
        if printf '%s' "${GW}" | grep -Eq '^([0-9]{1,3}\.){3}[0-9]{1,3}$'; then
            echo "RemoteIPInternalProxy ${GW}"
        fi
    fi
} > /etc/apache2/lms-trusted-proxies.conf
chmod 644 /etc/apache2/lms-trusted-proxies.conf

# LAB_URL: held to scheme://host[:port] so it cannot write Apache
# configuration; refused when it is the LMS's own host.
{
    echo "# Written at start-up from LAB_URL. Do not edit."
    LAB_URL_CLEAN="$(printf '%s' "${LAB_URL:-}" | tr -d '[:space:]' | sed 's#/*$##')"
    if [ -n "${LAB_URL_CLEAN}" ]; then
        case "${LAB_URL_CLEAN}" in
            *[!A-Za-z0-9.:/-]*) LAB_URL_OK=0 ;;
            *) LAB_URL_OK=1 ;;
        esac
        if [ "${LAB_URL_OK}" = 1 ] && [[ "${LAB_URL_CLEAN}" =~ ^https?://([A-Za-z0-9]([A-Za-z0-9.-]{0,251}[A-Za-z0-9])?)(:[0-9]{1,5})?$ ]]; then
            LAB_HOST_ONLY="$(printf '%s' "${BASH_REMATCH[1]}" | tr 'A-Z' 'a-z')"
            APP_HOST_ONLY="$(runuser -u www-data -- env CFG="${CONFIG_PHP}" php -r '$c=require getenv("CFG");echo strtolower((string) parse_url((string) ($c["app"]["url"] ?? ""), PHP_URL_HOST));' 2>/dev/null || true)"
            if [ "${LAB_HOST_ONLY}" = "${APP_HOST_ONLY}" ]; then
                log "LAB_URL: ignored. It names the LMS's own address; lab screens need a different host name." >&2
            else
                echo "Define LMS_LAB_ORIGIN \"${LAB_URL_CLEAN}\""
                echo "Define LMS_LAB_HOST_RE \"$(printf '%s' "${LAB_HOST_ONLY}" | sed 's/\./[.]/g')\""
                log "Lab screens are served on ${LAB_URL_CLEAN} only." >&2
            fi
        else
            log "LAB_URL: ignored. It must look like https://labs.example.org" >&2
        fi
    fi
} > /etc/apache2/lms-lab-host.conf
chmod 644 /etc/apache2/lms-lab-host.conf

# Apache reads only root-owned /etc/modsecurity/lms. lms-waf-install copies
# validated rules there from the app's directory.
if [ -L /etc/modsecurity/lms ]; then rm -f /etc/modsecurity/lms; fi
mkdir -p /etc/modsecurity/lms
chown root:root /etc/modsecurity/lms; chmod 755 /etc/modsecurity/lms
runuser -u www-data -- php "${APP_ROOT}/cron/waf-generate.php" 2>/dev/null || true
/usr/local/sbin/lms-waf-install || log "Some firewall rule files were refused (see the Lockdown page)."

# --- 8. Backup script, cron, and Apache ---
cat > /usr/local/bin/lms-db-backup.sh <<'BACKUP'
#!/bin/bash
# Scheduled/shutdown database dump. Writes to a temp file first and only
# publishes it (and updates latest.sql.gz) once the dump is verified to contain
# a real schema. A failed or empty dump (for example if it races MariaDB during
# shutdown) must never clobber a good latest.sql.gz, which the next boot may
# restore from.
set -u
OUT="/persistent/backups"
TS="$(date +%Y%m%d-%H%M%S)"
TMP="${OUT}/.lms-${TS}.sql.gz.tmp"
# The backups directory belongs to the web user.  Everything written into it is
# written AS the web user, so a link planted there can reach only what the web
# user could already reach, never a root-only file.
asweb() { runuser -u www-data -- "$@"; }
ERR="$(mktemp /run/lms-backup.err.XXXXXX)"
# A dump cut off by a hard stop leaves its temp file behind.
asweb find "${OUT}" -maxdepth 1 -type f -name '.lms-*.sql.gz.tmp' -mmin +60 -delete 2>/dev/null || true
trap 'rm -f "${ERR}"' EXIT

# Point at the credentials file explicitly: at shutdown this script runs from
# the entrypoint's process, whose HOME is not /root, so mariadb-dump would not
# find ~/.my.cnf and would fail with "Access denied ... (using password: NO)".
mariadb-dump --defaults-extra-file=/root/.my.cnf --single-transaction --routines --triggers lms 2>"${ERR}" | gzip | asweb tee "${TMP}" >/dev/null
rc=${PIPESTATUS[0]}
# Count with grep -c (reads the whole stream) rather than grep -q, which would
# exit early, send gzip a SIGPIPE, and look like a failure.
tables="$(asweb gzip -dc "${TMP}" 2>/dev/null | grep -c 'CREATE TABLE')"

if [ "${rc}" -ne 0 ] || [ "${tables}" -lt 1 ]; then
    echo "lms-db-backup: dump failed (rc=${rc}, tables=${tables}); keeping previous latest.sql.gz" >&2
    [ -s "${ERR}" ] && cat "${ERR}" >&2
    asweb rm -f "${TMP}"
    exit 1
fi

asweb mv -fT "${TMP}" "${OUT}/lms-${TS}.sql.gz"
asweb cp -f --remove-destination "${OUT}/lms-${TS}.sql.gz" "${OUT}/latest.sql.gz"
# Keep the 7 most recent timestamped dumps.
ls -1t "${OUT}"/lms-*.sql.gz 2>/dev/null | tail -n +8 | asweb xargs -r rm -f
BACKUP
chmod 755 /usr/local/bin/lms-db-backup.sh

log "Starting cron."
service cron start > /dev/null 2>&1 || cron

# WAF reload watcher (root). The app drops requests/reload.request; this loop
# reloads Apache only after the config test passes.
RELOAD_REQ="${PERSIST}/modsecurity/requests/reload.request"
RELOAD_STATUS="${PERSIST}/modsecurity/requests/reload.status"
AUDIT_CLEAR_REQ="${PERSIST}/modsecurity/requests/audit-clear.request"
WATCH_TMP="/run/lms-waf-watch"
rm -rf "${WATCH_TMP}"; mkdir -m 700 "${WATCH_TMP}"
waf_reload_watcher() {
    # shellcheck disable=SC1091
    . /etc/apache2/envvars
    while true; do
        # The web user cannot write the audit log, so root clears it.
        if [ -e "${AUDIT_CLEAR_REQ}" ] || [ -L "${AUDIT_CLEAR_REQ}" ]; then
            rm -rf "${AUDIT_CLEAR_REQ}"
            if [ -f "${AUDIT_FILE}" ] && [ ! -L "${AUDIT_FILE}" ]; then : > "${AUDIT_FILE}"; fi
        fi
        if [ -e "${RELOAD_REQ}" ] || [ -L "${RELOAD_REQ}" ]; then
            rm -rf "${RELOAD_REQ}"
            /usr/local/sbin/lms-node-tls-sync || true
            # Status file is written as the web user, so a planted link gains
            # nothing.
            refused="$(/usr/local/sbin/lms-waf-install 2>&1)" || true
            if apache2ctl configtest > "${WATCH_TMP}/configtest" 2>&1; then
                apache2ctl graceful 2>/dev/null || true
                if [ -n "${refused}" ]; then
                    { echo "error $(date -u +%FT%TZ)"; echo "${refused}"; echo "The rules already in force were kept."; } > "${WATCH_TMP}/status"
                    log "WAF reload: a rule file was refused (see Lockdown page)."
                else
                    echo "ok $(date -u +%FT%TZ)" > "${WATCH_TMP}/status"
                fi
            else
                { echo "error $(date -u +%FT%TZ)"; cat "${WATCH_TMP}/configtest"; } > "${WATCH_TMP}/status"
                log "WAF reload rejected: config test failed (see Lockdown page)."
            fi
            runuser -u www-data -- rm -rf "${RELOAD_STATUS}" 2>/dev/null || true
            runuser -u www-data -- tee "${RELOAD_STATUS}" < "${WATCH_TMP}/status" >/dev/null 2>&1 || true
        fi
        sleep 5
    done
}
log "Starting WAF reload watcher."
waf_reload_watcher &

# Stop Apache, take a final backup (keeps latest.sql.gz current for a
# restore), then stop MariaDB.
term_handler() {
    log "Shutting down."
    apache2ctl -k graceful-stop 2>/dev/null || true
    log "Taking shutdown database backup."
    /usr/local/bin/lms-db-backup.sh 2>/dev/null || true
    mariadb-admin shutdown 2>/dev/null || true
    exit 0
}
trap term_handler SIGTERM SIGINT

log "Starting Apache in the foreground."
# shellcheck disable=SC1091
. /etc/apache2/envvars
rm -f "${APACHE_PID_FILE}"
# Own process group: Apache signals its whole group when it stops.
setsid apache2 -D FOREGROUND &
APACHE_PID=$!
wait "${APACHE_PID}"
