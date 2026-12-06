#!/usr/bin/env python3
"""pve-broker: prepare, grade and reset Red Hat exam VMs on Proxmox for the LMS.

A small HTTP service that talks to the Proxmox REST API with a scoped API token.

Safety: every action on a VM passes assert_allowed(), which refuses any VMID
that is not a current member of the Proxmox pool(s) in PVE_POOL, and always
refuses the template.  /teardown also requires the VM name to start with
EXAM_PREFIX.  Scope the API token to the same pool, so both the code and
Proxmox must allow an action.

Endpoints: GET /health; POST /provision /start /reset /grade /console /exam
/teardown /seed-pool /seed-status (X-Broker-Token required).

Environment (the PVE_* values may come from the LMS instead, see LMS_CONFIG_URL):
  PVE_HOST            Proxmox host:port           (e.g. pve.local:8006)
  PVE_NODE            Proxmox node name           (e.g. pve1)
  PVE_TOKEN           API token  USER@REALM!ID=SECRET
  PVE_VERIFY_SSL      "1" to verify TLS, else "0".  With LMS_CONFIG_URL the
                      server's "Verify TLS" box in the LMS decides, not this.
  PVE_POOL            pool(s) whose VMs the broker may touch, comma separated (REQUIRED)
  PVE_TEMPLATE_VMID   VMID of the Rocky template to clone (REQUIRED, never modified)
  PVE_ALLOWED_LIST    optional extra VMIDs to allow, comma separated
  PVE_ALLOWED_MIN/MAX VMID range new clones are numbered from (/provision only)
  PVE_SNAPSHOT        baseline snapshot name (default "clean-baseline")
  PVE_STORAGE         storage for clones + data disks       (e.g. local-lvm)
  PVE_BRIDGE          network bridge                        (e.g. vmbr0)
  PVE_CONSOLE_USER/PASS  Proxmox login used for the VGA console
  PVE_GRADE_SUBNET    exam network prefix the grader connects on (e.g. "10.0.20.");
                      when empty, only an address recorded on the hypervisor is graded
  PVE_GRADE_HOSTKEY   "require" (default) grades only a VM with a recorded SSH host
                      key, "auto" checks the key when one is recorded, "off" never checks
  PVE_KNOWN_HOSTS     known hosts file that pins the SSH jump (Proxmox) host for
                      grading and seeding (default /opt/lms-kvm/etc/known_hosts).
                      While the file exists only a key listed in it is accepted;
                      without it the account's own SSH settings apply and a
                      warning is logged on every use.
  PVE_SSH_KEY         SSH identity for the jump (Proxmox) host (default: the
                      account's own identity)
  EXAM_PREFIX         name prefix for cloned exam VMs (default "exam-")
  EXAM_DIR            directory of exam JSON files
  LMS_CONFIG_URL      fetch the Proxmox settings from the LMS (cached on disk)
  BROKER_TOKEN        shared secret the LMS must send (X-Broker-Token)
  BROKER_BIND/PORT    where to listen (default 0.0.0.0:9440).  On the LMS host,
                      bind to the LMS's own Docker network gateway, not 0.0.0.0.
  BROKER_ALLOW_FROM   addresses or CIDRs that may connect, comma separated
                      (default: any).  Others are dropped before any TLS.
  BROKER_TLS_CERT/KEY serve HTTPS with this certificate and key (default: HTTP).
                      The LMS pins the certificate by its SHA-256 fingerprint.

Author: Tim Rice
"""

import hmac
import ipaddress
import json
import os
import re
import ssl
import subprocess
import sys
import threading
import time
import urllib.parse
import urllib.request
import uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

# ---- configuration ---------------------------------------------------------
PVE_HOST = os.environ.get("PVE_HOST", "")
PVE_NODE = os.environ.get("PVE_NODE", "")
PVE_TOKEN = os.environ.get("PVE_TOKEN", "")
PVE_VERIFY_SSL = os.environ.get("PVE_VERIFY_SSL", "1") == "1"
TEMPLATE_VMID = int(os.environ.get("PVE_TEMPLATE_VMID", "0") or 0)
STORAGE = os.environ.get("PVE_STORAGE", "local-lvm")
BRIDGE = os.environ.get("PVE_BRIDGE", "vmbr0")
EXAM_PREFIX = os.environ.get("EXAM_PREFIX", "exam-")
# The broker may only touch VMs in this Proxmox resource pool (minus the template).
PVE_POOL = os.environ.get("PVE_POOL", "")
POOL_TTL = float(os.environ.get("PVE_POOL_TTL", "60"))
# Snapshot every exam VM is rolled back to at start and after grading.
SNAPSHOT = os.environ.get("PVE_SNAPSHOT", "clean-baseline")
EXAM_DIR = os.environ.get("EXAM_DIR", "/opt/lms-kvm/exams")
GRADER_KEY = os.environ.get("GRADER_KEY", "/opt/lms-kvm/etc/grader_key")
GRADE_EXAM = os.environ.get("GRADE_EXAM", "/opt/lms-kvm/bin/grade-exam")
GRADER_USER = os.environ.get("GRADER_USER", "student")
# SSH jump host for grading, e.g. root@pve1.example.com:22.
GRADER_JUMP = os.environ.get("GRADER_JUMP", "")
# Pinned host key and identity for that host.  Both end up on ssh command lines.
PVE_KNOWN_HOSTS = os.environ.get("PVE_KNOWN_HOSTS", "/opt/lms-kvm/etc/known_hosts")
PVE_SSH_KEY = os.environ.get("PVE_SSH_KEY", "")
# Exam LAN prefix (e.g. "10.0.20."); grading never uses an address outside it.
# Empty: an address reported by the guest is never used.
GRADE_SUBNET = os.environ.get("PVE_GRADE_SUBNET", "").strip()
if GRADE_SUBNET and not GRADE_SUBNET.endswith("."):
    GRADE_SUBNET += "."   # "10.20.20" must not also match 10.20.200.x
