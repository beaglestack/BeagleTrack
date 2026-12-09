# Install BeagleTrack RC01 on Debian 13

## Prerequisites

Use a Debian 13 system with systemd, working Debian package sources and an account with `sudo` or root access. Extract the complete release on that host. The installer uses a dedicated loopback Apache listener and an application-specific PHP-FPM pool. The default listener is `127.0.0.1:8082`.

## Install

From the extracted release directory:

```sh
sudo bash ./install.sh
```

The installer installs the Debian dependencies, copies application files to `/opt/beagletrack`, prepares the SQLite database and generates a new encryption key locally. It configures and validates Apache and PHP-FPM and then checks `http://127.0.0.1:8082/?api=health`. It leaves an existing managed configuration and database in place on a same-version rerun. Unmanaged paths or a different installed release require manual reconciliation. The installer has no upgrade or uninstall mode. A partial first install may require resolving the reported failure and reconciling its files before rerunning.

Choose a different unused loopback port on the first install with:

```sh
sudo BEAGLETRACK_PORT=8182 bash ./install.sh
```

On the server, open `http://127.0.0.1:8082/`. For a headless server, open a tunnel from your workstation and visit `http://127.0.0.1:8082/` there:

```sh
ssh -N -L 8082:127.0.0.1:8082 administrator@example.net
```

Obtain the setup code as the service account, then use the first-run form to choose an administrator username, email address and password.

```sh
sudo -u www-data env APP_DATA_DIR=/var/lib/beagletrack APP_CONFIG_FILE=/etc/beagletrack/beagletrack.ini \
  php /opt/beagletrack/bin/setup.php token
```

You can also create the first administrator from an interactive terminal. The command prompts for the password:

```sh
sudo -u www-data env APP_DATA_DIR=/var/lib/beagletrack APP_CONFIG_FILE=/etc/beagletrack/beagletrack.ini \
  php /opt/beagletrack/bin/admin.php init example-admin admin@example.net
```

Keep initial setup on the loopback listener or tunnel. Set up HTTPS according to [CONFIGURATION.md](CONFIGURATION.md) before granting additional network access.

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

## Isolated HTTP regression test

Start a temporary PHP 8.4 built-in server with `public/` as its document root. Give it a new private writable directory through `APP_DATA_DIR`. Use `APP_COOKIE_SECURE=0` for the HTTP-only loopback fixture. Run the following in a second terminal. Provide a synthetic password of at least eight characters and the output of `php bin/setup.php token` on separate lines on standard input.

```sh
php tests/http.php http://127.0.0.1:8080 fixture-admin --setup
```
