#!/usr/bin/env python3
"""
Docker API policy filter between the lab broker and docker-socket-proxy.

docker-socket-proxy allows or refuses by URL only.  This filter also reads the
request body and the target container, and allows only what the broker sends:
lab containers without host access, exec and lifecycle calls on containers
labeled lab.managed=1 or on the egress gateway (lab.gateway=1), and the lab
networks.

DOCKER_POLICY_MODE
  log      forward everything; log what enforce mode would refuse (default)
  enforce  refuse with 403 anything outside the policy

Other settings (environment):
  DOCKER_POLICY_UPSTREAM     host:port of docker-socket-proxy
  DOCKER_POLICY_LISTEN       port to listen on (default 2375)
  DOCKER_POLICY_NETS         networks a lab may join by name
  DOCKER_POLICY_RUNTIMES     container runtimes allowed besides the default
  DOCKER_POLICY_HOST_CGROUP  "1" allows the host cgroup tree mount used by
                             group labs on a node without Sysbox
  DOCKER_POLICY_IMAGES       comma-separated image prefixes; empty allows any
                             image already on the node (pulls are refused)

Author: Tim Rice
"""

import hashlib
import json
import os
import re
import socket
import sys
import threading
import time
import urllib.parse
import http.client

MODE = os.environ.get("DOCKER_POLICY_MODE", "log").strip().lower()
if MODE not in ("log", "enforce"):
    sys.stderr.write(f"DOCKER_POLICY_MODE must be log or enforce, not {MODE!r}\n")
    sys.exit(2)
ENFORCE = MODE == "enforce"

UP_HOST, _, UP_PORT = os.environ.get("DOCKER_POLICY_UPSTREAM", "socket-proxy:2375").rpartition(":")
UP_PORT = int(UP_PORT)
LISTEN_PORT = int(os.environ.get("DOCKER_POLICY_LISTEN", "2375"))

def _csv(name, default=""):
    return [v.strip() for v in os.environ.get(name, default).split(",") if v.strip()]

NAMED_NETS = set(_csv("DOCKER_POLICY_NETS", "lab-net,lab-egress,lab-aptnet,lab-fwnet,lab-privnet"))
RUNTIMES = set(_csv("DOCKER_POLICY_RUNTIMES", "sysbox-runc"))
HOST_CGROUP = os.environ.get("DOCKER_POLICY_HOST_CGROUP", "") == "1"
IMAGE_PREFIXES = _csv("DOCKER_POLICY_IMAGES")

# Per-lab networks the broker creates: pair-<12 hex>, anslab-<10 hex>.
DYN_NET = re.compile(r"^(?:pair-[0-9a-f]{12}|anslab-[0-9a-f]{10})$")
REF = re.compile(r"^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$")          # container / exec / net
IMAGE_REF = re.compile(r"^[A-Za-z0-9][A-Za-z0-9._/:@-]{0,254}$")
CGROUP_BIND = "/sys/fs/cgroup:/sys/fs/cgroup:rw"

MAX_HEADER = 64 * 1024
MAX_BODY = 4 * 1024 * 1024
CLIENT_TIMEOUT = 30
RELAY_IDLE = 900

_log_lock = threading.Lock()


def log(event):
    event["ts"] = time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime())
    event["mode"] = MODE
    with _log_lock:
        sys.stdout.write(json.dumps(event, sort_keys=True) + "\n")
        sys.stdout.flush()


# ---- upstream lookups -------------------------------------------------------
def upstream_get(path):
    c = http.client.HTTPConnection(UP_HOST, UP_PORT, timeout=10)
    try:
        c.request("GET", path)
        r = c.getresponse()
        body = r.read(MAX_BODY)
        if r.status != 200:
            return None
        return json.loads(body)
    except (OSError, ValueError, http.client.HTTPException):
        return None
    finally:
        c.close()


