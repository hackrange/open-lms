# Rocky node for the RHCE (Ansible) container labs.  systemd is PID 1 so
# systemctl and the Ansible service module work.  Managed over SSH (key auth)
# with passwordless sudo.
# Run under Sysbox with tmpfs on /run; without Sysbox it needs --cgroupns=host
# and /sys/fs/cgroup mounted rw.
# Author: Tim Rice
FROM rockylinux/rockylinux:9
RUN dnf -y install --setopt=install_weak_deps=False \
      systemd openssh-server openssh-clients sudo passwd python3 \
      cronie crontabs less nano vim-enhanced procps-ng iproute iputils \
      bash-completion man-db which findutils tar gzip xz rsync \
 && dnf clean all \
 && useradd -m -s /bin/bash student \
 && usermod -aG wheel student \
 && printf 'student ALL=(ALL) NOPASSWD:ALL\n' > /etc/sudoers.d/student && chmod 440 /etc/sudoers.d/student \
 && systemctl set-default multi-user.target \
 && systemctl enable sshd crond \
 && sed -i 's/^#\?PermitRootLogin.*/PermitRootLogin no/' /etc/ssh/sshd_config \
 # No key in the image: it would be shared by every lab.  The broker makes
 # one per lab group.
 && install -d -m 700 -o student -g student /home/student/.ssh \
 && printf 'Rocky Linux managed node (Ansible practice).\n' > /etc/motd

# Pin dnf to fixed baseurls (dl.rockylinux.org, dl.fedoraproject.org) so an
# egress allowlist can permit installs.  Edited in place: the .repo files are
# %config(noreplace), so the pin survives a -release package upgrade.
RUN set -eux; \
    dnf -y install epel-release; \
    sed -i -e 's|^mirrorlist=|#mirrorlist=|g' \
           -e 's|^#baseurl=http://dl.rockylinux.org|baseurl=https://dl.rockylinux.org|g' \
           /etc/yum.repos.d/rocky*.repo; \
    sed -i -e 's|^metalink=|#metalink=|g' \
           -e 's|^#baseurl=https://download.example/pub/epel/|baseurl=https://dl.fedoraproject.org/pub/epel/|g' \
           /etc/yum.repos.d/epel.repo; \
    for f in epel-testing epel-cisco-openh264; do \
      [ -f "/etc/yum.repos.d/$f.repo" ] && sed -i 's|^enabled=1|enabled=0|g' "/etc/yum.repos.d/$f.repo" || true; \
    done; \
    # Fail the build if any live mirrorlist/metalink slipped through the pin.
    ! grep -Eq '^(metalink|mirrorlist)=' /etc/yum.repos.d/rocky*.repo /etc/yum.repos.d/epel.repo; \
    dnf -y makecache; \
    dnf clean all

# nano reads a pasted LF as ^J (Justify), so rebind it.  Appended, because
# nano's "include" directive is only for syntax files.
RUN printf '%s\n' \
      '' \
      '## Lab terminal defaults.' \
      '## A paste from the browser arrives as LF, which nano reads as ^J and' \
      '## binds to Justify, reflowing pasted code into one run-on line.' \
      'bind ^J enter main' \
      '## Code is not prose: never hard-wrap what is typed or pasted.' \
      'unset breaklonglines' \
      '## Four spaces per tab, written as spaces, which is what Python expects.' \
      '## Auto-indent stays off: with it on, pasting indented code compounds' \
      '## the indentation line by line.' \
      'set tabsize 4' \
      'set tabstospaces' \
      'unset autoindent' \
    >> /etc/nanorc

# Shadow files ship as mode 0000, which PAM's setuid helper cannot open under
# Sysbox; 0400 is still root-only.  Mask the kernel file system mounts that
# cannot work in a container so "systemctl --failed" stays clean.
RUN chmod 0400 /etc/shadow /etc/gshadow; \
    systemctl mask sys-kernel-config.mount sys-kernel-debug.mount sys-kernel-tracing.mount

EXPOSE 22
CMD ["/sbin/init"]
