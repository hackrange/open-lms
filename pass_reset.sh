#!/usr/bin/env bash
# =============================================================================
# LMS Platform - command line password reset utility
#
# Author: Tim Rice
#
# Resets a local user's password directly against the running container's
# database. You identify the account by username or by email address, and you
# either supply a new password or let the tool generate a strong random one.
#
# The tool is deliberately "self configuring": it discovers the container name
# from docker-compose.yml, then runs a small PHP worker INSIDE the container
# that bootstraps the application's own classes. That worker reads the MySQL
# connection details and the encryption key straight out of config.php, uses
# the exact same password hashing routine the app uses (Argon2id), and writes
# through prepared statements. Nothing here parses SQL by hand or ships
# credentials across the host boundary.
#
# Usage:
#   ./pass_reset.sh -u alice                 # generate a random password for alice
#   ./pass_reset.sh -e alice@example.com     # look up by email, random password
#   ./pass_reset.sh -u alice -p 'S3cret!pass' # set a specific password
#   ./pass_reset.sh -u alice --stdin         # read the new password from stdin
#   ./pass_reset.sh alice                    # bare argument: auto-detects user/email
#
# Options:
#   -u, --user   USERNAME   Identify the account by username.
#   -e, --email  EMAIL      Identify the account by email address.
#   -p, --password PASS     New password to set (visible to the shell; prefer --stdin).
#       --stdin             Read the new password from standard input.
#   -g, --generate          Generate a random password (default when none supplied).
#   -f, --force             Skip the password policy check.
#   -y, --yes               Do not prompt for confirmation.
#   -c, --compose FILE      Path to docker-compose.yml (default: next to this script).
#   -n, --container NAME    Override the container name instead of discovering it.
#   -h, --help              Show this help and exit.
#
# A bare positional argument is treated as an email when it contains '@',
# otherwise as a username.
# =============================================================================
set -euo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"

# -----------------------------------------------------------------------------
# Defaults and argument parsing
# -----------------------------------------------------------------------------
COMPOSE_FILE=""
CONTAINER=""
IDENT=""
IDENT_KIND="auto"     # auto | username | email
NEW_PASS=""
READ_STDIN=0
GENERATE=0
FORCE=0
ASSUME_YES=0
PASS_SUPPLIED=0

CFG_IN_CONTAINER="/var/www/html/config/config.php"
APP_ROOT_IN_CONTAINER="/var/www/html"

die()  { echo "error: $*" >&2; exit 1; }
info() { echo "==> $*"; }

usage() {
    # The help text is the comment header at the top of this file.
    awk 'NR==1 {next} /^#/ {sub(/^# ?/, ""); print; next} {exit}' "${BASH_SOURCE[0]}"
    exit "${1:-0}"
}

set_ident() {
    [ -z "$IDENT" ] || die "the account can only be specified once"
    IDENT="$1"
    IDENT_KIND="$2"
}

while [ $# -gt 0 ]; do
    case "$1" in
        -u|--user)      [ $# -ge 2 ] || die "$1 needs a value"; set_ident "$2" "username"; shift 2 ;;
        -e|--email)     [ $# -ge 2 ] || die "$1 needs a value"; set_ident "$2" "email";    shift 2 ;;
        -p|--password)  [ $# -ge 2 ] || die "$1 needs a value"; NEW_PASS="$2"; PASS_SUPPLIED=1; shift 2 ;;
        --stdin)        READ_STDIN=1; PASS_SUPPLIED=1; shift ;;
        -g|--generate)  GENERATE=1; shift ;;
        -f|--force)     FORCE=1; shift ;;
        -y|--yes)       ASSUME_YES=1; shift ;;
        -c|--compose)   [ $# -ge 2 ] || die "$1 needs a value"; COMPOSE_FILE="$2"; shift 2 ;;
        -n|--container) [ $# -ge 2 ] || die "$1 needs a value"; CONTAINER="$2"; shift 2 ;;
        -h|--help)      usage 0 ;;
        --)             shift; break ;;
        -*)             die "unknown option: $1 (try --help)" ;;
        *)              case "$1" in *@*) set_ident "$1" "email" ;; *) set_ident "$1" "username" ;; esac; shift ;;
    esac
done

