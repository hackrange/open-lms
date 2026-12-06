#!/bin/bash
# Set the student password from the broker-supplied env, then run xrdp so
# Guacamole can open the Xfce desktop over RDP.  Author: Tim Rice
set -e

# Keep Burp Suite, if a build adds it, from calling PortSwigger.  Docker
# rewrites /etc/hosts on every start, so apply it here.  You must hold a
# license for any commercial tool you add; never publish a licensed image.
if ! grep -q 'perfdata\.portswigger\.net' /etc/hosts 2>/dev/null; then
    echo '127.0.0.1       perfdata.portswigger.net portswigger.net' >> /etc/hosts
fi

if [ -n "${LAB_PASSWORD}" ]; then
    echo "student:${LAB_PASSWORD}" | chpasswd
else
    passwd -l student >/dev/null 2>&1 || true
fi

# Clear stale run state.  A leftover X lock (from an image committed off a
# running lab) makes X think display :0 is in use.
rm -f /run/xrdp/*.pid /var/run/xrdp/*.pid 2>/dev/null || true
rm -f /tmp/.X*-lock /tmp/.X11-unix/X* 2>/dev/null || true
rm -f /run/xrdp/sockdir/sesman.socket /run/xrdp/sockdir/.sesman.socket.lock 2>/dev/null || true
mkdir -p /run/xrdp /tmp/.X11-unix
chmod 1777 /tmp/.X11-unix 2>/dev/null || true

# A system dbus is needed by parts of the Xfce session.
rm -f /run/dbus/pid 2>/dev/null || true
dbus-daemon --system --fork 2>/dev/null || true

# The session manager handles per-user logins; run it in the background.
/usr/sbin/xrdp-sesman 2>/dev/null || /usr/sbin/xrdp-sesman --daemon 2>/dev/null || true
sleep 1

# xrdp in the foreground keeps the container alive.
exec /usr/sbin/xrdp --nodaemon 2>/dev/null || exec /usr/sbin/xrdp -nodaemon