# SSH host key check when grading: "require" refuses to grade without a recorded
# key, "auto" checks when one is recorded, "off" never checks.
GRADE_HOSTKEY = os.environ.get("PVE_GRADE_HOSTKEY", "require").strip().lower()
if GRADE_HOSTKEY not in ("auto", "require", "off"):
    GRADE_HOSTKEY = "require"
# Console login: vncwebsocket rejects API tokens, so use a low-privilege
# PVE-realm user.  Its ticket cookie must never reach the browser.
CONSOLE_USER = os.environ.get("PVE_CONSOLE_USER", "lms@pve")
CONSOLE_PASS = os.environ.get("PVE_CONSOLE_PASS", "")
# Reboot before grading so only persistent changes count.
GRADE_REBOOT = os.environ.get("GRADE_REBOOT", "1") == "1"
BROKER_TOKEN = os.environ.get("BROKER_TOKEN", "")
BIND = os.environ.get("BROKER_BIND", "0.0.0.0")
PORT = int(os.environ.get("BROKER_PORT", "9440"))
TLS_CERT = os.environ.get("BROKER_TLS_CERT", "")
TLS_KEY = os.environ.get("BROKER_TLS_KEY", "")


def _parse_allow_from(raw):
    nets = []
    for item in re.split(r"[\s,]+", raw.strip()):
        if not item:
            continue
        try:
            nets.append(ipaddress.ip_network(item, strict=False))
        except ValueError:
            # Fail closed: a typo must not leave the broker open to everyone.
            sys.stderr.write(f"[pve-broker] BROKER_ALLOW_FROM: '{item}' is not an address or CIDR\n")
            sys.exit(2)
    return nets


ALLOW_FROM = _parse_allow_from(os.environ.get("BROKER_ALLOW_FROM", ""))

# Optional: fetch the Proxmox config from the LMS (authenticated by BROKER_TOKEN)
# instead of the env.  Fallbacks: the cached copy, then env values.
LMS_CONFIG_URL = os.environ.get("LMS_CONFIG_URL", "")
LMS_CONFIG_TTL = float(os.environ.get("LMS_CONFIG_TTL", "60"))

# Last-good copy on disk, so a restart survives an unreachable LMS.  Holds the
# API token and console password: 0600 in a 0700 directory.
LMS_CONFIG_CACHE = os.environ.get(
    "LMS_CONFIG_CACHE", "/var/lib/lms-pve-broker/config.json")


def save_lms_config(d):
    """Persist a good config for the next start.  Best-effort and never fatal."""
    if not LMS_CONFIG_CACHE:
        return
    try:
        os.makedirs(os.path.dirname(LMS_CONFIG_CACHE), mode=0o700, exist_ok=True)
        tmp = LMS_CONFIG_CACHE + ".tmp"
        fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
        with os.fdopen(fd, "w") as f:
            json.dump(d, f)
        os.replace(tmp, LMS_CONFIG_CACHE)
    except Exception as e:
        sys.stderr.write(f"[pve-broker] WARNING: could not cache LMS config: {e}\n")


def load_cached_config():
    """The last good config from disk, or None if there is not a usable one."""
    if not LMS_CONFIG_CACHE:
        return None
    try:
        with open(LMS_CONFIG_CACHE) as f:
            d = json.load(f)
        return d if isinstance(d, dict) and d.get("pve_host") else None
    except FileNotFoundError:
        return None
    except Exception as e:
        sys.stderr.write(f"[pve-broker] WARNING: cached LMS config unreadable: {e}\n")
        return None


def fetch_lms_config():
    """This broker's Proxmox config from the LMS, or None on any failure."""
    if not LMS_CONFIG_URL or not BROKER_TOKEN:
        return None
    try:
        req = urllib.request.Request(LMS_CONFIG_URL, method="GET")
        req.add_header("X-Broker-Token", BROKER_TOKEN)
        with urllib.request.urlopen(req, timeout=15) as r:
            d = json.loads(r.read().decode())
        return d if isinstance(d, dict) and d.get("ok") else None
    except Exception as e:
        sys.stderr.write(f"[pve-broker] LMS config fetch failed: {e}\n")
        return None


# Pool and snapshot names reach the seed script's commands on the Proxmox host.
_POOL_RE = re.compile(r"[A-Za-z0-9][A-Za-z0-9_.-]{0,60}")
_SNAPSHOT_RE = re.compile(r"[A-Za-z][A-Za-z0-9_-]{1,39}")


def valid_pools(raw) -> bool:
    """True for one pool name or several separated by commas."""
    names = [p.strip(" ") for p in str(raw).split(",")]
    return len(str(raw)) <= 250 and all(_POOL_RE.fullmatch(n) for n in names)


def valid_snapshot(raw) -> bool:
    return bool(_SNAPSHOT_RE.fullmatch(str(raw)))


