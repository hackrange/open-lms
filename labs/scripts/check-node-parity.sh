#!/usr/bin/env bash
# Do both lab nodes carry the same images?
#
# The broker load balances across the nodes, so an image that differs between
# them makes a lesson work for one learner and fail for another.
#
# Usage: labs/scripts/check-node-parity.sh [image ...]
# Author: Tim Rice
set -uo pipefail

REMOTE="${LAB_NODE_2:-root@10.0.0.20}"
IMAGES=("$@")
if [ ${#IMAGES[@]} -eq 0 ]; then
    IMAGES=(kali-lab-ssh:latest kali-lab-gui:latest)
fi

fail=0
printf '%-26s %-14s %-14s %s\n' IMAGE LOCAL "$(printf '%s' "${REMOTE#*@}")" ''
for img in "${IMAGES[@]}"; do
    local_id="$(docker images --format '{{.ID}}' "$img" 2>/dev/null | head -1)"
    remote_id="$(ssh -o ConnectTimeout=10 "$REMOTE" \
        "docker images --format '{{.ID}}' '$img' 2>/dev/null | head -1" 2>/dev/null)"
    : "${local_id:=-}" "${remote_id:=-}"

    if [ "$local_id" = "-" ] && [ "$remote_id" = "-" ]; then
        printf '%-26s %-14s %-14s %s\n' "$img" - - 'not on either node'
    elif [ "$local_id" = "$remote_id" ]; then
        printf '%-26s %-14s %-14s \033[32mmatch\033[0m\n' "$img" "$local_id" "$remote_id"
    else
        printf '%-26s %-14s %-14s \033[31mDIFFERENT\033[0m\n' "$img" "$local_id" "$remote_id"
        fail=$((fail+1))
    fi
done

if [ "$fail" -gt 0 ]; then
    printf '\n  %d image(s) differ.  Copy the newer one over:\n' "$fail"
    printf '    docker save <image> | gzip -1 | ssh %s '"'"'gunzip | docker load'"'"'\n' "$REMOTE"
    exit 1
fi
printf '\n  every image matches on both nodes\n'
