#!/usr/bin/env bash
set -Eeuo pipefail
umask 027

fail() { printf '%s\n' "$*" >&2; exit 1; }
trap 'printf "Installation failed at line %s. Existing application data was preserved.\n" "$LINENO" >&2' ERR

release=v1.5.1
source_dir=$(CDPATH='' cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
application=/opt/beagletrack
data=/var/lib/beagletrack
config_dir=/etc/beagletrack
config=$config_dir/beagletrack.ini
site=/etc/apache2/sites-available/beagletrack.conf
pool=/etc/php/8.4/fpm/pool.d/beagletrack.conf
port=${BEAGLETRACK_PORT:-8082}
bind=${BEAGLETRACK_BIND_IP:-}
network=${BEAGLETRACK_ALLOWED_NETWORK:-}
marker=$application/.beagletrack-release
ownership=$config_dir/.beagletrack-managed

[[ $EUID -eq 0 ]] || fail 'Run this installer as root on Debian 13.'
[[ -r /etc/os-release ]] || fail 'Unable to identify this system.'
# Debian provides this shell-compatible file.
. /etc/os-release
[[ ${ID:-} == debian && ${VERSION_ID:-} == 13 ]] || fail 'This installer requires Debian 13.'
[[ -f $source_dir/public/index.php && -f $source_dir/app/bootstrap.php && -f $source_dir/bin/admin.php ]] ||
    fail 'Run this installer from the complete BeagleTrack release.'
for prerequisite in dpkg dpkg-query systemctl runuser install flock; do
    command -v "$prerequisite" >/dev/null || fail "Missing prerequisite: $prerequisite"
done

if [[ -t 0 ]] && command -v ip >/dev/null; then
    printf 'Available IPv4 interfaces:\n'
    ip -brief -4 address show up
    if [[ -z $bind ]]; then
        read -r -p 'IPv4 address to listen on [127.0.0.1]: ' bind
    fi
    if [[ -z ${BEAGLETRACK_PORT:-} ]]; then
        read -r -p "Listen port [$port]: " selected_port
        port=${selected_port:-$port}
    fi
fi
bind=${bind:-127.0.0.1}
if [[ $bind != 127.0.0.1 && -z $network && -t 0 ]]; then
    read -r -p 'Authorized private IPv4 network in CIDR notation: ' network
fi
network=${network:-127.0.0.1/32}

private_ipv4() {
    local a b c d
    [[ $1 =~ ^(0|[1-9][0-9]{0,2})\.(0|[1-9][0-9]{0,2})\.(0|[1-9][0-9]{0,2})\.(0|[1-9][0-9]{0,2})$ ]] || return 1
    IFS=. read -r a b c d <<< "$1"
    (( a <= 255 && b <= 255 && c <= 255 && d <= 255 )) || return 1
    (( a == 10 || (a == 172 && b >= 16 && b <= 31) || (a == 192 && b == 168) ))
}

[[ $port =~ ^[1-9][0-9]{3,4}$ ]] && (( port >= 1024 && port <= 65535 )) ||
    fail 'Listen port must be between 1024 and 65535.'
if [[ $bind != 127.0.0.1 ]]; then
    private_ipv4 "$bind" || fail 'Choose a private IPv4 address assigned to this server.'
    command -v ip >/dev/null || fail 'The ip command from iproute2 is required to discover local interfaces.'
    ip -o -4 address show up | awk -v addr="$bind" '{split($4, a, "/"); if (a[1] == addr) found=1} END {exit !found}' ||
        fail 'The selected IPv4 address is not on an active interface.'
    [[ $network =~ ^([0-9.]+)/([1-9][0-9]?)$ ]] && private_ipv4 "${BASH_REMATCH[1]}" ||
        fail 'Specify a private IPv4 CIDR in BEAGLETRACK_ALLOWED_NETWORK.'
    network_address=${network%/*}
    prefix=${network##*/}
    case "$network_address" in
        10.*) minimum_prefix=8 ;;
        172.*) minimum_prefix=12 ;;
        192.168.*) minimum_prefix=16 ;;
    esac
    (( prefix >= minimum_prefix && prefix <= 32 )) || fail 'The authorized CIDR must stay within a private IPv4 range.'
elif [[ $network != 127.0.0.1/32 ]]; then
    fail 'A loopback listener must use network 127.0.0.1/32.'
