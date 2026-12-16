FROM debian:trixie-20261123-slim@sha256:8aa5a7bf5a1955bddbe7d74fcdd0b91ab30e74362a8b73af672b0481b35b44a0 AS runtime

# Snapshot sources retain Debian signature checks and make OS patches reproducible.
ARG DEBIAN_SNAPSHOT=20261211T180000Z
ARG DEBIAN_SHADOW_SNAPSHOT=20261216T120000Z
RUN set -eu; \
    printf 'deb [check-valid-until=no] http://snapshot.debian.org/archive/debian/%s/ trixie main\ndeb [check-valid-until=no] http://snapshot.debian.org/archive/debian-security/%s/ trixie-security main\n' \
        "$DEBIAN_SNAPSHOT" "$DEBIAN_SNAPSHOT" > /etc/apt/sources.list; \
    rm /etc/apt/sources.list.d/debian.sources; \
    apt-get update; \
    DEBIAN_FRONTEND=noninteractive apt-get upgrade -y --no-install-recommends; \
    DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
        apache2 ca-certificates libapache2-mod-php8.4 php8.4-curl php8.4-sqlite3 php8.4-xml php8.4-mbstring; \
    printf 'deb [check-valid-until=no] http://snapshot.debian.org/archive/debian-security/%s/ trixie-security main\n' \
        "$DEBIAN_SHADOW_SNAPSHOT" > /etc/apt/sources.list.d/shadow-security.list; \
    apt-get update; \
    DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
        login.defs=1:4.17.5-0+deb13u1 passwd=1:4.17.5-0+deb13u1; \
    rm /etc/apt/sources.list.d/shadow-security.list; \
    a2dismod -f mpm_event; \
    a2enmod mpm_prefork php8.4; \
    sed -i 's|^ErrorLog .*|ErrorLog /proc/self/fd/2|' /etc/apache2/apache2.conf; \
    apt-get clean; \
    rm -rf /var/lib/apt/lists/* /var/cache/apt/archives/* /var/log/apt/*

# Copy the merged runtime so replaced Debian base binaries do not ship twice.
FROM scratch
COPY --from=runtime / /

LABEL org.opencontainers.image.title="BeagleTrack" \
      org.opencontainers.image.description="Self-hosted tracker account dashboard" \
      org.opencontainers.image.url="https://www.beaglestack.com/beagletrack/" \
      org.opencontainers.image.source="https://github.com/beaglestack/BeagleTrack"

ENV APP_DATA_DIR=/var/lib/beagletrack \
    APACHE_RUN_DIR=/tmp/apache2 \
    APACHE_LOCK_DIR=/tmp/apache2 \
    APACHE_PID_FILE=/tmp/apache2/apache2.pid \
    APACHE_LOG_DIR=/tmp/apache2 \
    APACHE_RUN_USER=www-data \
    APACHE_RUN_GROUP=www-data \
    BEAGLETRACK_ALLOWED_NETWORKS="127.0.0.0/8 10.0.0.0/8 172.16.0.0/12 192.168.0.0/16"

WORKDIR /opt/beagletrack
COPY --chown=root:root app/ app/
COPY --chown=root:root public/ public/
COPY --chown=root:root bin/ bin/
COPY LICENSE THIRD_PARTY_NOTICES.md ./
COPY docs/SOURCE.md docs/runtime-source-index.tsv docs/
COPY --chmod=644 deploy/docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY --chmod=644 deploy/docker/php.ini /etc/php/8.4/apache2/conf.d/99-beagletrack.ini
COPY --chmod=644 deploy/docker/php.ini /etc/php/8.4/cli/conf.d/99-beagletrack.ini
COPY --chmod=755 deploy/docker/start.sh /usr/local/bin/beagletrack-start
RUN printf 'Listen 8080\n' > /etc/apache2/ports.conf \
    && find app public bin -type d -exec chmod 0755 {} + \
    && find app public bin -type f -exec chmod 0644 {} + \
    && install -d -o www-data -g www-data -m 0700 /var/lib/beagletrack /var/lib/beagletrack/sessions \
    && php -r 'require "app/bootstrap.php"; $checks = installationChecks(); exit($checks["version"] && $checks["extensions"] ? 0 : 1);'

USER www-data
EXPOSE 8080
STOPSIGNAL SIGWINCH
HEALTHCHECK --interval=30s --timeout=4s --start-period=10s --retries=3 \
    CMD ["php", "-r", "$r=@file_get_contents('http://127.0.0.1:8080/?api=health'); exit($r === '{\"ok\":true}' ? 0 : 1);"]
ENTRYPOINT ["beagletrack-start"]
CMD ["apache2", "-D", "FOREGROUND"]
