#!/usr/bin/env bash
set -Eeuo pipefail

fail() { printf '%s\n' "$*" >&2; exit 1; }
source_dir=$(CDPATH='' cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
application=/opt/beagletrack
data=/var/lib/beagletrack
config=/etc/beagletrack
site=/etc/apache2/sites-available/beagletrack.conf
enabled=/etc/apache2/sites-enabled/beagletrack.conf
pool=/etc/php/8.4/fpm/pool.d/beagletrack.conf
marker=$application/.beagletrack-release
ownership=$config/.beagletrack-managed
purge=false

[[ $EUID -eq 0 ]] || fail 'Run this uninstaller as root.'
case "$#:${1:-}" in
    0:) ;;
    1:--purge-data) purge=true ;;
    *) fail 'Usage: sudo bash uninstall.sh [--purge-data]' ;;
esac
[[ -t 0 ]] || fail 'Run the uninstaller in a terminal to confirm the operation.'
exec 9>/run/lock/beagletrack-install.lock
flock -n 9 || fail 'Another BeagleTrack operation is in progress.'

for path in "$application" "$data" "$config" "$site" "$pool" "$marker" "$ownership"; do
    [[ ! -L $path ]] || fail "Refusing symbolic link: $path"
done
if [[ -f $marker && $(<"$marker") =~ ^(RC01:[0-9]+|v1\.(0\.5|5\.[01]):[0-9.]+:[0-9]+:[0-9./]+)$ ]]; then
    managed=true
elif [[ -f $ownership && $(<"$ownership") == BeagleTrack && ! -e $application ]]; then
    managed=true
else
    managed=false
fi

items=()
for path in "$application" "$site" "$pool"; do
    [[ ! -e $path ]] || items+=("$path")
done
if [[ -e $enabled || -L $enabled ]]; then
    [[ -L $enabled && $(realpath -m "$enabled") == "$site" ]] || fail "Unexpected site link: $enabled"
    items+=("$enabled")
fi
if [[ -e $site ]]; then
    grep -Fxq '    DocumentRoot "/opt/beagletrack/public"' "$site" ||
        fail "Unrecognized Apache configuration: $site"
fi
if [[ -e $pool ]]; then
    grep -Fxq '[beagletrack]' "$pool" && grep -Fxq 'listen = /run/php/beagletrack.sock' "$pool" ||
        fail "Unrecognized PHP-FPM configuration: $pool"
fi
for unit in beagletrack-refresh.service beagletrack-refresh.timer; do
    path=/etc/systemd/system/$unit
    if [[ -e $path || -L $path ]]; then
        [[ ! -L $path ]] && cmp -s "$path" "$source_dir/deploy/systemd/$unit" ||
            fail "Unrecognized systemd unit: $path"
        items+=("$path")
    fi
done
if "$purge"; then
    for path in "$config" "$data"; do
        [[ ! -e $path ]] || items+=("$path")
    done
fi
if (( ${#items[@]} == 0 )); then
    printf 'No BeagleTrack files selected for removal.\n'
    exit
fi
"$managed" || fail 'No recognized BeagleTrack installation marker. Inspect the remaining files before removing them.'

printf 'Remove the following BeagleTrack paths:\n'
printf '  %s\n' "${items[@]}"
printf 'Reload active Apache and PHP-FPM services if their BeagleTrack configurations are removed.\n'
printf 'Preserve system packages and other applications.\n'
if ! "$purge"; then
    printf 'Preserve %s and %s, including credentials, encryption keys and user data.\n' "$config" "$data"
fi
read -r -p 'Type REMOVE to continue: ' approval
[[ $approval == REMOVE ]] || fail 'Uninstallation cancelled.'
if "$purge"; then
    read -r -p 'Type DELETE DATA to permanently remove all BeagleTrack private data: ' approval
    [[ $approval == 'DELETE DATA' ]] || fail 'Uninstallation cancelled.'
fi

if [[ -f /etc/systemd/system/beagletrack-refresh.timer ]]; then
    systemctl disable --now beagletrack-refresh.timer
fi
if [[ -f /etc/systemd/system/beagletrack-refresh.service ]]; then
    systemctl stop beagletrack-refresh.service
fi
if [[ -n $(printf '%s\n' "${items[@]}" | sed -n '\|^/etc/systemd/system/|p') ]]; then
    rm -f -- /etc/systemd/system/beagletrack-refresh.service /etc/systemd/system/beagletrack-refresh.timer
    systemctl daemon-reload
fi
if [[ -e $site || -L $enabled ]]; then
    rm -f -- "$enabled" "$site"
    if systemctl is-active --quiet apache2; then
        apache2ctl configtest
        systemctl reload apache2
    fi
fi
if [[ -e $pool ]]; then
    rm -f -- "$pool"
    if systemctl is-active --quiet php8.4-fpm; then
        php-fpm8.4 -t
        systemctl reload php8.4-fpm
    fi
fi
if ! "$purge" && [[ -f $config/beagletrack.ini && -d $data ]]; then
    printf 'BeagleTrack\n' > "$ownership"
fi
rm -rf --one-file-system -- "$application"
if "$purge"; then
    rm -rf --one-file-system -- "$config" "$data"
fi
printf 'BeagleTrack uninstalled.\n'