def apply_lms_config(d):
    """Override the Proxmox globals from an LMS config dict (only non-empty keys)."""
    global PVE_HOST, PVE_NODE, PVE_TOKEN, PVE_VERIFY_SSL, TEMPLATE_VMID, PVE_POOL, SNAPSHOT
    global CONSOLE_USER, CONSOLE_PASS
    # A pool or snapshot that is not a plain name is dropped; the value in use stays.
    for key, ok in (("pool", valid_pools), ("snapshot", valid_snapshot)):
        if d.get(key) and not ok(d[key]):
            sys.stderr.write(f"[pve-broker] WARNING: ignoring the {key} sent by the LMS: not a valid Proxmox name\n")
            d = {k: v for k, v in d.items() if k != key}
    if d.get("pve_host"):      PVE_HOST = str(d["pve_host"])
    if d.get("pve_node"):      PVE_NODE = str(d["pve_node"])
    if d.get("pve_token"):     PVE_TOKEN = str(d["pve_token"])
    if d.get("pool"):          PVE_POOL = str(d["pool"])
    if d.get("template_vmid"): TEMPLATE_VMID = int(d["template_vmid"])
    if d.get("snapshot"):      SNAPSHOT = str(d["snapshot"])
    if d.get("console_user"):  CONSOLE_USER = str(d["console_user"])
    if d.get("console_pass"):  CONSOLE_PASS = str(d["console_pass"])
    PVE_VERIFY_SSL = bool(d.get("verify_ssl"))


if LMS_CONFIG_URL:
    _c = fetch_lms_config()
    if _c:
        apply_lms_config(_c)
        save_lms_config(_c)
        sys.stderr.write(f"[pve-broker] loaded Proxmox config from LMS for node '{_c.get('name')}'\n")
    else:
        # Cached config, then env values; the refresh loop keeps retrying the LMS.
        _cached = load_cached_config()
        if _cached:
            apply_lms_config(_cached)
            sys.stderr.write(
                "[pve-broker] WARNING: LMS config fetch failed; running on the cached "
                f"config for node '{_cached.get('name')}' and retrying every "
                f"{int(LMS_CONFIG_TTL)}s\n")
        elif PVE_HOST:
            sys.stderr.write("[pve-broker] WARNING: LMS config fetch failed; using env values\n")
        else:
            sys.stderr.write(
                "[pve-broker] FATAL: LMS config fetch failed, no cached config at "
                f"{LMS_CONFIG_CACHE}, and no env fallback set\n")
            sys.exit(1)

_min = os.environ.get("PVE_ALLOWED_MIN", "")
_max = os.environ.get("PVE_ALLOWED_MAX", "")
# Optional explicit VMID allowlist (comma-separated), added to the range.
_list = os.environ.get("PVE_ALLOWED_LIST", "")


class Denied(Exception):
    """Raised when an operation targets a VMID outside the allowlist."""


def _startup_checks():
    problems = []
    for name, val in [("PVE_HOST", PVE_HOST), ("PVE_NODE", PVE_NODE),
                      ("PVE_TOKEN", PVE_TOKEN), ("BROKER_TOKEN", BROKER_TOKEN)]:
        if not val:
            problems.append(f"{name} is not set")
    # MIN/MAX only matter to the clone model; unset means an empty range.
    if not PVE_POOL:
        problems.append("PVE_POOL is REQUIRED (the Proxmox resource pool whose "
                        "member VMs the broker is allowed to touch) -- set it in "
                        "the env or in the LMS pve_nodes row")
    elif not valid_pools(PVE_POOL):
        problems.append("PVE_POOL is not a Proxmox pool name (or several, comma separated)")
    if not valid_snapshot(SNAPSHOT):
        problems.append("PVE_SNAPSHOT is not a Proxmox snapshot name")
    if not TEMPLATE_VMID:
        problems.append("PVE_TEMPLATE_VMID is not set (env or LMS pve_nodes row)")
    if problems:
        for p in problems:
            sys.stderr.write(f"FATAL: {p}\n")
        sys.exit(1)
    lo, hi = int(_min or 0), int(_max or 0)
    if lo > hi:
        sys.stderr.write("FATAL: PVE_ALLOWED_MIN > PVE_ALLOWED_MAX\n")
        sys.exit(1)
    try:
        allow = {int(x) for x in _list.replace(",", " ").split() if x.strip()}
    except ValueError:
        sys.stderr.write("FATAL: PVE_ALLOWED_LIST must be comma/space-separated VMIDs\n")
        sys.exit(1)
    # The template must be outside the allowed range and list.
    if lo <= TEMPLATE_VMID <= hi or TEMPLATE_VMID in allow:
        sys.stderr.write(f"FATAL: template VMID {TEMPLATE_VMID} is INSIDE the "
                         f"allowed set; move it out so it cannot be "
                         f"modified or destroyed.\n")
        sys.exit(1)
    if not PVE_VERIFY_SSL:
        sys.stderr.write("WARNING: PVE TLS verification is OFF (PVE_VERIFY_SSL=0).\n")
    return lo, hi, allow


ALLOWED_MIN, ALLOWED_MAX, ALLOWED_SET = _startup_checks()

# Pool member VMIDs, refreshed every POOL_TTL seconds.
_pool_cache = {"t": 0.0, "vmids": frozenset()}


def pool_vmids(fresh: bool = False) -> frozenset:
    """VMIDs the broker may touch: qemu members of PVE_POOL, minus the template.

    fresh=True reads Proxmox now and raises if it cannot (fail closed); without
    it a cached copy may be returned, for the status listing only."""
    if not PVE_POOL:
        return frozenset()
    now = time.monotonic()
    if not fresh and now - _pool_cache["t"] < POOL_TTL and _pool_cache["t"] > 0:
        return _pool_cache["vmids"]
    # PVE_POOL may list several pools, comma separated; the union is allowed.
    pools = [p.strip() for p in PVE_POOL.split(",") if p.strip()]
    try:
        vmids = set()
        for pool in pools:
            data = pve("GET", f"/pools/{urllib.parse.quote(pool)}") or {}
            members = data.get("members", []) if isinstance(data, dict) else []
            for m in members:
                if (m.get("type") == "qemu" and not m.get("template")
                        and "vmid" in m and int(m["vmid"]) != TEMPLATE_VMID):
                    vmids.add(int(m["vmid"]))
        vmids = frozenset(vmids)
        # An empty pool is an answer too: it replaces what was known before.
        _pool_cache["t"] = now
        _pool_cache["vmids"] = vmids
        return vmids
    except Exception as e:
        sys.stderr.write(f"[pve-broker] WARNING: pool membership refresh failed: {e}\n")
        if fresh:
            raise Denied("could not confirm the VM is still in the pool (Proxmox did not answer); refusing.")
        # Status listing only: drop the stale list.
        _pool_cache["t"] = 0.0
        _pool_cache["vmids"] = frozenset()
        return frozenset()


