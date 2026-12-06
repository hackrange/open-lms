# Kali Xfce desktop lab image, reached by Guacamole over RDP (xrdp, port 3389).
# Uses the full kali-desktop-xfce metapackage so the icon theme and panel are
# configured as on real Kali.  The broker sets the password via LAB_PASSWORD.
#
# Author: Tim Rice
FROM kalilinux/kali-rolling

ENV DEBIAN_FRONTEND=noninteractive
# Toolset metapackage.  Build with --build-arg KALI_TOOLS= for a desktop-only image.
ARG KALI_TOOLS=kali-linux-large

# Upgrade first so xorg, xorgxrdp and the desktop come from one consistent set.
# libgtk-3-bin provides gtk-launch, used by the desktop lessons.
RUN apt-get update -q --fix-missing \
 && apt-get upgrade -y \
 && apt-get install -y --no-install-recommends \
      sudo wget curl ca-certificates dbus-x11 xinit tini \
      kali-desktop-xfce xfce4-terminal \
      gvfs gvfs-daemons \
      xorg xorgxrdp xrdp \
      locales fonts-noto-cjk \
      less nano vim procps iproute2 iputils-ping file bash-completion \
      libgtk-3-bin \
 && sed -i 's/^# *en_US.UTF-8 UTF-8/en_US.UTF-8 UTF-8/' /etc/locale.gen \
 && locale-gen \
 && rm -rf /var/lib/apt/lists/*

# Password is set at launch by the entrypoint.  Passwordless sudo for lessons.
RUN useradd -m -s /bin/bash -G sudo student \
 && printf 'student ALL=(ALL) NOPASSWD:ALL\n' > /etc/sudoers.d/student \
 && chmod 440 /etc/sudoers.d/student \
 # systemd OSC shell integration prints escape-sequence garbage in terminals.
 && rm -f /etc/profile.d/80-systemd-osc-context.sh /etc/profile.d/70-systemd-shell-extra.sh \
 && printf 'LANG=en_US.UTF-8\n' > /etc/default/locale \
 && (grep -q '^LANG=' /etc/environment 2>/dev/null || echo 'LANG=en_US.UTF-8' >> /etc/environment)

# xrdp expects xfce4-session, not startxfce4.
RUN printf 'xfce4-session\n' > /home/student/.xsession \
 && chown student:student /home/student/.xsession \
 && printf '#!/bin/sh\nxfce4-session\n' > /etc/xrdp/startwm.sh \
 && chmod +x /etc/xrdp/startwm.sh \
 && adduser xrdp ssl-cert 2>/dev/null || true \
 && mkdir -p /run/dbus \
 # No power manager in a container: drop its autostart and swap its panel
 # plugin for a separator, which always loads.
 && rm -f /etc/xdg/autostart/xfce4-power-manager.desktop \
 # A lab desktop must never blank or lock.
 && rm -f /etc/xdg/autostart/xfce4-screensaver.desktop \
 && for f in /etc/xdg/xfce4/panel/default.xml /usr/share/kali-themes/etc/xdg/xfce4/panel/default.xml; do \
      [ -e "$f" ] && sed -i 's/power-manager-plugin/separator/g' "$f" || true; \
    done

# glycin's bubblewrap sandbox cannot start here (SYS_ADMIN dropped), so divert
# bwrap to a shim.  See glycin-bwrap-shim.sh.
COPY glycin-bwrap-shim.sh /usr/local/bin/glycin-bwrap-shim
RUN command -v bwrap >/dev/null \
 && dpkg-divert --local --rename --divert /usr/bin/bwrap.real --add /usr/bin/bwrap \
 && cp /usr/local/bin/glycin-bwrap-shim /usr/bin/bwrap \
 && chmod +x /usr/bin/bwrap /usr/local/bin/glycin-bwrap-shim

# Set the wallpaper on the session's real monitor at login.
COPY set-wallpaper.sh /usr/local/bin/lab-set-wallpaper
RUN chmod +x /usr/local/bin/lab-set-wallpaper \
 && mkdir -p /etc/xdg/autostart \
 && printf '%s\n' \
      '[Desktop Entry]' \
      'Type=Application' \
      'Name=Lab Wallpaper' \
      'Exec=/usr/local/bin/lab-set-wallpaper' \
      'OnlyShowIn=XFCE;' \
      'X-XFCE-Autostart-Override=true' \
      > /etc/xdg/autostart/zzz-lab-wallpaper.desktop

# Browser for the desktop lessons, with a Desktop launcher.
RUN apt-get update \
 && apt-get install -y --no-install-recommends firefox-esr \
 && apt-get clean && rm -rf /var/lib/apt/lists/* \
 && mkdir -p /home/student/Desktop \
 && printf '%s\n' \
      '[Desktop Entry]' 'Version=1.0' 'Type=Application' 'Name=Firefox' \
      'Comment=Browse the web' 'Exec=firefox-esr %u' 'Icon=firefox-esr' \
      'Terminal=false' 'Categories=Network;WebBrowser;' \
      > /home/student/Desktop/firefox.desktop \
 && chmod +x /home/student/Desktop/firefox.desktop \
 && chown -R student:student /home/student/Desktop

# Packet analysis tools.  NET_RAW is dropped, so labs read a baked capture
# (or a pipe fed from it) instead of sniffing.
RUN echo "wireshark-common wireshark-common/install-setuid boolean false" | debconf-set-selections \
 && apt-get update \
 && apt-get install -y --no-install-recommends \
      wireshark tshark tcpdump python3 libglib2.0-bin \
 && apt-get clean && rm -rf /var/lib/apt/lists/*

COPY captures/incident.pcap /home/student/captures/incident.pcap
COPY lab-pacer.py /usr/local/bin/lab-pacer
COPY lab-sniff.sh /usr/local/bin/lab-sniff
COPY lab-desktop-setup.sh /usr/local/bin/lab-desktop-setup
# extcap: adds a "Lab Incident Network" interface that replays the capture.
COPY lab-incident-extcap.py /usr/libexec/wireshark/extcap/lab-incident
RUN chmod +x /usr/libexec/wireshark/extcap/lab-incident \
 && chmod +x /usr/local/bin/lab-pacer /usr/local/bin/lab-sniff /usr/local/bin/lab-desktop-setup \
 && chown -R student:student /home/student/captures \
 # Menu launchers: one opens the capture for analysis, one replays it live.
 && printf '%s\n' \
      '[Desktop Entry]' 'Type=Application' 'Name=Open Incident Capture' \
      'Comment=Analyze the training capture in Wireshark' \
      'Exec=wireshark /home/student/captures/incident.pcap' \
      'Icon=wireshark' 'Terminal=false' 'Categories=Network;' \
      > /usr/share/applications/lab-open-capture.desktop \
 && printf '%s\n' \
      '[Desktop Entry]' 'Type=Application' 'Name=Live Capture (simulated)' \
      'Comment=Replay the training capture into Wireshark as live traffic' \
      'Exec=/usr/local/bin/lab-sniff' \
      'Icon=wireshark' 'Terminal=false' 'Categories=Network;' \
      > /usr/share/applications/lab-live-capture.desktop \
 # Same launcher on the Desktop.
 && printf '%s\n' \
      '[Desktop Entry]' 'Type=Application' 'Name=Live Capture (simulated)' \
      'Comment=Replay the training capture into Wireshark as live traffic' \
      'Exec=/usr/local/bin/lab-sniff' \
      'Icon=wireshark' 'Terminal=false' 'Categories=Network;' \
      > /home/student/Desktop/lab-live-capture.desktop \
 && chmod +x /home/student/Desktop/lab-live-capture.desktop \
 && chown -R student:student /home/student/Desktop \
 # Show desktop icons and pre-trust the launchers at login.
 && printf '%s\n' \
      '[Desktop Entry]' 'Type=Application' 'Name=Lab Desktop Setup' \
      'Exec=/usr/local/bin/lab-desktop-setup' 'OnlyShowIn=XFCE;' \
      'X-XFCE-Autostart-Override=true' \
      > /etc/xdg/autostart/zzz-lab-desktop-setup.desktop \
 # Xfce Terminal as the default terminal helper, so nothing prompts for an app.
 && mkdir -p /home/student/.config/xfce4 \
 && printf 'TerminalEmulator=xfce4-terminal\n' > /home/student/.config/xfce4/helpers.rc \
 && printf 'TerminalEmulator=xfce4-terminal\n' > /etc/xdg/xfce4/helpers.rc \
 && chown -R student:student /home/student/.config

# Full toolset in its own layer so the desktop layers stay cached.
# Skipped when KALI_TOOLS is empty.
RUN if [ -n "${KALI_TOOLS}" ]; then \
      apt-get update \
      && apt-get install -y --no-install-recommends ${KALI_TOOLS} \
      && apt-get clean && rm -rf /var/lib/apt/lists/* ; \
    fi

COPY entrypoint.sh /usr/local/bin/lab-entrypoint
# Root's ~/captures resolves too, for learners who run 'sudo -i'.
RUN chmod +x /usr/local/bin/lab-entrypoint \
 && ln -sfn /home/student/captures /root/captures

# vi is vim-tiny in compatible mode by default, where backspace misbehaves.
# nano reads a pasted LF as ^J (Justify), so rebind it.
RUN update-alternatives --set vi /usr/bin/vim.basic \
 && { [ ! -f /etc/vim/vimrc.tiny ] || sed -i 's/^set compatible/set nocompatible\nset backspace=indent,eol,start/' /etc/vim/vimrc.tiny; } \
 # Drop vim's interface translations; courses are US English only.
 && rm -rf /usr/share/vim/vim*/lang \
 && printf '%s\n' \
      '" Sane vim defaults for the browser-based lab terminal, sourced by' \
      '" /etc/vim/vimrc so they apply to vi and vim alike.' \
      '"' \
      '" Own the configuration outright rather than inheriting defaults.vim,' \
      '" which loads after this file and would re-enable mouse reporting,' \
      '" costing the browser terminal its click-and-drag text selection.' \
      'let g:skip_defaults_vim = 1' \
      'set nocompatible' \
      'set backspace=indent,eol,start' \
      'syntax on' \
      'filetype plugin indent on' \
      'set ruler' \
      'set showcmd' \
      'set incsearch' \
      'set hlsearch' \
      'set wildmenu' \
      'set scrolloff=3' \
      'set history=200' \
      'set display=truncate' \
      'set mouse=' \
      'set ttimeout' \
      'set ttimeoutlen=100' \
      '" Python indentation is syntax, so a stray tab is a bug, not a style nit.' \
      'autocmd FileType python setlocal expandtab tabstop=4 shiftwidth=4 softtabstop=4' \
    > /etc/vim/vimrc.local \
 # Appended, because nano's "include" directive is only for syntax files.
 && printf '%s\n' \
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

EXPOSE 3389
ENTRYPOINT ["/usr/bin/tini", "--", "/usr/local/bin/lab-entrypoint"]