def lab_container(ref, reasons, gateway=False):
    """Full id of a lab container (or, with gateway, the egress gateway), else None.
    Forward that id, never ref: a name can point elsewhere after the check."""
    if not isinstance(ref, str) or not REF.match(ref):
        reasons.append("bad container reference")
        return None
    info = upstream_get("/containers/" + urllib.parse.quote(ref, safe="") + "/json")
    if info is None:
        reasons.append("container not found")
        return None
    cid = info.get("Id")
    if not isinstance(cid, str) or not re.match(r"^[0-9a-f]{64}$", cid):
        reasons.append("container id missing")
        return None
    labels = (info.get("Config") or {}).get("Labels") or {}
    if labels.get("lab.managed") != "1" and not (gateway and labels.get("lab.gateway") == "1"):
        reasons.append("container is not a lab container")
        return None
    return cid


def net_allowed(name):
    return isinstance(name, str) and (name in NAMED_NETS or bool(DYN_NET.match(name)))


# ---- body checks ------------------------------------------------------------
def only_keys(obj, allowed, where, reasons):
    for k in obj:
        if k not in allowed:
            reasons.append(f"{where}.{k} not allowed")


def positive_int(v):
    return isinstance(v, int) and not isinstance(v, bool) and v > 0


def check_create(body, query, reasons, summary):
    if not isinstance(body, dict):
        reasons.append("body is not an object")
        return
    names = query.get("name", [])
    if len(names) != 1 or not REF.match(names[0]):
        reasons.append("container name missing or invalid")
    if set(query) - {"name"}:
        reasons.append("unexpected query parameters")

    only_keys(body, {"Image", "Env", "Labels", "HostConfig", "NetworkingConfig", "Hostname",
                     "Cmd", "Entrypoint", "WorkingDir", "User", "Tty", "OpenStdin"},
              "create", reasons)

    image = body.get("Image")
    summary["image"] = image if isinstance(image, str) else None
    if not isinstance(image, str) or not IMAGE_REF.match(image):
        reasons.append("image missing or invalid")
    elif IMAGE_PREFIXES and not any(image.startswith(p) for p in IMAGE_PREFIXES):
        reasons.append("image not on the allowed list")

    labels = body.get("Labels") or {}
    if not isinstance(labels, dict) or labels.get("lab.managed") != "1":
        reasons.append("lab.managed label missing")

    hc = body.get("HostConfig")
    if not isinstance(hc, dict):
        reasons.append("HostConfig missing")
        return
    summary["host_config"] = sorted(hc)
    only_keys(hc, {"Memory", "NanoCpus", "PidsLimit", "AutoRemove", "CapDrop", "CapAdd",
                   "NetworkMode", "Dns", "Runtime", "SecurityOpt", "Tmpfs",
                   "CgroupnsMode", "Binds"}, "HostConfig", reasons)

    for k in ("Memory", "NanoCpus", "PidsLimit"):
        if not positive_int(hc.get(k)):
            reasons.append(f"HostConfig.{k} must be a positive limit")

    cap_add = hc.get("CapAdd") or []
    summary["cap_add"] = cap_add
    if not isinstance(cap_add, list) or any(c not in ("NET_ADMIN", "CAP_NET_ADMIN") for c in cap_add):
        reasons.append("HostConfig.CapAdd beyond NET_ADMIN")
    if not isinstance(hc.get("CapDrop", []), list):
        reasons.append("HostConfig.CapDrop invalid")

    nm = hc.get("NetworkMode")
    summary["network_mode"] = nm
    if not net_allowed(nm):
        reasons.append("HostConfig.NetworkMode not a lab network")

    rt = hc.get("Runtime", "")
    summary["runtime"] = rt
    if rt not in ("", "runc") and rt not in RUNTIMES:
        reasons.append("HostConfig.Runtime not allowed")

    dns = hc.get("Dns", [])
    if not isinstance(dns, list) or not all(isinstance(d, str) and re.match(r"^[0-9a-fA-F.:]{2,45}$", d) for d in dns):
        reasons.append("HostConfig.Dns invalid")

    sec = hc.get("SecurityOpt", [])
    summary["security_opt"] = []
    if not isinstance(sec, list):
        reasons.append("HostConfig.SecurityOpt invalid")
    else:
        for opt in sec:
            if not isinstance(opt, str):
                reasons.append("HostConfig.SecurityOpt invalid")
                continue
            if opt.startswith("seccomp="):
                prof = opt[len("seccomp="):]
                summary["security_opt"].append("seccomp=sha256:" + hashlib.sha256(prof.encode()).hexdigest()[:16])
                try:
                    if not isinstance(json.loads(prof), dict):
                        raise ValueError
                except ValueError:
                    reasons.append("seccomp option is not a profile")
            elif opt in ("no-new-privileges", "no-new-privileges:true", "no-new-privileges=true"):
                summary["security_opt"].append(opt)
            else:
                summary["security_opt"].append(opt.split("=", 1)[0].split(":", 1)[0])
                reasons.append("HostConfig.SecurityOpt not allowed")

    tmpfs = hc.get("Tmpfs", {})
    if not isinstance(tmpfs, dict) or not all(isinstance(k, str) and k.startswith("/") for k in tmpfs):
        reasons.append("HostConfig.Tmpfs invalid")

    binds = hc.get("Binds") or []
    cgns = hc.get("CgroupnsMode", "")
    summary["binds"] = binds
    summary["cgroupns"] = cgns
    host_cgroup = binds == [CGROUP_BIND] and cgns == "host"
    if binds and not (HOST_CGROUP and host_cgroup):
        reasons.append("HostConfig.Binds not allowed")
    if cgns not in ("", "private") and not (HOST_CGROUP and host_cgroup):
        reasons.append("HostConfig.CgroupnsMode not allowed")

    nc = body.get("NetworkingConfig") or {}
    eps = nc.get("EndpointsConfig") or {} if isinstance(nc, dict) else None
    if not isinstance(nc, dict) or not isinstance(eps, dict):
        reasons.append("NetworkingConfig invalid")
        return
    only_keys(nc, {"EndpointsConfig"}, "NetworkingConfig", reasons)
    for net, ep in eps.items():
        if not net_allowed(net):
            reasons.append("NetworkingConfig joins a non-lab network")
        if isinstance(ep, dict):
            only_keys(ep, {"Aliases"}, "EndpointsConfig", reasons)
        elif ep not in (None, []):
            reasons.append("EndpointsConfig invalid")


