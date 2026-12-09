#!/bin/sh
set -eu
umask 077
mkdir -p "$APACHE_RUN_DIR" "$APP_DATA_DIR/sessions"
test -w "$APP_DATA_DIR" && test -w "$APP_DATA_DIR/sessions" || {
    printf '%s\n' 'The BeagleTrack volume must be writable by www-data (UID 33).' >&2
    exit 1
}
exec "$@"
