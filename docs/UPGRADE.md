# Upgrade BeagleTrack

Back up SQLite, the encryption key and private configuration before replacing the application. Record the current image digest or retain the earlier native package. Keep the backup outside the document root. [Backup and restore](BACKUP-RESTORE.md)

## Docker

Run the update from the existing Compose project directory with its original project name, configuration and persistent volume. Record the current image ID or digest for rollback. To switch from a local 1.5.0 candidate, set `BEAGLETRACK_IMAGE=ghcr.io/beaglestack/beagletrack:v1.5.1` in the existing `.env` and clear any conflicting shell override. If your Compose file hardcodes a different image, change only that service's `image:`. Confirm Compose resolves the expected image before replacing the container.

```sh
test "$(docker compose config --images beagletrack)" = 'ghcr.io/beaglestack/beagletrack:v1.5.1' &&
  docker compose pull beagletrack &&
  docker compose up -d --no-deps --no-build --wait beagletrack &&
  docker compose ps beagletrack
```

Verify health, administrator login, existing trackers, tracker history and the SeedBox configuration. The 1.5.0 candidate already uses schema 10 and 1.5.1 uses the same schema.

## Native PHP

On Debian 13, extract the new native ZIP. For an RC01, v1.0.5 or v1.5.0 script installation, run the new package's [uninstaller](../INSTALL.md#uninstall) in preserve-data mode before running its `install.sh`. Supply the same listener settings and retain the existing private configuration and database. Re-enable the refresh timer if you use it. For a manually configured web server, extract the package into a separate directory and point the document root or alias at the new `public/` directory. Preserve `APP_DATA_DIR`.

The application migrates SQLite automatically on startup. Migration 010 creates an encrypted session cache. Verify health, login and access to saved trackers, then run a native Recipe test and a legacy synchronization against approved fixtures.

## Rollback

Stop the application and restore the old image or native code and its matching configuration, SQLite backup and encryption key. Recreate the service with its existing port, project and volume settings. Confirm health and that the administrator, tracker history and credential decryption still work. Any writes made after the backup remain in the upgraded data, so keep a separate copy before restoring.