def check_exec_create(body, reasons, summary):
    if not isinstance(body, dict):
        reasons.append("body is not an object")
        return
    only_keys(body, {"AttachStdout", "AttachStderr", "AttachStdin", "User", "Cmd", "Tty",
                     "Env", "WorkingDir", "Privileged"}, "exec", reasons)
    if body.get("Privileged"):
        reasons.append("privileged exec")
    cmd = body.get("Cmd")
    if not isinstance(cmd, list) or not cmd:
        reasons.append("exec Cmd missing")
    else:
        summary["cmd0"] = str(cmd[0])[:64]   # never the arguments: they can hold keys


def check_net_create(body, reasons):
    if not isinstance(body, dict):
        reasons.append("body is not an object")
        return
    only_keys(body, {"Name", "Driver", "Internal", "Labels", "CheckDuplicate"}, "network", reasons)
    if not (isinstance(body.get("Name"), str) and DYN_NET.match(body["Name"])):
        reasons.append("network name not a lab network")
    if body.get("Driver", "bridge") != "bridge":
        reasons.append("network driver not bridge")
    if body.get("Internal") is not True:
        reasons.append("network not internal")


def check_net_connect(body, reasons, summary):
    """The body to forward, with Container as the checked full id."""
    if not isinstance(body, dict):
        reasons.append("body is not an object")
        return None
    only_keys(body, {"Container", "EndpointConfig"}, "connect", reasons)
    ep = body.get("EndpointConfig", {})
    if isinstance(ep, dict):
        only_keys(ep, {"Aliases"}, "EndpointConfig", reasons)
    else:
        reasons.append("EndpointConfig invalid")
    cid = lab_container(body.get("Container"), reasons)
    return dict(body, Container=cid) if cid else None


