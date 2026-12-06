# =============================================================================
# LMS Platform - self-contained single-container image
#
# Author: Tim Rice
#
# Apache 2.4, PHP 8.5 and MariaDB in one image, started by docker/entrypoint.sh.
#
#   docker compose build
#   docker compose up -d
# =============================================================================

# Remux-only static ffmpeg (no codecs) for docker/lms-build-hls.sh.
# Release tarball pinned by hash.
FROM debian:trixie-slim AS ffmpeg-build
ARG FFMPEG_VERSION=9.0.2
ARG FFMPEG_SHA256=8c3850283eb25fa026482078a04051e0be17347b09ef81a0849bec15a96e002e
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends ca-certificates curl xz-utils build-essential pkg-config; \
    curl -fsSL -o /tmp/ffmpeg.tar.xz "https://ffmpeg.org/releases/ffmpeg-${FFMPEG_VERSION}.tar.xz"; \
    echo "${FFMPEG_SHA256}  /tmp/ffmpeg.tar.xz" | sha256sum -c -; \
    mkdir /src; \
    tar -xJf /tmp/ffmpeg.tar.xz -C /src --strip-components=1; \
    cd /src; \
    ./configure --prefix=/opt/ffmpeg --disable-everything --disable-autodetect --disable-doc \
        --disable-debug --disable-network --disable-x86asm --disable-ffplay --disable-ffprobe \
        --enable-static --disable-shared \
        --enable-protocol=file --enable-demuxer=mov --enable-muxer=hls --enable-muxer=mp4 \
        --enable-parser=h264 --enable-parser=hevc --enable-parser=aac --enable-parser=ac3 \
        --enable-bsf=aac_adtstoasc --enable-bsf=extract_extradata; \
    make -j"$(nproc)"; \
    make install; \
    strip /opt/ffmpeg/bin/ffmpeg

FROM debian:trixie-slim

LABEL maintainer="Tim Rice"
LABEL org.opencontainers.image.title="LMS Platform"
LABEL org.opencontainers.image.description="Self-contained LMS (Apache, PHP 8.5, MariaDB)"

ENV DEBIAN_FRONTEND=noninteractive \
    APACHE_RUN_USER=www-data \
    APACHE_RUN_GROUP=www-data \
    APACHE_LOG_DIR=/var/log/apache2 \
    APACHE_RUN_DIR=/var/run/apache2 \
    APACHE_LOCK_DIR=/var/lock/apache2 \
    APACHE_PID_FILE=/var/run/apache2/apache2.pid

