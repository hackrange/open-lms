#!/bin/bash
# Set the student password from the broker-supplied env, generate host keys, and
# run sshd in the foreground.  Author: Tim Rice
set -e

if [ -n "${LAB_PASSWORD}" ]; then
    echo "student:${LAB_PASSWORD}" | chpasswd
else
    # No password: the account stays locked.
    passwd -l student >/dev/null 2>&1 || true
fi

# Generate SSH host keys on first start if they are not present.
ssh-keygen -A >/dev/null 2>&1 || true

exec /usr/sbin/sshd -D -e
