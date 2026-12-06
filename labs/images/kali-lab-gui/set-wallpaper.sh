#!/bin/bash
# Runs at login: set the Kali wallpaper on the backdrop node named after the live
# RandR output (an RDP session's output matches none of the shipped nodes), then
# restart xfdesktop, which will not repaint a node created after it started.
#
# Author: Tim Rice
WALL=/usr/share/backgrounds/kali/kali-cubes-16x9.jpg
[ -f "$WALL" ] || WALL=/usr/share/backgrounds/kali-16x9/default

apply() {
    xfconf-query -c xfce4-desktop -p "$1/last-image" -n -t string -s "$WALL" 2>/dev/null
    xfconf-query -c xfce4-desktop -p "$1/last-image" -s "$WALL" 2>/dev/null
    xfconf-query -c xfce4-desktop -p "$1/image-style" -n -t int -s 5 2>/dev/null
    xfconf-query -c xfce4-desktop -p "$1/image-style" -s 5 2>/dev/null
}

# Wait for the RandR output, then set its node plus the shipped defaults.
outs=""
for _ in $(seq 1 15); do
    outs=$(xrandr 2>/dev/null | awk '/ connected/{print $1}')
    [ -n "$outs" ] && break
    sleep 1
done
for o in $outs; do
    apply "/backdrop/screen0/monitor$o/workspace0"
done
for i in 0 1 2 3 4; do
    apply "/backdrop/screen0/monitor$i/workspace0"
done
for m in $(xfconf-query -c xfce4-desktop -l 2>/dev/null | grep -oE '/backdrop/screen0/[^/]+' | sort -u); do
    apply "$m/workspace0"
done

# A plain --reload is not enough.
pkill -x xfdesktop 2>/dev/null
sleep 1
setsid xfdesktop >/dev/null 2>&1 &
