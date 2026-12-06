# Rocky Linux SSH lab image for the Red Hat track; Guacamole connects over SSH.
# Rocky 9, because the lab hosts' CPUs lack the x86-64-v3 baseline Rocky 10
# needs.  The exam VMs run Rocky 10; the commands taught are the same on both.
#
# Author: Tim Rice
FROM rockylinux/rockylinux:9

# Kept lean so that "dnf install" in the lessons does visible work.
RUN dnf -y install --setopt=install_weak_deps=False \
      openssh-server openssh-clients sudo passwd \
      less nano vim-enhanced procps-ng iproute iputils \
      bash-completion man-db man-pages which findutils \
      tar gzip xz rsync \
 && dnf clean all \
 && useradd -m -s /bin/bash student \
 # wheel is Red Hat's sudo group.  Passwordless: the learner never sees the password.
 && usermod -aG wheel student \
 && printf 'student ALL=(ALL) NOPASSWD:ALL\n' > /etc/sudoers.d/student \
 && chmod 440 /etc/sudoers.d/student \
 # sshd: no root login, password auth on (the broker sets a random password).
 && sed -i 's/^#\?PermitRootLogin.*/PermitRootLogin no/' /etc/ssh/sshd_config \
 && sed -i 's/^#\?PasswordAuthentication.*/PasswordAuthentication yes/' /etc/ssh/sshd_config \
 && printf 'LANG=C.UTF-8\n' > /etc/locale.conf \
 && printf 'Welcome to your Rocky Linux (RHEL-compatible) practice lab.\nThis machine is temporary.  Anything you do here is wiped when the session ends.\n\n' > /etc/motd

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

COPY entrypoint.sh /usr/local/bin/lab-entrypoint
RUN chmod +x /usr/local/bin/lab-entrypoint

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

EXPOSE 22
ENTRYPOINT ["/usr/local/bin/lab-entrypoint"]