def assert_allowed(vmid: int):
    """The gate for every action on a VM: the VMID must be in the Proxmox pool
    or PVE_ALLOWED_LIST, and never the template."""
    vmid = int(vmid)
    if vmid == TEMPLATE_VMID:
        raise Denied(f"VMID {vmid} is the template; refusing to modify it.")
    if vmid in ALLOWED_SET or vmid in pool_vmids(fresh=True):
        return
    raise Denied(f"VMID {vmid} is not a member of the '{PVE_POOL}' pool; refusing.")


# ---- Proxmox API helpers ---------------------------------------------------
def _ctx():
    if PVE_VERIFY_SSL:
        return ssl.create_default_context()
    c = ssl.create_default_context()
    c.check_hostname = False
    c.verify_mode = ssl.CERT_NONE
    return c


def pve(method: str, path: str, data: dict = None):
    url = f"https://{PVE_HOST}/api2/json{path}"
    body = urllib.parse.urlencode(data).encode() if data else None
    req = urllib.request.Request(url, data=body, method=method)
    req.add_header("Authorization", f"PVEAPIToken={PVE_TOKEN}")
    with urllib.request.urlopen(req, context=_ctx(), timeout=30) as r:
        return json.loads(r.read().decode()).get("data")


def pve_ticket():
    """Log in as the console user and return (ticket, csrf); vncwebsocket needs a
    login ticket, not the API token."""
    url = f"https://{PVE_HOST}/api2/json/access/ticket"
    body = urllib.parse.urlencode({"username": CONSOLE_USER,
                                   "password": CONSOLE_PASS}).encode()
    req = urllib.request.Request(url, data=body, method="POST")
    with urllib.request.urlopen(req, context=_ctx(), timeout=30) as r:
        d = json.loads(r.read().decode()).get("data") or {}
    if not d.get("ticket"):
        raise RuntimeError("console login failed (check PVE_CONSOLE_USER/PASS)")
    return d["ticket"], d.get("CSRFPreventionToken", "")


def pve_ticketed(method: str, path: str, data: dict, ticket: str, csrf: str):
    """Call the Proxmox API with a login ticket cookie, so the console belongs to
    the user the WS proxy authenticates as."""
    url = f"https://{PVE_HOST}/api2/json{path}"
    body = urllib.parse.urlencode(data).encode() if data else None
    req = urllib.request.Request(url, data=body, method=method)
    req.add_header("Cookie", f"PVEAuthCookie={ticket}")
    if csrf:
        req.add_header("CSRFPreventionToken", csrf)
    with urllib.request.urlopen(req, context=_ctx(), timeout=30) as r:
        return json.loads(r.read().decode()).get("data")


def wait_task(upid: str, timeout=180):
    """Proxmox mutating calls return a task UPID; wait for it to finish."""
    if not upid:
        return
    deadline = time.time() + timeout
    while time.time() < deadline:
        st = pve("GET", f"/nodes/{PVE_NODE}/tasks/{urllib.parse.quote(upid, safe='')}/status")
        if st and st.get("status") == "stopped":
            if st.get("exitstatus") not in ("OK", None):
                raise RuntimeError(f"proxmox task failed: {st.get('exitstatus')}")
            return
        time.sleep(2)
    raise TimeoutError("proxmox task did not finish in time")


def vm_exists(vmid: int) -> bool:
    try:
        pve("GET", f"/nodes/{PVE_NODE}/qemu/{vmid}/config")
        return True
    except urllib.error.HTTPError as e:
        if e.code in (400, 404, 500):
            return False
        raise


def visible_vmids() -> frozenset:
    """Every VMID (VM or container) the API token can see.  Raises when Proxmox
    does not answer."""
    data = pve("GET", "/cluster/resources?type=vm") or []
    return frozenset(int(r["vmid"]) for r in data if "vmid" in r)


def allocate_vmid() -> int:
    """Return the first free VMID in PVE_ALLOWED_MIN..MAX (never /cluster/nextid)."""
    for vmid in range(ALLOWED_MIN, ALLOWED_MAX + 1):
        if not vm_exists(vmid):
            return vmid
    raise RuntimeError("no free VMID in the allowed range; too many active exams")


def vm_name(vmid: int) -> str:
    cfg = pve("GET", f"/nodes/{PVE_NODE}/qemu/{vmid}/config")
    return (cfg or {}).get("name", "")


# ---- provisioning ----------------------------------------------------------
def load_exam(exam_id: str) -> dict:
    safe = "".join(c for c in exam_id if c.isalnum() or c in "-_")
    with open(os.path.join(EXAM_DIR, f"{safe}.json")) as f:
        return json.load(f)


def rand_pw(n=12) -> str:
    import secrets
    import string
    alphabet = string.ascii_letters + string.digits
    return "".join(secrets.choice(alphabet) for _ in range(n))


def grader_pubkey() -> str:
    path = os.environ.get("GRADER_PUBKEY", "/opt/lms-kvm/etc/grader_key.pub")
    with open(path) as f:
        return f.read().strip()


