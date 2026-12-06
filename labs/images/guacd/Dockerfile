# guacd with CJK fonts, so the Kali prompt's U+327F symbol renders in SSH labs
# (guacd draws the terminal server-side).
#
# Author: Tim Rice
# Pinned by digest (the tested build); see the note in docker-compose.labs.yml.
FROM guacamole/guacd@sha256:2d266a525a72ad55d8ea7cd4ca8342a1b44075759b03660d8684821b3636a922

USER root
RUN apk add --no-cache font-noto-cjk && fc-cache -f
# Listen only on the Guacamole network, never on the lab network (see the script).
COPY --chmod=755 guacd-start.sh /usr/local/bin/guacd-start.sh
USER guacd
ENTRYPOINT ["/usr/local/bin/guacd-start.sh"]
HEALTHCHECK --interval=5m --timeout=5s CMD nc -z "$(cat /tmp/guacd-bind)" 4822 || exit 1