[ -n "$IDENT" ] || { echo "error: no username or email given" >&2; echo >&2; usage 1; }

# -----------------------------------------------------------------------------
# Locate the compose file and discover the container name
# -----------------------------------------------------------------------------
command -v docker >/dev/null 2>&1 || die "docker is not installed or not on PATH"

if [ -z "$COMPOSE_FILE" ]; then
    for f in "${SCRIPT_DIR}/docker-compose.yml" "${SCRIPT_DIR}/docker-compose.yaml"; do
        [ -f "$f" ] && { COMPOSE_FILE="$f"; break; }
    done
fi
[ -n "$COMPOSE_FILE" ] && [ -f "$COMPOSE_FILE" ] || die "could not find docker-compose.yml (use --compose)"
info "Using compose file: ${COMPOSE_FILE}"

# Ask docker compose first; fall back to container_name in the compose file.
if [ -z "$CONTAINER" ]; then
    CONTAINER="$(docker compose -f "$COMPOSE_FILE" ps --format '{{.Name}}' 2>/dev/null | head -n1 || true)"
fi
if [ -z "$CONTAINER" ]; then
    CONTAINER="$(grep -E '^[[:space:]]*container_name:' "$COMPOSE_FILE" \
                 | head -n1 | sed -E 's/.*container_name:[[:space:]]*//; s/["'\'' ]//g' || true)"
fi
[ -n "$CONTAINER" ] || die "could not determine the container name (use --container)"

RUNNING="$(docker inspect -f '{{.State.Running}}' "$CONTAINER" 2>/dev/null || true)"
[ "$RUNNING" = "true" ] || die "container '${CONTAINER}' is not running (start it with: docker compose -f '${COMPOSE_FILE}' up -d)"
info "Target container: ${CONTAINER}"

docker exec "$CONTAINER" test -f "$CFG_IN_CONTAINER" \
    || die "config.php not found in the container at ${CFG_IN_CONTAINER}"

# -----------------------------------------------------------------------------
# Show the (masked) database settings from config.php
# -----------------------------------------------------------------------------
CONFIG_SUMMARY="$(docker exec -u www-data -e CFG="$CFG_IN_CONTAINER" "$CONTAINER" php -r '
    $c = require getenv("CFG");
    $db = $c["database"] ?? [];
    $mask = static function (string $s): string {
        $n = strlen($s);
        if ($n <= 4) return str_repeat("*", $n);
        return substr($s, 0, 2) . str_repeat("*", max(1, $n - 4)) . substr($s, -2);
    };
    printf("db_host=%s\n", $db["host"] ?? "");
    printf("db_socket=%s\n", $db["socket"] ?? "");
    printf("db_name=%s\n", $db["database"] ?? "");
    printf("db_user=%s\n", $db["username"] ?? "");
    printf("db_pass=%s\n", $mask((string)($db["password"] ?? "")));
    printf("enc_key=%s\n", $mask((string)($c["encryption"]["key"] ?? "")));
' 2>/dev/null || true)"
[ -n "$CONFIG_SUMMARY" ] || die "could not read database configuration from config.php"

echo "$CONFIG_SUMMARY" | sed 's/^/    /'

# -----------------------------------------------------------------------------
# The PHP worker, run inside the container. MODE selects lookup vs reset.
# Inputs arrive via environment variables, never argv.
# -----------------------------------------------------------------------------
read -r -d '' PHP_WORKER <<'PHP' || true
<?php
declare(strict_types=1);

// The application's classes expect this constant (the web entry point defines
// it); without it the password policy check cannot find its word list.
if (!defined('APP_ROOT')) {
    define('APP_ROOT', (string) getenv('APP_ROOT'));
}

$autoload = getenv('APP_ROOT') . '/vendor/autoload.php';
if (is_file($autoload)) {
    require $autoload;
} else {
    spl_autoload_register(static function (string $class): void {
        if (strpos($class, 'Lms\\') === 0) {
            $file = getenv('APP_ROOT') . '/includes/classes/' . str_replace('\\', '/', substr($class, 4)) . '.php';
            if (is_file($file)) {
                require $file;
            }
        }
    });
}

use Lms\Config;
use Lms\Database;
use Lms\Encryption;
use Lms\Auth;