def provision(exam_id: str) -> dict:
    exam = load_exam(exam_id)
    vmid = allocate_vmid()
    assert_allowed(vmid)                      # gate before we create anything
    name = f"{EXAM_PREFIX}{exam_id}-{vmid}"
    student_pw = rand_pw()

    # 1. linked clone from the read-only template
    upid = pve("POST", f"/nodes/{PVE_NODE}/qemu/{TEMPLATE_VMID}/clone",
               {"newid": vmid, "name": name, "full": 0, "target": PVE_NODE})
    wait_task(upid)
    assert_allowed(vmid)                      # gate again before configuring

    # 2. cloud-init: student login (+ sudo via template), grader key, DHCP
    keys = grader_pubkey()
    cfg = {
        "ciuser": "student",
        "cipassword": student_pw,
        "sshkeys": urllib.parse.quote(keys + "\n", safe=""),
        "ipconfig0": "ip=dhcp",
        "agent": "1",
    }
    # 3. data disks the exam needs (scsi1, scsi2, ... sized in GiB)
    n_disks = int(exam.get("data_disks", 0))
    size = int(exam.get("data_size_gb", 2))
    for idx in range(1, n_disks + 1):
        cfg[f"scsi{idx}"] = f"{STORAGE}:{size}"
    pve("POST", f"/nodes/{PVE_NODE}/qemu/{vmid}/config", cfg)

    # 4. start it
    assert_allowed(vmid)
    upid = pve("POST", f"/nodes/{PVE_NODE}/qemu/{vmid}/status/start", {})
    wait_task(upid)

    # 5. wait for the guest agent to report an IP
    ip = ""
    for _ in range(40):
        try:
            data = pve("GET", f"/nodes/{PVE_NODE}/qemu/{vmid}/agent/network-get-interfaces")
            for iface in (data or {}).get("result", []):
                if iface.get("name") == "lo":
                    continue
                for a in iface.get("ip-addresses", []):
                    ipa = a.get("ip-address", "")
                    if a.get("ip-address-type") == "ipv4" and not ipa.startswith("127."):
                        ip = ipa
            if ip:
                break
        except Exception:
            pass
        time.sleep(3)

    return {
        "vmid": vmid, "name": name, "ip": ip,
        "student_user": "student", "student_pass": student_pw,
        "grader_user": "student", "exam": exam_id,
        "time_limit_minutes": exam.get("time_limit_minutes", 0),
        "ready": bool(ip),
    }


def vm_ip(vmid: int) -> str:
    """The VM's IPv4 from the guest agent, preferring PVE_GRADE_SUBNET when set."""
    try:
        data = pve("GET", f"/nodes/{PVE_NODE}/qemu/{vmid}/agent/network-get-interfaces")
    except Exception:
        return ""
    first = ""
    for iface in (data or {}).get("result", []):
        if iface.get("name") == "lo":
            continue
        for a in iface.get("ip-addresses", []):
            ipa = a.get("ip-address", "")
            if a.get("ip-address-type") != "ipv4" or ipa.startswith("127."):
                continue
            if GRADE_SUBNET and ipa.startswith(GRADE_SUBNET):
                return ipa
            if not first:
                first = ipa
    return first


_HOSTKEY_RE = re.compile(r"(ssh-ed25519|ecdsa-sha2-nistp256|ssh-rsa) [A-Za-z0-9+/]{40,800}={0,2}")


def vm_recorded(vmid: int) -> tuple:
    """The VM's (ip, hostkey) as the hypervisor holds them: cloud-init ipconfig0
    and the "lms-hostkey:" line in the VM notes.  Each is "" when not recorded."""
    try:
        cfg = pve("GET", f"/nodes/{PVE_NODE}/qemu/{vmid}/config") or {}
    except Exception:
        return "", ""
    ip = ""
    m = re.search(r"(?:^|,)ip=([0-9.]+)/", str(cfg.get("ipconfig0", "")))
    if m:
        try:
            ip = str(ipaddress.IPv4Address(m.group(1)))
        except ValueError:
            ip = ""
    key = ""
    for line in urllib.parse.unquote(str(cfg.get("description", ""))).splitlines():
        line = line.strip()
        if line.startswith("lms-hostkey:"):
            cand = line[len("lms-hostkey:"):].strip()
            if _HOSTKEY_RE.fullmatch(cand):
                key = cand
    return ip, key


def grade_target(vmid: int) -> tuple:
    """Where to grade and the host key to require.  The guest agent's address is
    used only when no static one is recorded, and never outside the exam network."""
    ip, key = vm_recorded(vmid)
    if not ip:
        # Only the guest can say; that is trusted no further than the exam network.
        if not GRADE_SUBNET:
            raise RuntimeError("no static address is recorded for this VM and PVE_GRADE_SUBNET "
                               "is not set; refusing an address reported by the VM itself")
        ip = vm_ip(vmid)
    if not ip:
        raise RuntimeError("could not determine the VM's IP (guest agent up?)")
    try:
        addr = ipaddress.IPv4Address(ip)
    except ValueError:
        raise RuntimeError("the VM's address is not an IPv4 address")
    if addr.is_loopback or addr.is_link_local or addr.is_multicast or addr.is_unspecified:
        raise RuntimeError("the VM's address is not a usable exam address")
    if GRADE_SUBNET and not str(addr).startswith(GRADE_SUBNET):
        raise RuntimeError("the VM's address is outside the exam network")
    if GRADE_HOSTKEY == "off":
        key = ""
    elif not key and GRADE_HOSTKEY == "require":
        raise RuntimeError("no SSH host key is recorded for this VM; seed it again to record one, "
                           "or set PVE_GRADE_HOSTKEY=auto to grade without the check")
    return str(addr), key


