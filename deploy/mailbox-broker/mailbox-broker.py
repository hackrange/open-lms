#!/usr/bin/env python3
"""mailbox-broker: create and sync LMS student mailboxes on an iRedMail server.

Runs on the mail server and writes the rows iRedAdmin writes for a new user
(vmail.mailbox and the self-forwarding row in vmail.forwardings).  The LMS
sends a password hash prefixed with its Dovecot scheme, never plain text.

Safety: every write passes check_address() and the row guards:
  * the address must be on MAILBOX_DOMAIN;
  * reserved local parts (postmaster, abuse, noreply, ...) are never touched;
  * a mailbox flagged isadmin or isglobaladmin is never touched;
  * a password must be a hash in a scheme Dovecot verifies;
  * nothing is deleted; a mailbox is only ever disabled.
Give the MySQL account only SELECT on vmail.domain and SELECT, INSERT, UPDATE
on vmail.mailbox and vmail.forwardings (see deploy-mailbox-broker.sh).  Bind to
loopback and publish through nginx with a source-IP allowlist.

Environment:
  MAILBOX_DOMAIN      the only domain this broker manages  (REQUIRED)
  BROKER_TOKEN        shared secret the LMS must send (X-Broker-Token, REQUIRED)
  DB_HOST/DB_PORT     vmail database (default 127.0.0.1:3306)
  DB_NAME             default vmail
  DB_USER/DB_PASSWORD the scoped account described above
  STORAGE_BASE        iRedAdmin storage_base_directory (default /var/vmail/vmail1)
  BROKER_BIND/PORT    where to listen (default 127.0.0.1:7795; iRedMail uses 7790-7791)
  DOVEADM_URL         Dovecot's doveadm HTTP API, loopback only
                      (default http://127.0.0.1:8095/doveadm/v1)
  DOVEADM_API_KEY     its key (doveadm_api_key in lms-doveadm-api.conf); unset
                      means /unread answers that counts are unavailable

/unread asks doveadm only for the "unseen" count of INBOX; the broker never
reads, lists or moves mail.

Author: Tim Rice
"""

import base64
import hashlib
import hmac
import json
import os
import re
import secrets
import sys
import threading
import time
import urllib.request
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

import pymysql

# ---- configuration ---------------------------------------------------------
DOMAIN = os.environ.get("MAILBOX_DOMAIN", "").strip().lower()
BROKER_TOKEN = os.environ.get("BROKER_TOKEN", "")
DB_HOST = os.environ.get("DB_HOST", "127.0.0.1")
DB_PORT = int(os.environ.get("DB_PORT", "3306"))
DB_NAME = os.environ.get("DB_NAME", "vmail")
DB_USER = os.environ.get("DB_USER", "")
DB_PASSWORD = os.environ.get("DB_PASSWORD", "")
STORAGE_BASE = os.environ.get("STORAGE_BASE", "/var/vmail/vmail1").rstrip("/")
BIND = os.environ.get("BROKER_BIND", "127.0.0.1")
PORT = int(os.environ.get("BROKER_PORT", "7795"))
DOVEADM_URL = os.environ.get("DOVEADM_URL", "http://127.0.0.1:8095/doveadm/v1")
DOVEADM_API_KEY = os.environ.get("DOVEADM_API_KEY", "")
MAX_UNREAD = 500

MAX_BATCH = 100
MAX_BODY = 512 * 1024

RESERVED = {
    "abuse", "admin", "administrator", "billing", "contact", "help", "hostmaster",
    "info", "it", "mailer-daemon", "no-reply", "noreply", "postmaster", "root",
    "sales", "security", "support", "webmaster", "hr", "dmarc", "spam", "ham",
}
LOCAL_RE = re.compile(r"^[a-z0-9](?:[a-z0-9.\-]{0,62}[a-z0-9])?$")
# The schemes the LMS hashes with, which Dovecot 2.3 and SOGo 5 both verify.
HASH_RE = re.compile(
    r"^\{(ARGON2ID|ARGON2I)\}\$argon2id?\$v=\d+\$m=\d+,t=\d+,p=\d+\$[A-Za-z0-9+/]+\$[A-Za-z0-9+/]+$"
    r"|^\{BLF-CRYPT\}\$2[aby]\$\d{2}\$[./A-Za-z0-9]{53}$"
)

DB_LOCK = threading.Lock()


def log(msg):
    print(time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()), msg, flush=True)


def db():
    return pymysql.connect(host=DB_HOST, port=DB_PORT, user=DB_USER, password=DB_PASSWORD,
                           database=DB_NAME, charset="utf8mb4", autocommit=False,
                           cursorclass=pymysql.cursors.DictCursor, connect_timeout=10)


def check_address(address):
    """Return the normalized address, or raise ValueError if it is out of scope."""
    address = str(address or "").strip().lower()
    local, sep, dom = address.partition("@")
    if not sep or dom != DOMAIN:
        raise ValueError("address is not on the managed domain")
    if not LOCAL_RE.match(local) or ".." in local:
        raise ValueError("address local part is not allowed")
    if local in RESERVED:
        raise ValueError("address is reserved")
    return address


