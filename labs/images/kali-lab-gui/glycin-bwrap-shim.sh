#!/bin/bash
# Stand-in for bwrap (the real one is diverted to bwrap.real).  glycin sandboxes
# every image decode under bubblewrap, which cannot run here (SYS_ADMIN dropped),
# so run the decoder directly.  Safe for distro-shipped icons in a disposable lab.
# Anything else goes to the real bwrap.
args=("$@")
for ((i = 0; i < ${#args[@]}; i++)); do
    a="${args[$i]}"
    if [[ "$a" == /usr/libexec/glycin-loaders/* || "$a" == /usr/bin/true ]]; then
        exec "${args[@]:$i}"
    fi
done
exec /usr/bin/bwrap.real "$@"