# ---- routing ----------------------------------------------------------------
def decide(method, target, body_bytes):
    """(reasons, summary, target, body); no reasons means allowed."""
    reasons, summary = [], {}
    out = {"target": target, "body": body_bytes}

    def result():
        return reasons, summary, out["target"], out["body"]

    def fail(why):
        reasons.append(why)
        return result()
    parsed = urllib.parse.urlsplit(target)
    path = parsed.path
    query = urllib.parse.parse_qs(parsed.query, keep_blank_values=True)
    m = re.match(r"^/v1\.\d{1,3}(/.*)$", path)
    if m:
        path = m.group(1)
    # Docker routes on the decoded path, so decide on it too.
    path = urllib.parse.unquote(path)
    if not re.match(r"^/[A-Za-z0-9/_.:@-]*$", path) or "/.." in path or "//" in path:
        return fail("path not canonical")
    parts = path.strip("/").split("/")

    body = None
    if body_bytes:
        try:
            body = json.loads(body_bytes)
        except ValueError:
            return fail("body is not JSON")

    def stop_query():
        if set(query) - {"t"} or not all(v.isdigit() and int(v) <= 60 for v in query.get("t", [])):
            reasons.append("unexpected query parameters")

    if method == "GET":
        if path in ("/_ping", "/version", "/containers/json"):
            return result()
        if len(parts) == 3 and parts[0] in ("containers", "exec") and parts[2] == "json" and REF.match(parts[1]):
            return result()
        if len(parts) >= 3 and parts[0] == "images" and parts[-1] == "json" \
                and IMAGE_REF.match("/".join(parts[1:-1])):
            return result()
        return fail("GET endpoint not allowed")

    if method == "POST":
        def pin(cid):
            # Forward the checked id in place of whatever name was sent.
            if cid:
                out["target"] = f"/containers/{cid}/{parts[2]}" + ("?" + parsed.query if parsed.query else "")

        if path == "/containers/create":
            check_create(body, query, reasons, summary)
            return result()
        if len(parts) == 3 and parts[0] == "containers":
            ref, action = parts[1], parts[2]
            summary["action"] = action
            if action == "exec":
                check_exec_create(body, reasons, summary)
                pin(lab_container(ref, reasons, gateway=True))
                return result()
            if action in ("start", "stop", "restart"):
                if action == "start" and query:
                    reasons.append("unexpected query parameters")
                if action != "start":
                    stop_query()
                if body not in (None, {}):
                    reasons.append("unexpected body")
                pin(lab_container(ref, reasons, gateway=True))
                return result()
            return fail("container action not allowed")
        if len(parts) == 3 and parts[0] == "exec" and parts[2] == "start":
            if not REF.match(parts[1]):
                return fail("bad exec reference")
            if not isinstance(body, dict) or body.get("Tty"):
                reasons.append("exec start body invalid")
            info = upstream_get("/exec/" + parts[1] + "/json")
            if info is None:
                reasons.append("exec not found")
            else:
                if (info.get("ProcessConfig") or {}).get("privileged"):
                    reasons.append("privileged exec")
                lab_container(info.get("ContainerID"), reasons, gateway=True)
            return result()
        if path == "/networks/create":
            check_net_create(body, reasons)
            return result()
        if len(parts) == 3 and parts[0] == "networks" and parts[2] == "connect":
            summary["network"] = parts[1]
            if not net_allowed(parts[1]):
                reasons.append("network not a lab network")
            new_body = check_net_connect(body, reasons, summary)
            if new_body is not None:
                out["body"] = json.dumps(new_body).encode()
            return result()
        return fail("POST endpoint not allowed")

    if method == "DELETE":
        if len(parts) == 2 and parts[0] == "networks" and DYN_NET.match(parts[1]) and not query:
            return result()
        return fail("DELETE endpoint not allowed")

    return fail("method not allowed")


# ---- connection handling ----------------------------------------------------
def deny(conn, status=403, message="denied by the lab Docker policy"):
    payload = json.dumps({"message": message}).encode()
    reason = {400: "Bad Request", 403: "Forbidden", 404: "Not Found", 413: "Payload Too Large"}.get(status, "Error")
    head = (f"HTTP/1.1 {status} {reason}\r\nContent-Type: application/json\r\n"
            f"Content-Length: {len(payload)}\r\nConnection: close\r\n\r\n").encode()
    try:
        conn.sendall(head + payload)
    except OSError:
        pass


def pipe(src, dst, done):
    try:
        while True:
            data = src.recv(65536)
            if not data:
                break
            dst.sendall(data)
    except OSError:
        pass
    finally:
        try:
            dst.shutdown(socket.SHUT_WR)
        except OSError:
            pass
        done.set()