# Apache, PHP 8.5 (Sury repo), MariaDB and tooling.
# PHP_MIN_VERSION is a floor, not a pin: Sury keeps only the newest patch.
ARG PHP_MIN_VERSION=8.5.13
# Expected fingerprint of the deb.sury.org signing key.
ARG SURY_KEY_FPR=15058500A0235D97F5D10063B188E2B695BD4743
RUN set -eux; \
    apt-get update; \
    apt-get -y upgrade; \
    apt-get install -y --no-install-recommends \
        ca-certificates curl gnupg lsb-release apt-transport-https \
        openssl unzip cron tzdata; \
    curl -fsSL https://packages.sury.org/php/apt.gpg -o /usr/share/keyrings/sury-php.gpg; \
    gpg --show-keys --with-colons /usr/share/keyrings/sury-php.gpg \
        | awk -F: '$1=="fpr"{print $10}' | grep -qx "${SURY_KEY_FPR}" \
        || { echo "The PHP repository signing key does not match SURY_KEY_FPR. If the repository rotated its key, verify the new fingerprint at https://deb.sury.org and pass it with --build-arg SURY_KEY_FPR=..." >&2; exit 1; }; \
    echo "deb [signed-by=/usr/share/keyrings/sury-php.gpg] https://packages.sury.org/php $(lsb_release -sc) main" \
        > /etc/apt/sources.list.d/sury-php.list; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        apache2 \
        libapache2-mod-php8.5 \
        php8.5 \
        php8.5-cli \
        php8.5-mysql \
        php8.5-mbstring \
        php8.5-xml \
        php8.5-curl \
        php8.5-gd \
        php8.5-zip \
        php8.5-intl \
        php8.5-bcmath \
        mariadb-server \
        mariadb-client \
        libapache2-mod-security2 \
        modsecurity-crs; \
    php -r 'exit(version_compare(PHP_VERSION, $argv[1], ">=") ? 0 : 1);' "${PHP_MIN_VERSION}"; \
    apt-get clean; \
    rm -rf /var/lib/apt/lists/*

# WeasyPrint for lesson PDFs; the template asks for DejaVu by name.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        weasyprint \
        fonts-dejavu-core; \
    apt-get clean; \
    rm -rf /var/lib/apt/lists/*

COPY docker/pdf/build_pdf.py          /usr/local/lib/lms/build_pdf.py
COPY docker/pdf/render_queue.py       /usr/local/lib/lms/render_queue.py
COPY docker/pdf/default-logo.png      /usr/local/lib/lms/default-logo.png
COPY docker/lms-build-lesson-pdfs.sh  /usr/local/bin/lms-build-lesson-pdfs.sh
COPY --from=ffmpeg-build /opt/ffmpeg/bin/ffmpeg /usr/local/bin/lms-ffmpeg
COPY docker/lms-build-hls.sh          /usr/local/bin/lms-build-hls.sh
COPY docker/lms-node-tls-sync.sh      /usr/local/sbin/lms-node-tls-sync
COPY docker/lms-waf-install.py        /usr/local/sbin/lms-waf-install
RUN set -eux; \
    chmod 0755 /usr/local/sbin/lms-node-tls-sync /usr/local/sbin/lms-waf-install; \
    mkdir -p /etc/apache2/lms-node-tls/certs; touch /etc/apache2/lms-node-tls/nodes.conf; \
    echo 'RemoteIPInternalProxy 127.0.0.1' > /etc/apache2/lms-trusted-proxies.conf; \
    echo '# Written at start-up from LAB_URL.' > /etc/apache2/lms-lab-host.conf; \
    chmod 0644 /usr/local/lib/lms/build_pdf.py /usr/local/lib/lms/render_queue.py \
               /usr/local/lib/lms/default-logo.png; \
    chmod 0755 /usr/local/bin/lms-build-lesson-pdfs.sh /usr/local/bin/lms-ffmpeg /usr/local/bin/lms-build-hls.sh; \
    mkdir -p /var/cache/lms; \
    chown www-data:www-data /var/cache/lms

# Composer, pinned by SHA-256. Raise both values together
# (checksums: https://getcomposer.org/download/).
ARG COMPOSER_VERSION=2.11.3
ARG COMPOSER_SHA256=04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec
RUN set -eux; \
    curl -fsSL -o /usr/local/bin/composer "https://getcomposer.org/download/${COMPOSER_VERSION}/composer.phar"; \
    echo "${COMPOSER_SHA256}  /usr/local/bin/composer" | sha256sum -c -; \
    chmod 0755 /usr/local/bin/composer

# Apache modules. The app listens on 8080 behind a proxy.
RUN set -eux; \
    a2enmod rewrite headers remoteip expires proxy proxy_http proxy_wstunnel ssl; \
    a2dismod -f autoindex status || true; \
    sed -ri 's/^Listen 80$/Listen 8080/' /etc/apache2/ports.conf; \
    a2dissite 000-default || true

COPY docker/apache-vhost.conf   /etc/apache2/sites-available/lms.conf
COPY docker/php-hardening.ini   /etc/php/8.5/apache2/conf.d/99-lms-hardening.ini
COPY docker/php-hardening.ini   /etc/php/8.5/cli/conf.d/99-lms-hardening.ini
COPY docker/mariadb-tuning.cnf  /etc/mysql/mariadb.conf.d/99-lms-tuning.cnf
COPY docker/lms.cron            /etc/cron.d/lms

# ModSecurity baseline. LMS rule files live on the persistent volume;
# the engine defaults to DetectionOnly.
COPY docker/modsecurity/modsecurity.conf /etc/modsecurity/modsecurity.conf
COPY docker/modsecurity/security2.conf   /etc/apache2/mods-available/security2.conf
RUN set -eux; \
    a2ensite lms; \
    mkdir -p /etc/modsecurity/lms /var/cache/modsecurity; \
    a2enmod security2; \
    chmod 644 /etc/cron.d/lms

# Application code and PHP dependencies.
COPY src/web/ /var/www/html/
# --build-arg LMS_AUDIT_STRICT=1 fails the build on a dependency advisory;
# the default only reports it.
ARG LMS_AUDIT_STRICT=0
RUN set -eux; \
    if [ -f /var/www/html/composer.json ]; then \
        # Composer needs putenv, which the runtime hardening disables.
        COMPOSER="php -d disable_functions= $(command -v composer)"; \
        ${COMPOSER} install --no-dev --no-interaction --no-progress \
            --optimize-autoloader --working-dir=/var/www/html; \
        if ! ${COMPOSER} audit --locked --no-dev --no-interaction --working-dir=/var/www/html; then \
            echo "WARNING: a PHP dependency has a published security advisory (see above). Update to the newest LMS release." >&2; \
            [ "${LMS_AUDIT_STRICT}" != "1" ] || exit 1; \
        fi; \
    fi; \
    # Apache's default landing page
    rm -f /var/www/html/index.html; \
    # Code is root-owned and read-only to the web user; all writes go to
    # /persistent.
    chown -R root:root /var/www/html; \
    chmod -R u=rwX,go=rX /var/www/html

# Tabletop scenarios. Keep them out of the web root: scenario.json holds
# the answer key.
COPY ttx/ /opt/ttx/
RUN chmod -R a-w /opt/ttx

COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod 755 /usr/local/bin/entrypoint.sh

EXPOSE 8080
STOPSIGNAL SIGTERM

HEALTHCHECK --interval=30s --timeout=10s --start-period=60s --retries=3 \
    CMD curl -fsS http://localhost:8080/auth/login.php > /dev/null || exit 1

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
