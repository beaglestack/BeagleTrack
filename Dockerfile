FROM php:8.4.28-apache-bookworm@sha256:4920870fe522bc33b79781364545992d5a2c7f2a80ae06ff3ac657c486f2b8fb

LABEL org.opencontainers.image.title="BeagleTrack" \
      org.opencontainers.image.description="Self-hosted tracker account dashboard" \
      org.opencontainers.image.url="https://www.beaglestack.com/beagletrack/" \
      org.opencontainers.image.source="https://github.com/beaglestack/BeagleTrack"

ENV APP_DATA_DIR=/var/lib/beagletrack \
    APACHE_RUN_DIR=/tmp/apache2 \
    APACHE_LOCK_DIR=/tmp/apache2 \
    APACHE_PID_FILE=/tmp/apache2/apache2.pid \
    APACHE_LOG_DIR=/var/log/apache2 \
    APACHE_RUN_USER=www-data \
    APACHE_RUN_GROUP=www-data

WORKDIR /opt/beagletrack
COPY --chown=root:root app/ app/
COPY --chown=root:root public/ public/
COPY --chown=root:root bin/ bin/
COPY LICENSE THIRD_PARTY_NOTICES.md ./
COPY --chmod=644 deploy/docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY --chmod=644 deploy/docker/php.ini /usr/local/etc/php/conf.d/beagletrack.ini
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
