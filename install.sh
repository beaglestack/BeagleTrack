#!/usr/bin/env bash
set -Eeuo pipefail
umask 027

fail() { printf '%s\n' "$*" >&2; exit 1; }
trap 'printf "Installation failed at line %s. Existing application data was preserved.\n" "$LINENO" >&2' ERR

release=RC01
source_dir=$(CDPATH='' cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
application=/opt/beagletrack
data=/var/lib/beagletrack
config_dir=/etc/beagletrack
config=$config_dir/beagletrack.ini
site=/etc/apache2/sites-available/beagletrack.conf
pool=/etc/php/8.4/fpm/pool.d/beagletrack.conf
port=${BEAGLETRACK_PORT:-8082}
marker=$application/.beagletrack-release
expected="$release:$port"

[[ $EUID -eq 0 ]] || fail 'Run this installer as root on Debian 13.'
[[ -r /etc/os-release ]] || fail 'Unable to identify this system.'
# Debian provides this shell-compatible file.
. /etc/os-release
[[ ${ID:-} == debian && ${VERSION_ID:-} == 13 ]] || fail 'This installer requires Debian 13.'
[[ $port =~ ^[0-9]{4,5}$ ]] || fail 'BEAGLETRACK_PORT must be between 1024 and 65535.'
(( 10#$port >= 1024 && 10#$port <= 65535 )) || fail 'BEAGLETRACK_PORT must be between 1024 and 65535.'
[[ ${port:0:1} != 0 ]] || fail 'BEAGLETRACK_PORT must be written without leading zeroes.'
[[ -f $source_dir/public/index.php && -f $source_dir/app/bootstrap.php && -f $source_dir/bin/admin.php ]] ||
    fail 'Run this installer from the complete BeagleTrack release.'
for prerequisite in apt-get systemctl runuser install flock; do
    command -v "$prerequisite" >/dev/null || fail "Missing prerequisite: $prerequisite"
done

exec 9>/run/lock/beagletrack-install.lock
flock -n 9 || fail 'Another BeagleTrack installation is in progress.'

for path in "$application" "$data" "$config_dir" "$config" "$site" "$pool"; do
    [[ ! -L $path ]] || fail "Refusing symbolic link: $path"
done
if [[ -e $application ]]; then
    [[ -f $marker && ! -L $marker && $(<"$marker") == "$expected" ]] ||
        fail 'An unmanaged or different BeagleTrack installation already exists.'
    [[ -f $config ]] || fail 'The existing installation is missing its configuration. Restore it from backup.'
else
    [[ ! -e $data && ! -e $config_dir && ! -e $site && ! -e $pool ]] ||
        fail 'An existing BeagleTrack path was found. Back it up and reconcile it before installing.'
fi

apt-get update
DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends apache2 ca-certificates curl php8.4-cli php8.4-fpm php8.4-curl php8.4-sqlite3
php -r '
    if (PHP_VERSION_ID < 80400 || PHP_VERSION_ID >= 80500 || !in_array("argon2id", password_algos(), true)) exit(1);
    foreach (["pdo_sqlite", "sqlite3", "sodium", "curl"] as $extension) {
        if (!extension_loaded($extension)) exit(1);
    }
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

    install -d -o root -g www-data -m 2770 "$data"
    install -d -o root -g www-data -m 2750 "$data/connectors.d" "$data/languages"
    install -d -o www-data -g www-data -m 0700 "$data/sessions"
    install -d -o root -g www-data -m 0750 "$config_dir"
    (
        umask 077
        php -r 'printf("APP_ENCRYPTION_KEY=\"%s\"\n", base64_encode(random_bytes(32))); printf("APP_SESSION_NAMESPACE=\"%s\"\n", bin2hex(random_bytes(8)));'
        printf 'APP_COOKIE_SECURE=auto\nAPP_ALLOWED_API_HOSTS=""\nAPP_ALLOWED_SEEDBOX_ORIGINS=""\n'
    ) > "$scratch/beagletrack.ini"
    install -o root -g www-data -m 0640 "$scratch/beagletrack.ini" "$config"
    mv -T -- "$scratch/application" "$application"
fi

if [[ ! -e $pool ]]; then
    cat > "$scratch/php-pool.conf" <<EOF
[beagletrack]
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
Listen 127.0.0.1:$port
<VirtualHost 127.0.0.1:$port>
    ServerName localhost
    DocumentRoot "$application/public"
    DirectoryIndex index.php
    LimitRequestBody 8388608
    <Directory "$application/public">
        Options -Indexes -Includes -ExecCGI
        AllowOverride None
        Require local
        <Files "index.php">
            SetHandler "proxy:unix:/run/php/beagletrack.sock|fcgi://localhost/"
        </Files>
    </Directory>
</VirtualHost>
EOF
    install -m 0644 "$scratch/apache-site.conf" "$site"
fi

runuser -u www-data -- env APP_DATA_DIR="$data" APP_CONFIG_FILE="$config" php -r '
    require $argv[1];
    encryptionKey();
    $file = setting("APP_DATA_DIR", DEFAULT_DATA_DIR) . "/beagletrack.sqlite";
    if (is_link($file)) exit(1);
    if (file_exists($file)) {
        $existing = new SQLite3($file, SQLITE3_OPEN_READONLY);
        if ($existing->querySingle("PRAGMA user_version") !== BEAGLETRACK_SCHEMA_VERSION) {
            fwrite(STDERR, "An existing database requires a separate migration.\n");
            exit(1);
        }
    } else {
        database();
    }
' "$application/app/bootstrap.php"
a2enmod proxy_fcgi setenvif >/dev/null
php-fpm8.4 -t
a2ensite beagletrack >/dev/null
apache2ctl configtest
systemctl enable --now php8.4-fpm apache2
systemctl reload php8.4-fpm apache2

health=$(curl --noproxy '*' -fsS --retry 3 --max-time 5 "http://127.0.0.1:$port/?api=health")
[[ $health == '{"ok":true}' ]] || fail 'Application health check failed.'
printf 'BeagleTrack %s is available on http://127.0.0.1:%s/\n' "$release" "$port"
printf 'Retrieve the setup code with: sudo -u www-data env APP_DATA_DIR="%s" APP_CONFIG_FILE="%s" php "%s/bin/setup.php" token\n' "$data" "$config" "$application"
printf 'Open the address locally or use an SSH tunnel to complete setup.\n'
