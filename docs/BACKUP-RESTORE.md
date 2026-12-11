# Back up and restore BeagleTrack

Keep a consistent SQLite snapshot together with the original encryption key, private INI configuration and any operator-provided files in `connectors.d/` and `languages/`. Treat the backup as sensitive. The tracker JSON export omits credentials and is insufficient for a full restore.

## Docker

Use the CLI to produce a consistent SQLite snapshot, then copy it to a restricted backup directory:

```sh
umask 077
mkdir -p beagletrack-backup
docker compose exec -T beagletrack php bin/admin.php backup /var/lib/beagletrack/backup.sqlite
docker compose cp beagletrack:/var/lib/beagletrack/backup.sqlite beagletrack-backup/
```

Securely copy `/var/lib/beagletrack/secrets/encryption.key` from the container if the wizard generated it, along with privately managed config and custom files. If you supplied `APP_ENCRYPTION_KEY` separately, preserve that original key instead.

Restore into a new isolated volume before switching traffic. Put the key back at its original path or supply it through the original setting. While the target service is stopped, run its CLI against that target volume:

```sh
docker compose run --rm -T --no-deps beagletrack php bin/admin.php restore < beagletrack-backup/backup.sqlite
```

Use the target deployment's Compose project name to select its separate volume. Start the target and verify login and access to existing encrypted connections.

## Native PHP

As the PHP worker account, with the same `APP_DATA_DIR` and `APP_CONFIG_FILE` as the application. For an installation created by the Debian script, the application directory is `/opt/beagletrack`.

```sh
php /srv/beagletrack/bin/admin.php backup /path/to/protected/backup.sqlite
```

On an isolated target with requests stopped, restore the original encryption key and config, then run `php /srv/beagletrack/bin/admin.php restore < /path/to/protected/backup.sqlite`. Point the web server at the target, run the health check and sign in. Restrict key and database files to the service owner and any explicitly trusted backup account.