_PATH_RE = re.compile(r"/[A-Za-z0-9_./-]{1,254}")


def pinned_known_hosts(use: str) -> str:
    """The known hosts file that pins the jump host, or "" (with a warning in the
    log) when there is none and the account's own SSH settings apply."""
    path = PVE_KNOWN_HOSTS
    if _PATH_RE.fullmatch(path):
        try:
            if os.path.getsize(path) > 0:
                return path
        except OSError:
            pass
    sys.stderr.write(f"[pve-broker] WARNING: {use}: the SSH key of the jump host is not pinned "
                     f"(no known hosts file at PVE_KNOWN_HOSTS); record it to pin it\n")
    return ""


def jump_identity() -> str:
    """PVE_SSH_KEY when it names a key file; raises when it is set to anything else."""
    if not PVE_SSH_KEY:
        return ""
    if not _PATH_RE.fullmatch(PVE_SSH_KEY) or not os.path.isfile(PVE_SSH_KEY):
        raise RuntimeError("PVE_SSH_KEY does not name a key file")
    return PVE_SSH_KEY


def grade(vmid: int, exam_id: str) -> dict:
    """Score a running exam VM by running grade-exam against it over SSH."""
    assert_allowed(vmid)
    ip, hostkey = grade_target(vmid)
    safe = "".join(c for c in exam_id if c.isalnum() or c in "-_")
    exam_path = os.path.join(EXAM_DIR, f"{safe}.json")
    import subprocess
    cmd = [GRADE_EXAM, "--target", ip, "--key", GRADER_KEY,
           "--user", GRADER_USER, "--exam", exam_path]
    if GRADER_JUMP:
        cmd += ["--jump", GRADER_JUMP]
        known = pinned_known_hosts("grading")
        if known:
            cmd += ["--jump-known-hosts", known]
            if jump_identity():
                cmd += ["--jump-key", jump_identity()]
    if hostkey:
        cmd += ["--hostkey", hostkey]
    else:
        # Reached only when PVE_GRADE_HOSTKEY is "auto" or "off".
        cmd += ["--no-hostkey"]
    if GRADE_REBOOT:
        cmd += ["--reboot"]
    out = subprocess.run(cmd, capture_output=True, text=True, timeout=600)
    if out.returncode != 0:
        raise RuntimeError(f"grader failed: {out.stderr.strip()[-400:]}")
    return json.loads(out.stdout)


def console(vmid: int) -> dict:
    """Open a VGA (noVNC) console session: returns the vncproxy port and ticket,
    plus the login cookie for the WS proxy.  Never send that cookie to the browser."""
    vmid = int(vmid)
    assert_allowed(vmid)
    ticket, csrf = pve_ticket()
    data = pve_ticketed("POST", f"/nodes/{PVE_NODE}/qemu/{vmid}/vncproxy",
                        {"websocket": 1}, ticket, csrf)
    return {
        "node": PVE_NODE, "vmid": vmid, "pve_host": PVE_HOST,
        "port": data["port"], "vncticket": data["ticket"],
        "cookie": ticket,
    }


def public_exam(exam_id: str) -> dict:
    """The student-safe view of an exam: title, timing, tasks and points, without
    the grading `check` scripts."""
    safe = "".join(c for c in exam_id if c.isalnum() or c in "-_")
    with open(os.path.join(EXAM_DIR, f"{safe}.json")) as f:
        ex = json.load(f)
    tasks = [{"id": t.get("id"), "title": t.get("title"),
              "points": int(t.get("points", 0)), "instructions": t.get("instructions", "")}
             for t in ex.get("tasks", [])]
    return {
        "id": ex.get("id"), "title": ex.get("title"),
        "description": ex.get("description", ""),
        "time_limit_minutes": int(ex.get("time_limit_minutes", 0)),
        "pass_percent": int(ex.get("pass_percent", 70)),
        "points_total": sum(t["points"] for t in tasks),
        "task_count": len(tasks),
        "tasks": tasks,
    }


def teardown(vmid: int) -> dict:
    vmid = int(vmid)
    assert_allowed(vmid)                              # gate 1: allowlist range
    name = vm_name(vmid)
    if not name.startswith(EXAM_PREFIX):              # gate 2: we made this VM
        raise Denied(f"VMID {vmid} name '{name}' lacks prefix '{EXAM_PREFIX}'; "
                     f"refusing to destroy something this broker did not create.")
    try:
        wait_task(pve("POST", f"/nodes/{PVE_NODE}/qemu/{vmid}/status/stop", {}))
    except Exception:
        pass
    upid = pve("DELETE", f"/nodes/{PVE_NODE}/qemu/{vmid}?purge=1&destroy-unreferenced-disks=1")
    wait_task(upid)
    return {"vmid": vmid, "destroyed": True}


# --- pooled snapshot-revert lifecycle ---------------------------------------
# A fixed pool of pre-built VMs: start = roll back to the baseline snapshot and
# boot; cleanup = roll back and stop.
def snapshot_rollback(vmid: int, snap: str):
    assert_allowed(vmid)
    upid = pve("POST", f"/nodes/{PVE_NODE}/qemu/{vmid}/snapshot/{urllib.parse.quote(snap)}/rollback", {})
    wait_task(upid, timeout=300)


def vm_start(vmid: int):
    assert_allowed(vmid)
    wait_task(pve("POST", f"/nodes/{PVE_NODE}/qemu/{vmid}/status/start", {}))


def vm_stop(vmid: int):
    assert_allowed(vmid)
    try:
        wait_task(pve("POST", f"/nodes/{PVE_NODE}/qemu/{vmid}/status/stop", {}))
    except Exception:
        pass


