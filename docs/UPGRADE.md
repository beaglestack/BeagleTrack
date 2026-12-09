# Upgrade BeagleTrack

Back up SQLite and private configuration first. Keep the existing application version available for rollback and verify new releases on an isolated copy before upgrading an important installation. [Backup and restore](BACKUP-RESTORE.md)

For Docker, set `BEAGLETRACK_IMAGE` to the approved version, then run `docker compose pull` and `docker compose up -d`. Keep the Compose project name and the same named volume. For native installations, extract the new package into a separate directory and switch the document root or alias to its `public/` directory. Preserve the existing `APP_DATA_DIR` and config settings.

The application migrates SQLite automatically at startup. Sessions are stored under the private data directory. An instance moving from shared PHP session storage will prompt its administrator to sign in again. Verify health, login and access to saved trackers after the upgrade. A binary rollback after a schema upgrade may require restoring the matching database backup as well as the earlier application release.