def handle(conn, peer):
    conn.settimeout(CLIENT_TIMEOUT)
    up = None
    try:
        buf = b""
        while b"\r\n\r\n" not in buf:
            chunk = conn.recv(65536)
            if not chunk:
                return
            buf += chunk
            if len(buf) > MAX_HEADER:
                deny(conn, 400, "headers too large")
                return
        head, _, rest = buf.partition(b"\r\n\r\n")
        lines = head.decode("latin-1").split("\r\n")
        try:
            method, target, version = lines[0].split(" ")
        except ValueError:
            deny(conn, 400, "bad request line")
            return
        headers = []
        hmap = {}
        for line in lines[1:]:
            name, sep, value = line.partition(":")
            if not sep or not name or name != name.strip():
                deny(conn, 400, "bad header")
                return
            headers.append((name, value.strip()))
            hmap.setdefault(name.lower(), []).append(value.strip())

        if "transfer-encoding" in hmap or len(hmap.get("content-length", [])) > 1:
            log({"peer": peer, "method": method, "path": target, "decision": "deny",
                 "reasons": ["chunked or ambiguous body"]})
            deny(conn, 400, "send a Content-Length body")
            return
        try:
            length = int(hmap.get("content-length", ["0"])[0])
        except ValueError:
            deny(conn, 400, "bad Content-Length")
            return
        if length < 0 or length > MAX_BODY:
            deny(conn, 413, "body too large")
            return
        body = rest
        while len(body) < length:
            chunk = conn.recv(min(65536, length - len(body)))
            if not chunk:
                return
            body += chunk
        body = body[:length]   # anything after one request is never forwarded

        # Log mode forwards the rewrite too, so it runs what enforce mode will.
        reasons, summary, fwd_target, fwd_body = decide(method, target, body)
        upgrade = "upgrade" in hmap
        if reasons and upgrade:
            reasons.append("upgrade on a refused request")
        # A container that is already gone is Docker's 404, not a policy refusal.
        gone = reasons == ["container not found"]
        if not reasons:
            decision = "allow"
        elif gone:
            decision = "not_found"
        else:
            decision = "deny" if ENFORCE else "would_deny"
        event = {"peer": peer, "method": method, "path": target.split("?", 1)[0],
                 "decision": decision}
        if reasons:
            event["reasons"] = reasons
        if summary:
            event.update(summary)
        log(event)
        if reasons and ENFORCE:
            if gone:
                deny(conn, 404, "No such container")
            else:
                deny(conn)
            return

        out = [f"{method} {fwd_target} {version}"]
        for name, value in headers:
            if name.lower() in ("connection", "keep-alive", "proxy-connection") and not upgrade:
                continue
            if name.lower() == "content-length":
                value = str(len(fwd_body))
            out.append(f"{name}: {value}")
        if not upgrade:
            out.append("Connection: close")
        up = socket.create_connection((UP_HOST, UP_PORT), timeout=10)
        up.sendall(("\r\n".join(out) + "\r\n\r\n").encode("latin-1") + fwd_body)

        conn.settimeout(RELAY_IDLE)
        up.settimeout(RELAY_IDLE)
        done = threading.Event()
        if upgrade:
            # Hijacked exec streams carry stdin after the response headers.
            threading.Thread(target=pipe, args=(conn, up, done), daemon=True).start()
        pipe(up, conn, threading.Event())
    except OSError:
        pass
    except Exception as e:   # never let one request kill the listener
        log({"peer": peer, "decision": "error", "error": type(e).__name__})
        deny(conn, 400, "request refused")
    finally:
        for s in (conn, up):
            if s is not None:
                try:
                    s.close()
                except OSError:
                    pass


def main():
    srv = socket.socket(socket.AF_INET6 if socket.has_ipv6 else socket.AF_INET, socket.SOCK_STREAM)
    srv.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    if srv.family == socket.AF_INET6:
        srv.setsockopt(socket.IPPROTO_IPV6, socket.IPV6_V6ONLY, 0)
    srv.bind(("::" if srv.family == socket.AF_INET6 else "0.0.0.0", LISTEN_PORT))
    srv.listen(64)
    log({"decision": "start", "upstream": f"{UP_HOST}:{UP_PORT}",
         "host_cgroup": HOST_CGROUP, "image_prefixes": IMAGE_PREFIXES})
    while True:
        conn, addr = srv.accept()
        threading.Thread(target=handle, args=(conn, addr[0]), daemon=True).start()


if __name__ == "__main__":
    main()
