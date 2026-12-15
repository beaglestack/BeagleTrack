# Install BeagleTrack on Debian 13

For the 1.5.1 candidate, build or obtain the verified native ZIP for the candidate commit. The installer provisions PHP 8.4 with DOM, cURL, SQLite, Sodium and mbstring. See the [release report](BEAGLETRACK_1.5.1_RELEASE_REPORT.md) for availability.

## Prerequisites

Use Debian 13 with systemd and an account with `sudo` or root access. Verify and extract the [native PHP package](docs/INSTALL-PHP.md). The installer creates a dedicated Apache listener and PHP-FPM pool. Use the interface and network prompts for direct browser access. The default listener is `127.0.0.1:8082`.

## Install

From the extracted release directory:

```sh
sudo bash ./install.sh
```

The installer checks installed package versions first. If APT is needed, it lists the missing or outdated packages and asks permission before refreshing indexes or installing them. Use `BEAGLETRACK_APT_CONSENT=yes` to grant that permission for an unattended install. A refusal stops the install before it writes BeagleTrack files. Keep Debian security updates current through your normal maintenance process.

For an unattended install, set the address, unused port and authorized network explicitly. Substitute your server's private IPv4 address and client network.

```sh
sudo BEAGLETRACK_BIND_IP=192.168.1.20 BEAGLETRACK_PORT=8082 \
  BEAGLETRACK_ALLOWED_NETWORK=192.168.1.0/24 bash ./install.sh
```

Open the address printed by the installer. The first visitor admitted by Apache can create the administrator using a username and matching passwords. Complete this step while the server is reachable only from a trusted network. Use a narrower CIDR, such as a single trusted workstation address with `/32`, where appropriate. See [CONFIGURATION.md](CONFIGURATION.md#network-access) for HTTPS reverse proxy configuration.

You can also create the first administrator from an interactive terminal. The command prompts for the password and confirmation.

```sh
sudo -u www-data env APP_DATA_DIR=/var/lib/beagletrack APP_CONFIG_FILE=/etc/beagletrack/beagletrack.ini \
  php8.4 /opt/beagletrack/bin/admin.php init example-admin
```

The installer copies the app to `/opt/beagletrack`, stores SQLite in `/var/lib/beagletrack` and keeps private configuration and the encryption key in `/etc/beagletrack`. It makes no firewall or NAT changes.

## Background refresh

An open authenticated page can check for due tracker updates. To run refreshes with browsers closed, install the supplied systemd units as root from the extracted release:

```sh
sudo install -m 0644 deploy/systemd/beagletrack-refresh.service deploy/systemd/beagletrack-refresh.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now beagletrack-refresh.timer
systemctl list-timers beagletrack-refresh.timer
```

## Backup, restore and upgrades

Store database backups outside the document root. Run the application backup as the service account and use a new filename:

```sh
sudo install -d -o www-data -g www-data -m 0700 /var/backups/beagletrack
sudo -u www-data env APP_DATA_DIR=/var/lib/beagletrack APP_CONFIG_FILE=/etc/beagletrack/beagletrack.ini \
  php /opt/beagletrack/bin/admin.php backup /var/backups/beagletrack/example.sqlite
```

Keep a separate protected copy of `/etc/beagletrack/beagletrack.ini`, plus `connectors.d/` and `languages/` under the data directory. The encryption key is needed to recover stored credentials. Sessions are disposable.

Before any update, preserve the current application and backup the database and settings. Follow the upgrade instructions for the target release. Restore only to an offline, authorized instance, using its original encryption key. Stop the instance's app entry point and timer first. On a dedicated host, stop Apache if that is how the app is served. This command replaces the destination database:

```sh
sudo -u www-data env APP_DATA_DIR=/var/lib/beagletrack APP_CONFIG_FILE=/etc/beagletrack/beagletrack.ini \
  php /opt/beagletrack/bin/admin.php restore < example.sqlite
```

## Uninstall

From the extracted native package, run `sudo bash ./uninstall.sh`. Review the listed paths and type `REMOVE`. The uninstaller removes BeagleTrack's dedicated site, pool, app files and supplied refresh units, while retaining the database and private configuration for reinstall.

To erase all BeagleTrack data, run `sudo bash ./uninstall.sh --purge-data` and also type `DELETE DATA`. Keep any backups you want to retain in a separate location.

## Isolated HTTP regression test

Use the [source archive](docs/SOURCE.md) or repository checkout for this procedure. The native runtime package excludes `tests/http.php`. Start an isolated PHP 8.4 built-in server with `public/` as its document root and a new private writable directory in `APP_DATA_DIR`. Set `APP_COOKIE_SECURE=0` on this loopback fixture. Run the test from the source directory in a second terminal and provide a synthetic password of at least eight characters on standard input.

```sh
php tests/http.php http://127.0.0.1:8080 fixture-admin --setup
```
