# Lab broker: manages disposable lab containers through the docker-socket-proxy.
# Author: Tim Rice
FROM php:8.5-cli-alpine
# PHP_MIN_VERSION is a floor, not a pin.
ARG PHP_MIN_VERSION=8.5.13
RUN php -r 'exit(version_compare(PHP_VERSION, $argv[1], ">=") ? 0 : 1);' "${PHP_MIN_VERSION}"
WORKDIR /app
COPY index.php /app/index.php
COPY seccomp-gui.json /app/seccomp-gui.json
EXPOSE 9000
CMD ["php", "-S", "0.0.0.0:9000", "/app/index.php"]