Config::load(getenv('CFG'));

$mode  = getenv('MODE') ?: 'lookup';
$ident = (string) getenv('IDENT');
$kind  = getenv('IDENT_KIND') ?: 'auto';

// Build the WHERE clause according to how the account was identified.
switch ($kind) {
    case 'username': $where = 'username = ?';           $args = [$ident]; break;
    case 'email':    $where = 'email = ?';              $args = [$ident]; break;
    default:         $where = 'username = ? OR email = ?'; $args = [$ident, $ident]; break;
}

$rows = Database::run(
    "SELECT id, username, email, auth_source, is_active, email_verified, totp_enabled
     FROM users WHERE {$where}",
    $args
)->fetchAll();

if (count($rows) === 0) {
    fwrite(STDERR, "no matching account\n");
    exit(3);
}
if (count($rows) > 1) {
    fwrite(STDERR, "the identifier matched more than one account; use -u or -e to disambiguate\n");
    exit(5);
}

$user = $rows[0];

// Report the resolved account so the operator can confirm before committing.
printf("USER_ID=%d\n",        (int) $user['id']);
printf("USERNAME=%s\n",       (string) $user['username']);
printf("EMAIL=%s\n",          (string) $user['email']);
printf("AUTH_SOURCE=%s\n",    (string) $user['auth_source']);
printf("IS_ACTIVE=%d\n",      (int) $user['is_active']);
printf("EMAIL_VERIFIED=%d\n", (int) $user['email_verified']);
printf("TOTP_ENABLED=%d\n",   (int) $user['totp_enabled']);

if ($mode === 'lookup') {
    exit(0);
}

// ----- reset mode --------------------------------------------------------
$password = (string) getenv('NEW_PASS');
if ($password === '') {
    fwrite(STDERR, "empty password\n");
    exit(2);
}

if (getenv('FORCE') !== '1') {
    [$ok, $errors] = Auth::passwordMeetsPolicy($password);
    if (!$ok) {
        fwrite(STDERR, "password does not meet policy:\n  - " . implode("\n  - ", $errors) . "\n");
        exit(4);
    }
}

$hash = Encryption::hashPassword($password);

// Update the credential, clear any lockout counters, and force re-login by
// dropping existing server-side sessions for this account.
Database::run(
    'UPDATE users
        SET password_hash = ?, failed_login_attempts = 0, account_locked_until = NULL
      WHERE id = ?',
    [$hash, (int) $user['id']]
);
// Sign the account out everywhere: moves the "sessions valid after" mark,
// voids emailed reset links and forgets remembered devices.
Auth::revokeSessions((int) $user['id']);

// Best effort audit trail. Never let logging abort the reset.
try {
    Database::run(
        'INSERT INTO audit_log (user_id, action, entity_type, entity_id, ip_address, detail)
         VALUES (?, ?, ?, ?, ?, ?)',
        [(int) $user['id'], 'password_reset_cli', 'user', (int) $user['id'], null,
         'Password reset via pass_reset.sh']
    );
} catch (\Throwable $e) {
    // ignore
}

echo "RESET_OK=1\n";
exit(0);
PHP

run_worker() {
    # run_worker MODE  -> KEY=VALUE lines on stdout
    local mode="$1"
    # "-e NEW_PASS" with no value keeps the password off the command line (ps).
    NEW_PASS="$NEW_PASS" docker exec -i -u www-data \
        -e MODE="$mode" \
        -e CFG="$CFG_IN_CONTAINER" \
        -e APP_ROOT="$APP_ROOT_IN_CONTAINER" \
        -e IDENT="$IDENT" \
        -e IDENT_KIND="$IDENT_KIND" \
        -e NEW_PASS \
        -e FORCE="$FORCE" \
        "$CONTAINER" php -d error_reporting=E_ALL -d display_errors=stderr /dev/stdin <<<"$PHP_WORKER"
}

# -----------------------------------------------------------------------------
# Step 1: resolve the account (lookup only, no changes yet)
# -----------------------------------------------------------------------------
info "Resolving account (${IDENT_KIND}): ${IDENT}"
LOOKUP_OUT="$(run_worker lookup)" || {
    rc=$?
    case "$rc" in
        3) die "no user matches '${IDENT}'";;
        5) die "'${IDENT}' is ambiguous; specify -u USERNAME or -e EMAIL";;
        *) die "lookup failed (exit ${rc})";;
    esac
}

