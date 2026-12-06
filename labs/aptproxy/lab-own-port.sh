#!/bin/sh
# Squid external ACL helper: answers OK when the lab at the source address was
# given this gateway port.  Reads "address port" lines from labs.map.
# Author: Tim Rice
MAP=/etc/squid/lab.d/labs.map
while read -r src port _; do
    answer=ERR
    if [ -r "$MAP" ]; then
        while read -r a p _; do
            if [ "$a" = "$src" ] && [ "$p" = "$port" ]; then
                answer=OK
                break
            fi
        done < "$MAP"
    fi
    echo "$answer"
done