def unusable_password():
    """An SSHA512 hash of 48 random bytes nobody keeps: the mailbox exists and
    receives mail, but no password signs in to it until the LMS sends one."""
    secret = secrets.token_bytes(48)
    salt = secrets.token_bytes(8)
    digest = hashlib.sha512(secret + salt).digest()
    return "{SSHA512}" + base64.b64encode(digest + salt).decode()


def maildir_path(address):
    """Mirror iRedAdmin's generate_maildir_path() defaults (hashed, domain
    prepended, timestamp appended)."""
    local, _, dom = address.partition("@")
    chars = [local[0], (local[1:2] or "_"), (local[2:3] or "_")]
    chars = ["_" if c in ".~" else c for c in chars]
    stamp = time.strftime("-%Y.%m.%d.%H.%M.%S")
    return "%s/%s/%s/%s/%s%s/" % (dom, chars[0], chars[1], chars[2], local, stamp)


def now_utc():
    return time.strftime("%Y-%m-%d %H:%M:%S", time.gmtime())


def lookup(cur, address):
    cur.execute("SELECT username, name, password, active, isadmin, isglobaladmin "
                "FROM mailbox WHERE username = %s", (address,))
    return cur.fetchone()


def sync_one(cur, item):
    """Apply one desired state.  mode is 'create' (address must be free), 'link'
    or 'update' (it must exist).  Returns a result dict; never raises for bad input."""
    try:
        address = check_address(item.get("address"))
    except ValueError as exc:
        return {"address": str(item.get("address", ""))[:255], "ok": False, "error": str(exc)}

    mode = item.get("mode")
    name = str(item.get("name") or "")[:255]
    active = 1 if item.get("active") else 0
    pw = item.get("password")
    if pw is not None and not HASH_RE.match(str(pw)):
        return {"address": address, "ok": False, "error": "password is not a supported hash"}

    row = lookup(cur, address)
    if row and (row["isadmin"] or row["isglobaladmin"]):
        return {"address": address, "ok": False, "error": "refusing to manage an admin mailbox"}

    if mode == "create":
        if row:
            return {"address": address, "ok": False, "error": "exists"}
        ts = now_utc()
        cur.execute(
            "INSERT INTO mailbox (username, password, name, language, storagebasedirectory, "
            "storagenode, maildir, quota, domain, passwordlastchange, created, modified, active) "
            "VALUES (%s, %s, %s, '', %s, %s, %s, 0, %s, %s, %s, %s, %s)",
            (address, pw or unusable_password(), name,
             STORAGE_BASE.rsplit("/", 1)[0], STORAGE_BASE.rsplit("/", 1)[1],
             maildir_path(address), DOMAIN, ts, ts, ts, active))
        cur.execute(
            "INSERT INTO forwardings (address, forwarding, domain, dest_domain, is_forwarding, active) "
            "VALUES (%s, %s, %s, %s, 1, %s)", (address, address, DOMAIN, DOMAIN, active))
        log("created %s active=%d login=%s" % (address, active, "yes" if pw else "no"))
        return {"address": address, "ok": True, "changed": True, "created": True}

    if mode not in ("link", "update"):
        return {"address": address, "ok": False, "error": "unknown mode"}
    if not row:
        return {"address": address, "ok": False, "error": "missing"}

    # With no hash to send, a mailbox keeps whatever password it has: a linked one
    # its own, a created one the unusable password it was born with.
    sets, args, changed = [], [], []
    if pw is not None and row["password"] != pw:
        sets += ["password = %s", "passwordlastchange = %s"]
        args += [pw, now_utc()]
        changed.append("password")
    if name and row["name"] != name:
        sets.append("name = %s")
        args.append(name)
        changed.append("name")
    if int(row["active"]) != active:
        sets.append("active = %s")
        args.append(active)
        changed.append("active")
    if sets:
        sets.append("modified = %s")
        args.append(now_utc())
        cur.execute("UPDATE mailbox SET " + ", ".join(sets) + " WHERE username = %s AND domain = %s",
                    args + [address, DOMAIN])
        if "active" in changed:
            cur.execute("UPDATE forwardings SET active = %s WHERE address = %s AND forwarding = %s",
                        (active, address, address))
        log("%s %s: %s" % (mode, address, ",".join(changed)))
    return {"address": address, "ok": True, "changed": bool(changed)}


def handle_sync(body):
    items = body.get("mailboxes")
    if not isinstance(items, list) or len(items) > MAX_BATCH:
        return 400, {"error": "mailboxes must be a list of at most %d" % MAX_BATCH}
    results = []
    with DB_LOCK:
        conn = db()
        try:
            with conn.cursor() as cur:
                for item in items:
                    if not isinstance(item, dict):
                        results.append({"ok": False, "error": "bad item"})
                        continue
                    results.append(sync_one(cur, item))
            conn.commit()
        except Exception:
            conn.rollback()
            raise
        finally:
            conn.close()
    return 200, {"results": results}


