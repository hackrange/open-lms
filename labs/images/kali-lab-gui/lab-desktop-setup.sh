#!/bin/bash
# Runs at login: show desktop launcher icons and pre-trust the lab launchers so
# a double-click runs them without a prompt.
#
# Author: Tim Rice
set -u

# style 2 = file/launcher icons
xfconf-query -c xfce4-desktop -p /desktop-icons/style -t int -s 2 --create 2>/dev/null || true

# xfdesktop trusts a launcher whose recorded checksum matches its contents.
for f in "$HOME"/Desktop/*.desktop; do
    [ -e "$f" ] || continue
    chmod +x "$f" 2>/dev/null || true
    sum="$(sha256sum "$f" | awk '{print $1}')"
    gio set -t string "$f" metadata::xfce-exe-checksum "$sum" 2>/dev/null || true
done

# Never blank or lock a lab desktop.
xset s off -dpms s noblank 2>/dev/null || true
xfconf-query -c xfce4-screensaver -p /saver/enabled -t bool -s false --create 2>/dev/null || true
xfconf-query -c xfce4-screensaver -p /lock/enabled  -t bool -s false --create 2>/dev/null || true