def start_exam(vmid: int, wait_ip: bool = True) -> dict:
    """Begin a session on a pooled VM: stop it, revert to the baseline snapshot and
    start it.  The IP wait is best-effort; wait_ip=false skips it."""
    vmid = int(vmid)
    vm_stop(vmid)                         # rollback needs the VM stopped
    snapshot_rollback(vmid, SNAPSHOT)     # back to the non-destructive baseline
    vm_start(vmid)
    ip = ""
    for _ in range(50 if wait_ip else 1):
        ip = vm_ip(vmid)
        if ip:
            break
        time.sleep(4)
    return {"vmid": vmid, "ip": ip, "snapshot": SNAPSHOT, "ready": True}


def reset_exam(vmid: int) -> dict:
    """Stop the VM, revert it to the baseline snapshot and leave it stopped."""
    vmid = int(vmid)
    vm_stop(vmid)                         # stop first (disk-only snapshot)
    snapshot_rollback(vmid, SNAPSHOT)
    return {"vmid": vmid, "reset_to": SNAPSHOT, "stopped": True}


# ---- GUI-driven pool seeding -----------------------------------------------
# Runs seed-pool-vm.sh in a background thread; progress is polled via /seed-status.
SEED_SCRIPT = os.environ.get("SEED_SCRIPT", "/opt/lms-kvm/bin/seed-pool-vm.sh")
SEED_STORAGE = os.environ.get("SEED_STORAGE", "") or STORAGE
_seed_jobs = {}   # job_id -> {"vms": {vmid: status}, "log": {vmid: tail}, "done": bool}


def _seed_env():
    env = dict(os.environ)
    if GRADER_JUMP:
        # "user@host:port" or just "user@host" (port 22).
        tgt, sep, port = GRADER_JUMP.rpartition(":")
        if not sep or not port.isdigit():
            tgt, port = GRADER_JUMP, "22"
        if tgt:
            env["PVE_SSH_TARGET"] = tgt
            env["PVE_SSH_PORT"] = port or "22"
        env["GRADER_JUMP"] = GRADER_JUMP
    env["POOL"] = PVE_POOL
    env["SNAPSHOT"] = SNAPSHOT
    env["TEMPLATE_VMID"] = str(TEMPLATE_VMID)
    env["GRADER_KEY"] = GRADER_KEY
    env["STORAGE"] = SEED_STORAGE
    # The seed script pins the host itself while the file exists.
    env["PVE_KNOWN_HOSTS"] = PVE_KNOWN_HOSTS
    pinned_known_hosts("seeding")
    if jump_identity():
        env["PVE_SSH_KEY"] = jump_identity()
    else:
        env.pop("PVE_SSH_KEY", None)
    return env


def _run_seed_job(job_id, specs):
    job = _seed_jobs[job_id]
    try:
        env = _seed_env()
    except Exception as e:
        for s in specs:
            job["vms"][int(s["vmid"])] = "failed"
            job["log"][int(s["vmid"])] = str(e)[-400:]
        job["done"] = True
        return
    for s in specs:
        vmid = int(s["vmid"])
        job["vms"][vmid] = "running"
        try:
            r = subprocess.run([SEED_SCRIPT, str(vmid), str(s["name"]), str(s["ip"])],
                               env=env, capture_output=True, text=True, timeout=1800)
            job["vms"][vmid] = "done" if r.returncode == 0 else "failed"
            if r.returncode != 0:
                job["log"][vmid] = (r.stderr or r.stdout or "")[-400:]
        except Exception as e:
            job["vms"][vmid] = "failed"
            job["log"][vmid] = str(e)[-400:]
    job["done"] = True


_SEED_NAME_RE = re.compile(r"[a-z][a-z0-9-]{0,30}")


def _clean_seed_spec(s) -> dict:
    """Validate one VM spec for the seed script: numeric VMID, hostname-style
    name, literal IPv4.  The script runs them in ssh commands as root.
    """
    vmid = int(s["vmid"])
    if not 100 <= vmid <= 999999999:
        raise ValueError(f"VMID {vmid} is out of range")
    name = str(s["name"])
    if not _SEED_NAME_RE.fullmatch(name):
        raise ValueError("VM name must be lowercase letters, digits and dashes")
    ip = ipaddress.IPv4Address(str(s["ip"]))
    if not ip.is_private or ip.is_loopback or ip.is_link_local:
        raise ValueError(f"{ip} is not an address on a private lab network")
    return {"vmid": vmid, "name": name, "ip": str(ip)}


def seed_pool(payload) -> dict:
    specs = payload.get("specs") or []
    if not specs:
        raise ValueError("no VM specs given")
    if not isinstance(specs, list) or len(specs) > 50:
        raise ValueError("specs must be a list of at most 50 VMs")
    specs = [_clean_seed_spec(s) for s in specs]
    if not os.path.exists(SEED_SCRIPT):
        raise RuntimeError(f"seed script not found at {SEED_SCRIPT}")
    if not valid_pools(PVE_POOL) or not valid_snapshot(SNAPSHOT):
        raise ValueError("the configured pool or snapshot is not a valid Proxmox name")
    # Seeding refreshes an existing VM, so one outside the pool must not be named.
    members = pool_vmids(fresh=True)
    visible = visible_vmids()
    for s in specs:
        if s["vmid"] == TEMPLATE_VMID:
            raise Denied(f"VMID {s['vmid']} is the template; refusing to seed over it.")
        if s["vmid"] in visible and s["vmid"] not in members:
            raise Denied(f"VMID {s['vmid']} already exists and is not a member of the "
                         f"'{PVE_POOL}' pool; refusing to seed over it.")
    job_id = uuid.uuid4().hex[:12]
    _seed_jobs[job_id] = {"vms": {int(s["vmid"]): "pending" for s in specs}, "log": {}, "done": False}
    threading.Thread(target=_run_seed_job, args=(job_id, specs), daemon=True).start()
    return {"job_id": job_id, "count": len(specs)}