fi
expected="$release:$bind:$port:$network"

check_installation_paths() {
    local path port_hex
    for path in "$application" "$data" "$config_dir" "$config" "$site" "$pool" "$ownership"; do
        [[ ! -L $path ]] || fail "Refusing symbolic link: $path"
    done
    if [[ -e $application ]]; then
        [[ -f $marker && ! -L $marker && $(<"$marker") == "$expected" ]] ||
            fail 'An unmanaged or different BeagleTrack installation already exists.'
        [[ -f $config ]] || fail 'The existing installation is missing its configuration. Restore it from backup.'
        return
    fi
    [[ ! -e $site && ! -e $pool ]] || fail 'BeagleTrack Apache or PHP-FPM paths already exist.'
    if [[ -e $data || -e $config_dir ]]; then
        [[ -f $ownership && $(<"$ownership") == BeagleTrack ]] ||
            fail 'Existing BeagleTrack data or configuration has no valid ownership marker.'
        [[ -f $config || ! -e $data/beagletrack.sqlite ]] ||
            fail 'The database exists but the private configuration is missing. Restore the original key from backup.'
    fi
    printf -v port_hex '%04X' "$port"
    if awk -v port="$port_hex" '$4=="0A" && $2 ~ ":" port "$" {busy=1} END {exit !busy}' /proc/net/tcp /proc/net/tcp6; then
        fail "TCP port $port already has a listener. Choose an unused port."
    fi
}
check_installation_paths

dependency_requirements=(
    'apache2 2.4.72'
    'ca-certificates 20230311'
    'curl 7.85'
    'php8.4-cli 8.4.0'
    'php8.4-fpm 8.4.0'
    'php8.4-curl 8.4.0'
    'php8.4-sqlite3 8.4.0'
    'php8.4-xml 8.4.0'
    'php8.4-mbstring 8.4.0'
)

check_dependencies() {
    local requirement package minimum status version
    needed=()
    for requirement in "${dependency_requirements[@]}"; do
        read -r package minimum <<< "$requirement"
        IFS=$'\t' read -r status version < <(dpkg-query -W -f='${db:Status-Status}\t${Version}\n' "$package" 2>/dev/null || true) || true
        if [[ $status != installed ]]; then
            printf '  %s: not installed (requires at least %s)\n' "$package" "$minimum" >&2
        elif ! dpkg --compare-versions "$version" ge "$minimum"; then
            printf '  %s: installed %s, requires at least %s\n' "$package" "$version" "$minimum" >&2
        else
            continue
        fi
        needed+=("$package")
    done
}

check_dependencies
if (( ${#needed[@]} )); then
    printf 'BeagleTrack needs the packages listed above. APT may also install their required dependencies.\n' >&2
    case "${BEAGLETRACK_APT_CONSENT:-}" in
        yes) ;;
        '')
            [[ -t 0 ]] || fail 'APT consent required. Set BEAGLETRACK_APT_CONSENT=yes to authorize it explicitly.'
            read -r -p 'Allow apt-get update and installation of these packages? [y/N] ' consent
            [[ $consent == y || $consent == Y ]] || fail 'Installation cancelled.'
            ;;
        *) fail 'Installation cancelled. APT consent was not granted.' ;;
    esac
    command -v apt-get >/dev/null || fail 'APT is unavailable.'
fi

exec 9>/run/lock/beagletrack-install.lock
flock -n 9 || fail 'Another BeagleTrack installation is in progress.'
check_installation_paths