def handle_lookup(body):
    """Which of these addresses exist, and could the LMS link them?  Answers only
    for the managed domain; never returns a password."""
    addrs = body.get("addresses")
    if not isinstance(addrs, list) or len(addrs) > 500:
        return 400, {"error": "addresses must be a list of at most 500"}
    out = {}
    conn = db()
    try:
        with conn.cursor() as cur:
            for a in addrs:
                try:
                    address = check_address(a)
                except ValueError as exc:
                    out[str(a)[:255]] = {"exists": None, "linkable": False, "error": str(exc)}
                    continue
                row = lookup(cur, address)
                out[address] = {
                    "exists": bool(row),
                    "linkable": bool(row) and not (row["isadmin"] or row["isglobaladmin"]),
                    "name": row["name"] if row else "",
                }
    finally:
        conn.close()
    return 200, {"addresses": out}


def handle_unread(body):
    """Unseen INBOX count for each managed address, in one doveadm request.  A
    mailbox Dovecot cannot open is reported as null."""
    addrs = body.get("addresses")
    if not isinstance(addrs, list) or len(addrs) > MAX_UNREAD:
        return 400, {"error": "addresses must be a list of at most %d" % MAX_UNREAD}
    if not DOVEADM_API_KEY:
        return 503, {"error": "unread counts are not configured"}
    wanted = []
    for a in addrs:
        try:
            wanted.append(check_address(a))
        except ValueError:
            continue
    out = {a: None for a in wanted}
    if not wanted:
        return 200, {"unread": out}
    commands = [["mailboxStatus", {"user": a, "mailboxMask": ["INBOX"], "field": ["unseen"]}, str(i)]
                for i, a in enumerate(wanted)]
    req = urllib.request.Request(
        DOVEADM_URL, data=json.dumps(commands).encode(), method="POST",
        headers={"Content-Type": "application/json",
                 "Authorization": "X-Dovecot-API " + base64.b64encode(DOVEADM_API_KEY.encode()).decode()})
    with urllib.request.urlopen(req, timeout=30) as resp:
        answers = json.loads(resp.read())
    for kind, data, tag in answers:
        if kind != "doveadmResponse" or not tag.isdigit() or int(tag) >= len(wanted):
            continue
        for row in data or []:
            if row.get("mailbox") == "INBOX" and str(row.get("unseen", "")).isdigit():
                out[wanted[int(tag)]] = int(row["unseen"])
    return 200, {"unread": out}


def handle_health():
    conn = db()
    try:
        with conn.cursor() as cur:
            cur.execute("SELECT active FROM domain WHERE domain = %s", (DOMAIN,))
            row = cur.fetchone()
            cur.execute("SELECT COUNT(*) AS n FROM mailbox WHERE domain = %s", (DOMAIN,))
            count = cur.fetchone()["n"]
    finally:
        conn.close()
    return 200, {"ok": bool(row and row["active"]), "domain": DOMAIN, "mailboxes": count}


class Handler(BaseHTTPRequestHandler):
    server_version = "mailbox-broker"

    def log_message(self, fmt, *args):
        pass

    def _send(self, code, data):
        raw = json.dumps(data).encode()
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(raw)))
        self.end_headers()
        self.wfile.write(raw)

    def _authorized(self):
        got = self.headers.get("X-Broker-Token", "")
        return bool(BROKER_TOKEN) and hmac.compare_digest(got.encode(), BROKER_TOKEN.encode())

    def _route(self, method):
        path = self.path.split("?", 1)[0].rstrip("/")
        path = path.rsplit("/", 1)[-1] if "/" in path else path
        if not self._authorized():
            return self._send(403, {"error": "forbidden"})
        try:
            if method == "GET" and path == "health":
                return self._send(*handle_health())
            if method == "POST" and path in ("sync", "lookup", "unread"):
                length = int(self.headers.get("Content-Length") or 0)
                if length <= 0 or length > MAX_BODY:
                    return self._send(413, {"error": "body size"})
                body = json.loads(self.rfile.read(length) or b"{}")
                if not isinstance(body, dict):
                    return self._send(400, {"error": "body must be an object"})
                handler = {"sync": handle_sync, "lookup": handle_lookup, "unread": handle_unread}[path]
                return self._send(*handler(body))
            return self._send(404, {"error": "not found"})
        except (ValueError, json.JSONDecodeError):
            return self._send(400, {"error": "bad request"})
        except Exception as exc:
            log("error on %s: %s" % (path, exc))
            return self._send(500, {"error": "internal error"})

    def do_GET(self):
        self._route("GET")

    def do_POST(self):
        self._route("POST")


def main():
    if not DOMAIN or not BROKER_TOKEN or len(BROKER_TOKEN) < 32 or not DB_USER:
        sys.exit("MAILBOX_DOMAIN, BROKER_TOKEN (32+ chars) and DB_USER are required")
    log("mailbox-broker managing %s on %s:%d" % (DOMAIN, BIND, PORT))
    ThreadingHTTPServer((BIND, PORT), Handler).serve_forever()


if __name__ == "__main__":
    main()