get_field() { echo "$LOOKUP_OUT" | grep -E "^$1=" | head -n1 | cut -d= -f2-; }
R_USERNAME="$(get_field USERNAME)"
R_EMAIL="$(get_field EMAIL)"
R_SOURCE="$(get_field AUTH_SOURCE)"
R_ACTIVE="$(get_field IS_ACTIVE)"
R_VERIFIED="$(get_field EMAIL_VERIFIED)"
R_TOTP="$(get_field TOTP_ENABLED)"

echo
info "Account found:"
printf '    username : %s\n'  "$R_USERNAME"
printf '    email    : %s\n'  "$R_EMAIL"
printf '    source   : %s\n'  "$R_SOURCE"
printf '    active   : %s\n'  "$([ "$R_ACTIVE" = "1" ] && echo yes || echo no)"
printf '    verified : %s\n'  "$([ "$R_VERIFIED" = "1" ] && echo yes || echo no)"
printf '    totp     : %s\n'  "$([ "$R_TOTP" = "1" ] && echo enabled || echo disabled)"

# Warnings only; they do not block the reset.
[ "$R_SOURCE" = "local" ] || echo "note: this is a '${R_SOURCE}' account; a local password may be ignored while SSO is active." >&2
[ "$R_ACTIVE" = "1" ]     || echo "note: the account is inactive and will not be able to sign in until reactivated." >&2
[ "$R_VERIFIED" = "1" ]   || echo "note: the email is unverified; sign-in is blocked until it is verified." >&2

# -----------------------------------------------------------------------------
# Step 2: obtain the new password
# -----------------------------------------------------------------------------
gen_password() {
    # 20 characters, with at least one upper, lower, digit and special.
    local specials='!@#%^*-_=+.'
    local body upper lower digit special all
    body="$(LC_ALL=C tr -dc 'A-Za-z0-9' < /dev/urandom | head -c 16)"
    upper="$(LC_ALL=C tr -dc 'A-Z'      < /dev/urandom | head -c 1)"
    lower="$(LC_ALL=C tr -dc 'a-z'      < /dev/urandom | head -c 1)"
    digit="$(LC_ALL=C tr -dc '0-9'      < /dev/urandom | head -c 1)"
    special="${specials:$(( RANDOM % ${#specials} )):1}"
    all="${body}${upper}${lower}${digit}${special}"
    printf '%s' "$all" | fold -w1 | shuf | tr -d '\n'
}

GENERATED=0
if [ "$READ_STDIN" = "1" ]; then
    IFS= read -r NEW_PASS || true
    [ -n "$NEW_PASS" ] || die "no password received on stdin"
elif [ "$PASS_SUPPLIED" = "1" ]; then
    :  # NEW_PASS already set via -p
elif [ "$GENERATE" = "1" ] || [ -z "$NEW_PASS" ]; then
    NEW_PASS="$(gen_password)"
    GENERATED=1
fi
[ -n "$NEW_PASS" ] || die "no password to set"

# -----------------------------------------------------------------------------
# Step 3: confirm and apply
# -----------------------------------------------------------------------------
echo
if [ "$ASSUME_YES" != "1" ]; then
    printf 'Reset the password for "%s" (%s)? [y/N] ' "$R_USERNAME" "$R_EMAIL"
    read -r answer || true
    case "$answer" in
        y|Y|yes|YES) : ;;
        *) echo "aborted; no changes made."; exit 0 ;;
    esac
fi

info "Applying password reset..."
if RESET_OUT="$(run_worker reset)"; then
    echo
    info "Password reset complete for '${R_USERNAME}'."
    echo "    Active sessions for this account were invalidated."
    if [ "$GENERATED" = "1" ]; then
        echo
        echo "    New password (shown once, store it securely):"
        echo
        printf '        %s\n' "$NEW_PASS"
        echo
    fi
else
    rc=$?
    case "$rc" in
        4) die "the supplied password failed the policy check (use --force to override)";;
        3) die "the account disappeared before the reset could be applied";;
        *) die "the reset failed (exit ${rc})";;
    esac
fi
