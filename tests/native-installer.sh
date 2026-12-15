#!/usr/bin/env bash
set -Eeuo pipefail

[[ ${BEAGLETRACK_NATIVE_FIXTURE:-} == 1 && -f /.dockerenv && $(< /proc/1/comm) == systemd ]] ||
    { printf '%s\n' 'Use a fresh disposable Debian 13 container with systemd as PID 1.' >&2; exit 1; }
release=$(realpath "${1:?Pass the extracted native package directory}")
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT

export BEAGLETRACK_PORT=18082
export BEAGLETRACK_BIND_IP
BEAGLETRACK_BIND_IP=$(ip -o -4 addr show scope global | awk 'NR==1 {sub("/.*","",$4); print $4}')
export BEAGLETRACK_ALLOWED_NETWORK
BEAGLETRACK_ALLOWED_NETWORK="$(ip -4 route show default | awk 'NR==1 {print $3}')/32"
[[ -n $BEAGLETRACK_BIND_IP && $BEAGLETRACK_ALLOWED_NETWORK != /32 ]]

expect_failure() {
    if "$@"; then
        printf 'Unexpected success: %s\n' "$*" >&2
        return 1
    fi
}

before=$(sha256sum /var/lib/dpkg/status)
[[ ! -e /opt/beagletrack && ! -e /var/lib/beagletrack && ! -e /etc/beagletrack ]]
expect_failure env BEAGLETRACK_APT_CONSENT=no bash "$release/install.sh"
expect_failure env -u BEAGLETRACK_APT_CONSENT bash "$release/install.sh" </dev/null
printf '%s\n' n | expect_failure script -qefc "env -u BEAGLETRACK_APT_CONSENT bash '$release/install.sh'" /dev/null
[[ $(sha256sum /var/lib/dpkg/status) == "$before" ]]
[[ ! -e /run/lock/beagletrack-install.lock && ! -e /opt/beagletrack && ! -e /var/lib/beagletrack && ! -e /etc/beagletrack ]]

systemd-socket-activate --listen="127.0.0.1:$BEAGLETRACK_PORT" /bin/cat >"$work/socket.log" 2>&1 &
listener=$!
for (( attempt=0; attempt<40; attempt++ )); do
    grep -q '^Listening' "$work/socket.log" && break
    sleep .1
done
expect_failure env BEAGLETRACK_APT_CONSENT=yes bash "$release/install.sh" >"$work/port.log" 2>&1
kill "$listener"
wait "$listener" || true
grep -q 'already has a listener' "$work/port.log"
[[ $(sha256sum /var/lib/dpkg/status) == "$before" ]]

mkdir "$work/bin"
cat >"$work/bin/apt-get" <<'EOF'
#!/bin/sh
printf '%s\n' "$1" >> "$APT_CALLS"
exec /usr/bin/apt-get "$@"
EOF
chmod +x "$work/bin/apt-get"
export APT_CALLS="$work/apt-calls"
export PATH="$work/bin:$PATH"
BEAGLETRACK_APT_CONSENT=yes bash "$release/install.sh"
[[ $(<"$APT_CALLS") == $'update\ninstall' ]]
: > "$APT_CALLS"
bash "$release/install.sh"
[[ ! -s $APT_CALLS ]]

url="http://$BEAGLETRACK_BIND_IP:$BEAGLETRACK_PORT"
export APP_DATA_DIR=/var/lib/beagletrack
export APP_CONFIG_FILE=/etc/beagletrack/beagletrack.ini
[[ $(curl --noproxy '*' -fsS "$url/?api=health") == '{"ok":true}' ]]
if [[ -n ${2:-} ]]; then
    printf 'synthetic-native-test-password\n' | php8.4 "$2" "$url" stable-native-fixture --setup
else
    printf 'synthetic-native-test-password\nsynthetic-native-test-password\n' |
        runuser -u www-data -- php8.4 /opt/beagletrack/bin/admin.php init stable-native-fixture
fi

cp "$release"/deploy/systemd/* /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now beagletrack-refresh.timer
original_config=$(sha256sum "$APP_CONFIG_FILE")
printf '%s\n' REMOVE | script -qefc "bash '$release/uninstall.sh'" /dev/null
[[ ! -e /opt/beagletrack && ! -e /etc/apache2/sites-available/beagletrack.conf ]]
[[ ! -e /etc/php/8.4/fpm/pool.d/beagletrack.conf && ! -e /etc/systemd/system/beagletrack-refresh.timer ]]
[[ -f $APP_DATA_DIR/beagletrack.sqlite && $(sha256sum "$APP_CONFIG_FILE") == "$original_config" ]]
systemctl is-active --quiet apache2
systemctl is-active --quiet php8.4-fpm
bash "$release/install.sh"
[[ ! -s $APT_CALLS && $(sha256sum "$APP_CONFIG_FILE") == "$original_config" ]]
runuser -u www-data -- php8.4 -r 'require "/opt/beagletrack/app/bootstrap.php"; exit(adminExists(database()) ? 0 : 1);'

expect_failure sh -c 'printf "%s\n" REMOVE cancel | script -qefc "$1" /dev/null' sh "bash '$release/uninstall.sh' --purge-data"
[[ -f $APP_DATA_DIR/beagletrack.sqlite ]]
printf '%s\n' REMOVE 'DELETE DATA' | script -qefc "bash '$release/uninstall.sh' --purge-data" /dev/null
[[ ! -e $APP_DATA_DIR && ! -e /etc/beagletrack && ! -e /opt/beagletrack ]]
printf '%s\n' 'Native APT consent, port conflict, setup, preservation, reinstall and purge passed.'

if [[ -n ${3:-} ]]; then
    bash "$3/install.sh"
    printf '%s\n' synthetic-upgrade-password synthetic-upgrade-password |
        runuser -u www-data -- php8.4 /opt/beagletrack/bin/admin.php init upgrade-fixture
    original_config=$(sha256sum "$APP_CONFIG_FILE")
    runuser -u www-data -- php8.4 -r '
        require "/opt/beagletrack/app/bootstrap.php";
        $db=database();
        if ($db->query("PRAGMA user_version")->fetchColumn()!==9) exit(1);
        saveSeedbox($db,["origin"=>"http://192.168.150.10:9091","client"=>"transmission",
            "username"=>"upgrade-fixture","api_key"=>"seedbox-fixture"]);
    '
    printf '%s\n' REMOVE | script -qefc "bash '$release/uninstall.sh'" /dev/null
    [[ -f $APP_DATA_DIR/beagletrack.sqlite && $(sha256sum "$APP_CONFIG_FILE") == "$original_config" ]]
    bash "$release/install.sh"
    [[ $(sha256sum "$APP_CONFIG_FILE") == "$original_config" ]]
    [[ $(curl --noproxy '*' -fsS "$url/?api=health") == '{"ok":true}' ]]
    runuser -u www-data -- php8.4 -r '
        require "/opt/beagletrack/app/bootstrap.php";
        $db=database();
        $admin=$db->query("SELECT username,password_hash FROM admins WHERE id=1")->fetch();
        exit($db->query("PRAGMA user_version")->fetchColumn()===10
            && $admin["username"]==="upgrade-fixture"
            && password_verify("synthetic-upgrade-password",$admin["password_hash"])
            && decryptSecret($db->query("SELECT secret FROM seedbox")->fetchColumn())==="seedbox-fixture" ? 0 : 1);
    '
    printf '%s\n' 'Native v1.0.5 upgrade retained the administrator, config and encrypted credential.'
fi