if (( ${#needed[@]} )); then
    apt-get update
    DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends "${needed[@]}"
    check_dependencies
    (( ${#needed[@]} == 0 )) || fail 'Some required package versions are still unavailable.'
fi

php8.4 -r '
    if (PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 80500 || !in_array("argon2id", password_algos(), true)) exit(1);
    foreach (["pdo_sqlite", "sqlite3", "sodium", "curl", "session", "json", "filter", "dom", "mbstring"] as $extension) {
        if (!extension_loaded($extension)) exit(1);
    }
    if (version_compare(curl_version()["version"], "7.85.0", "<")) exit(1);
' || fail 'PHP 8.4, Argon2id or a required extension is unavailable.'

scratch=$(mktemp -d /opt/beagletrack-install.XXXXXX)
trap 'rm -rf -- "$scratch"' EXIT

if [[ ! -e $application ]]; then
    install -d -o root -g www-data -m 0750 "$scratch/application"
    cp -R -- "$source_dir/app" "$source_dir/bin" "$source_dir/public" "$scratch/application/"
    chown -R root:www-data "$scratch/application"
    find "$scratch/application" -type d -exec chmod 0750 {} +
    find "$scratch/application" -type f -exec chmod 0640 {} +
    printf '%s\n' "$expected" > "$scratch/application/.beagletrack-release"

    install -d -o root -g www-data -m 0750 "$config_dir"
    printf 'BeagleTrack\n' > "$ownership"
    install -d -o root -g www-data -m 2770 "$data"
    install -d -o root -g www-data -m 2750 "$data/connectors.d" "$data/languages"
    install -d -o www-data -g www-data -m 0700 "$data/sessions"
    if [[ ! -f $config ]]; then
        (
            umask 077
            php8.4 -r 'printf("APP_ENCRYPTION_KEY=\"%s\"\n", base64_encode(random_bytes(32))); printf("APP_SESSION_NAMESPACE=\"%s\"\n", bin2hex(random_bytes(8)));'
            printf 'APP_COOKIE_SECURE=auto\nAPP_ALLOWED_API_HOSTS=""\nAPP_ALLOWED_SEEDBOX_ORIGINS=""\n'
        ) > "$scratch/beagletrack.ini"
        install -o root -g www-data -m 0640 "$scratch/beagletrack.ini" "$config"
    fi
    mv -T -- "$scratch/application" "$application"
fi

if [[ ! -e $pool ]]; then
    cat > "$scratch/php-pool.conf" <<EOF
[beagletrack]
; Managed by BeagleTrack
user = www-data
group = www-data
listen = /run/php/beagletrack.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = ondemand
pm.max_children = 4
env[APP_DATA_DIR] = $data
env[APP_CONFIG_FILE] = $config
php_admin_value[session.save_path] = $data/sessions
php_admin_value[session.gc_maxlifetime] = 28800
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = on
php_admin_flag[expose_php] = off
php_admin_flag[file_uploads] = off
php_admin_value[post_max_size] = 8M
security.limit_extensions = .php
EOF
    install -m 0644 "$scratch/php-pool.conf" "$pool"
fi

if [[ ! -e $site ]]; then
    cat > "$scratch/apache-site.conf" <<EOF
# Managed by BeagleTrack
Listen $bind:$port
<VirtualHost $bind:$port>
    ServerName $bind
    DocumentRoot "$application/public"
    DirectoryIndex index.php
    LimitRequestBody 8388608
    <Directory "$application/public">
        Options -Indexes -Includes -ExecCGI
        AllowOverride None
        <RequireAny>
            Require local
            Require ip $network
        </RequireAny>
        <Files "index.php">
            SetHandler "proxy:unix:/run/php/beagletrack.sock|fcgi://localhost/"
        </Files>
    </Directory>
</VirtualHost>
EOF
    install -m 0644 "$scratch/apache-site.conf" "$site"
fi

runuser -u www-data -- env APP_DATA_DIR="$data" APP_CONFIG_FILE="$config" php8.4 -r '
    require $argv[1];
    encryptionKey();
    $file = setting("APP_DATA_DIR", DEFAULT_DATA_DIR) . "/beagletrack.sqlite";
    if (is_link($file)) exit(1);
    if (file_exists($file)) {
        $existing = new SQLite3($file, SQLITE3_OPEN_READONLY);
        if (!in_array($existing->querySingle("PRAGMA user_version"), range(1, BEAGLETRACK_SCHEMA_VERSION), true)) {
            fwrite(STDERR, "The existing database schema is unsupported.\n");
            exit(1);
        }
    }
    database();
' "$application/app/bootstrap.php"
a2enmod proxy_fcgi setenvif >/dev/null
php-fpm8.4 -t
a2ensite beagletrack >/dev/null
apache2ctl configtest
systemctl enable --now php8.4-fpm apache2
systemctl reload php8.4-fpm apache2

health=$(curl --noproxy '*' -fsS --retry 3 --max-time 5 "http://$bind:$port/?api=health")
[[ $health == '{"ok":true}' ]] || fail 'Application health check failed.'
printf 'BeagleTrack %s is available on http://%s:%s/ (authorized network %s).\n' "$release" "$bind" "$port" "$network"
printf 'Open this address to set up the first administrator or sign in.\n'
