#!/usr/bin/python3 -I
# =============================================================================
# Install the firewall rule files the application generated.
#
# Run as root. Copies each rule file from /persistent/modsecurity/lms/
# (written by www-data) to /etc/modsecurity/lms/ (read by Apache) only when
# every line is a rule shape the Lockdown page produces. A refused file
# leaves the installed one in place.
#
# Exit status 0 when every file was installed, 1 when any was refused.
# The reasons are printed, one per line.
#
# Author: Tim Rice
# =============================================================================
import os
import re
import stat
import sys

SRC = "/persistent/modsecurity/lms"
DST = "/etc/modsecurity/lms"
FILES = ("lms-engine.conf", "lms-whitelist.conf", "lms-allowlist.conf", "lms-scanner.conf")
MAX_BYTES = 4 * 1024 * 1024

VARS = r"(?:REQUEST_URI|REQUEST_FILENAME|REQUEST_METHOD|REMOTE_ADDR|ARGS_NAMES)"
# Operators that only compare the value; none that read a file, run a script
# or call out to the network.
OPS = r"!?@(?:rx|streq|beginsWith|endsWith|contains|ipMatch|within) "
RULE = re.compile(r'^\s*SecRule ' + VARS + r' "(' + OPS + r'[^"]*)" "([^"]*)"$')
ENGINE = re.compile(r"^SecRuleEngine (?:On|Off|DetectionOnly)$")
TARGET = re.compile(r'^SecRuleUpdateTargetByTag "[A-Za-z0-9_/-]{1,64}" "!ARGS:[A-Za-z0-9_.-]{1,64}"$')
TEXT_ACTION = re.compile(r"(?:msg|logdata):'[^'\\]*'")
ACTION = re.compile(
    r"^(?:id:\d{1,9}|phase:[1-5]|pass|deny|block|allow|log|nolog|auditlog|noauditlog|chain"
    r"|status:\d{3}|t:none"
    r"|ctl:ruleEngine=(?:On|Off|DetectionOnly)|ctl:requestBodyAccess=(?:On|Off))$"
)


def line_ok(line):
    if line.strip() == "" or line.lstrip().startswith("#"):
        return True
    if ENGINE.match(line) or TARGET.match(line):
        return True
    m = RULE.match(line)
    if not m:
        return False
    actions = TEXT_ACTION.sub("", m.group(2))
    parts = [p for p in actions.split(",") if p != ""]
    return bool(parts) and all(ACTION.match(p) for p in parts)


def read_plain(path):
    """The file's text, or None unless it is a regular file of sane size."""
    try:
        fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    except OSError:
        return None
    try:
        st = os.fstat(fd)
        if not stat.S_ISREG(st.st_mode) or st.st_size > MAX_BYTES:
            return None
        data = os.read(fd, MAX_BYTES + 1)
    finally:
        os.close(fd)
    try:
        return data.decode("ascii")
    except UnicodeDecodeError:
        return None


def main():
    os.makedirs(DST, mode=0o755, exist_ok=True)
    os.chown(DST, 0, 0)
    os.chmod(DST, 0o755)
    bad = 0
    for name in FILES:
        text = read_plain(os.path.join(SRC, name))
        if text is None:
            # Not generated yet: an empty file keeps the include harmless.
            if not os.path.isfile(os.path.join(DST, name)):
                open(os.path.join(DST, name), "w").close()
            continue
        reason = None
        if "\r" in text or "\x00" in text:
            reason = "control characters"
        else:
            for n, line in enumerate(text.split("\n"), 1):
                # A trailing backslash would join the next line onto this one.
                if line.endswith("\\") or not line_ok(line):
                    reason = "line %d is not a rule Lockdown writes" % n
                    break
        if reason is not None:
            bad += 1
            print("%s refused: %s" % (name, reason))
            if not os.path.isfile(os.path.join(DST, name)):
                open(os.path.join(DST, name), "w").close()
            continue
        tmp = os.path.join(DST, "." + name + ".new")
        with open(tmp, "w") as fh:
            fh.write(text)
        os.chmod(tmp, 0o644)
        os.replace(tmp, os.path.join(DST, name))
    return 1 if bad else 0


if __name__ == "__main__":
    sys.exit(main())
