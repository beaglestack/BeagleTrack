# Install with Docker

The [public RC01 image](https://github.com/beaglestack/BeagleTrack/pkgs/container/beagletrack) is available as `ghcr.io/beaglestack/beagletrack:rc01` for `linux/amd64` and `linux/arm64`. The arm64 runtime was tested under QEMU emulation. Follow the [Quick Start](../README.md#quick-start) to download the tagged Compose file, pull and start the image, and retrieve the setup code.

## Remote setup

Run the Docker commands on the Docker host. From your workstation, open an SSH tunnel to the host. Replace `user@docker-host` with your SSH login.

```sh
ssh -N -L 8080:127.0.0.1:8080 user@docker-host
```

With the tunnel running, open [http://127.0.0.1:8080/](http://127.0.0.1:8080/) on your workstation and complete first-run setup. BeagleTrack initializes SQLite, generates its encryption key in the private volume, and closes setup after the administrator is created.

## Configuration and persistence

The Compose file binds to loopback by default. Set `BEAGLETRACK_PORT` to change the host port. Use `BEAGLETRACK_BIND_IP` only when your proxy needs a different bind address. An HTTPS proxy should retain the requested path and forward to this private listener. Set `APP_COOKIE_SECURE=1` for HTTPS termination at a trusted proxy. Use the same host and scheme throughout setup.

The named volume contains SQLite, the encryption key, preferences, custom files and server-side sessions. Preserve it when replacing the container. A manually provisioned bind directory must be writable by UID 33 in the container. The packaged Apache runs as that user on port 8080 with all Linux capabilities dropped by Compose.

## Build locally

From the extracted [RC01 source archive](https://github.com/beaglestack/BeagleTrack/releases/download/rc01/beagletrack-rc01-source.zip), in the directory containing the Dockerfile and Compose file, run the following. Retrieve the setup code as in the Quick Start.

```sh
docker build -t beagletrack:rc01 .
BEAGLETRACK_IMAGE=beagletrack:rc01 docker compose up -d --wait
```

[Upgrade](UPGRADE.md) · [Backup and restore](BACKUP-RESTORE.md)
