# Upgrade BeagleTrack

Back up SQLite and private configuration first. Keep the existing application version available for rollback and verify new releases on an isolated copy before upgrading an important installation. [Backup and restore](BACKUP-RESTORE.md)

## Docker from RC01

Replace `compose.yaml` in the same project directory with the [tagged v1.0.5 Compose file](https://raw.githubusercontent.com/beaglestack/BeagleTrack/v1.0.5/compose.yaml). Keep the same Compose project name, named volume and private settings. Update any explicit `BEAGLETRACK_IMAGE` override to `ghcr.io/beaglestack/beagletrack:v1.0.5`, then run `docker compose pull` and `docker compose up -d --wait`.

## Native from RC01

For a Debian installation created by the RC01 script, use the v1.0.5 [uninstaller](../INSTALL.md#uninstall) from its extracted package to remove the old application and services while preserving private data. Run the new installer on the same host and restore the optional refresh timer if you use it.

For a manually configured web server, extract the new package into a separate directory and switch the document root or alias to its `public/` directory. Preserve the existing `APP_DATA_DIR` and config settings.

The application migrates SQLite automatically at startup. Sessions are stored under the private data directory. An instance moving from shared PHP session storage will prompt its administrator to sign in again. Verify health, login and access to saved trackers after the upgrade. A binary rollback after a schema upgrade may require restoring the matching database backup as well as the earlier application release.