def seed_status(payload) -> dict:
    job = _seed_jobs.get(str(payload.get("job_id", "")))
    if not job:
        return {"error": "no such job"}
    return {"vms": {str(k): v for k, v in job["vms"].items()},
            "log": {str(k): v for k, v in job["log"].items()},
            "done": job["done"]}


# ---- HTTP surface ----------------------------------------------------------
class Handler(BaseHTTPRequestHandler):
    def _send(self, code, obj):
        body = json.dumps(obj).encode()
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def _auth_ok(self):
        # constant-time compare
        given = self.headers.get("X-Broker-Token") or ""
        return bool(BROKER_TOKEN) and hmac.compare_digest(given.encode(), BROKER_TOKEN.encode())

    def do_GET(self):
        if self.path == "/health":
            # Liveness is open; the VM list needs the token.
            if not self._auth_ok():
                return self._send(200, {"ok": True})
            return self._send(200, {"ok": True, "pool": PVE_POOL,
                                     "pool_vmids": sorted(pool_vmids()),
                                     "allowed_list": sorted(ALLOWED_SET)})
        self._send(404, {"error": "not found"})

    def do_POST(self):
        if not self._auth_ok():
            return self._send(401, {"error": "unauthorized"})
        length = int(self.headers.get("Content-Length", 0) or 0)
        try:
            payload = json.loads(self.rfile.read(length) or b"{}")
        except ValueError:
            return self._send(400, {"error": "bad json"})
        try:
            if self.path == "/provision":
                return self._send(200, provision(str(payload["exam"])))
            if self.path == "/start":     # pooled model: rollback to baseline + start
                return self._send(200, start_exam(int(payload["vmid"]),
                                                  bool(payload.get("wait_ip", True))))
            if self.path == "/reset":     # pooled model: rollback to baseline + stop
                return self._send(200, reset_exam(int(payload["vmid"])))
            if self.path == "/grade":
                return self._send(200, grade(int(payload["vmid"]), str(payload["exam"])))
            if self.path == "/console":
                return self._send(200, console(int(payload["vmid"])))
            if self.path == "/exam":
                return self._send(200, public_exam(str(payload["exam"])))
            if self.path == "/teardown":
                return self._send(200, teardown(int(payload["vmid"])))
            if self.path == "/seed-pool":
                return self._send(200, seed_pool(payload))
            if self.path == "/seed-status":
                return self._send(200, seed_status(payload))
            self._send(404, {"error": "not found"})
        except Denied as e:
            self._send(403, {"error": "denied", "detail": str(e)})
        except Exception as e:
            self._send(500, {"error": "internal", "detail": str(e)})

    def log_message(self, *a):
        sys.stderr.write("[pve-broker] " + (a[0] % a[1:]) + "\n")


def _config_refresh_loop():
    """Re-pull the Proxmox config from the LMS periodically; keeps the last good values."""
    import time as _t
    while True:
        _t.sleep(LMS_CONFIG_TTL)
        d = fetch_lms_config()
        if d:
            apply_lms_config(d)
            save_lms_config(d)


class BrokerServer(ThreadingHTTPServer):
    daemon_threads = True

    def __init__(self, addr, handler, tls_ctx=None):
        super().__init__(addr, handler)
        self.tls_ctx = tls_ctx

    def verify_request(self, request, client_address):
        # Drop callers outside BROKER_ALLOW_FROM before TLS or any read.
        if not ALLOW_FROM:
            return True
        try:
            ip = ipaddress.ip_address(client_address[0])
        except ValueError:
            return False
        if ip.version == 6 and ip.ipv4_mapped:
            ip = ip.ipv4_mapped
        return any(ip in n for n in ALLOW_FROM)

    def finish_request(self, request, client_address):
        # Handshake in the connection's own thread, so a stalled client blocks no one.
        request.settimeout(60)
        if self.tls_ctx is not None:
            request = self.tls_ctx.wrap_socket(request, server_side=True)
        super().finish_request(request, client_address)

    def handle_error(self, request, client_address):
        sys.stderr.write(f"[pve-broker] connection from {client_address[0]} failed: "
                         f"{sys.exc_info()[1]}\n")


if __name__ == "__main__":
    _extra = (" + pinned " + ",".join(str(v) for v in sorted(ALLOWED_SET))) if ALLOWED_SET else ""
    _src = f" (config from LMS, refresh {int(LMS_CONFIG_TTL)}s)" if LMS_CONFIG_URL else ""
    sys.stderr.write(f"[pve-broker] gate: members of pool '{PVE_POOL}'{_extra} "
                     f"(minus template {TEMPLATE_VMID}); listening on {BIND}:{PORT}{_src}\n")
    if LMS_CONFIG_URL:
        import threading
        threading.Thread(target=_config_refresh_loop, daemon=True).start()
    _tls = None
    if TLS_CERT or TLS_KEY:
        _tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        _tls.minimum_version = ssl.TLSVersion.TLSv1_2
        _tls.load_cert_chain(TLS_CERT, TLS_KEY)
    sys.stderr.write(f"[pve-broker] {'HTTPS' if _tls else 'HTTP'}; callers: "
                     f"{', '.join(str(n) for n in ALLOW_FROM) if ALLOW_FROM else 'any'}\n")
    BrokerServer((BIND, PORT), Handler, _tls).serve_forever()
