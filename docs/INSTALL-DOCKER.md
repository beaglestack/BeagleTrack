# Install with Docker

The official target is `ghcr.io/beaglestack/beagletrack:rc01`. Availability depends on release approval. Until then, build locally from this checkout.

```sh
docker build -t beagletrack:rc01 .
BEAGLETRACK_IMAGE=beagletrack:rc01 docker compose up -d
```

Once the official image is available, start it with:

```sh
docker compose up -d
```

Retrieve the single-installation setup code from the private volume using the local Docker CLI. Treat the output like a password.

```sh
docker compose exec -T beagletrack php bin/setup.php token
```

Open `http://127.0.0.1:8080/` locally or through an SSH tunnel. Provide the code, choose an administrator username and password, and enter an email address. BeagleTrack initializes SQLite, generates its encryption key in the private volume, and closes setup after the administrator is created.

The Compose file binds to loopback by default. Set `BEAGLETRACK_PORT` to change the host port. Use `BEAGLETRACK_BIND_IP` only when your proxy needs a different bind address. An HTTPS proxy should retain the requested path and forward to this private listener. Set `APP_COOKIE_SECURE=1` for HTTPS termination at a trusted proxy. Use the same host and scheme throughout setup.

The named volume contains SQLite, the encryption key, preferences, custom files and server-side sessions. Preserve it when replacing the container. A manually provisioned bind directory must be writable by UID 33 in the container. The packaged Apache runs as that user on port 8080 with all Linux capabilities dropped by Compose.

The tested release target is Linux amd64. The publishing workflow can add an arm64 image after its emulated runtime test passes. [Upgrade](UPGRADE.md) · [Backup and restore](BACKUP-RESTORE.md)
