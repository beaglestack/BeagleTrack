# Install with Docker

The [public image](https://github.com/beaglestack/BeagleTrack/pkgs/container/beagletrack) uses `ghcr.io/beaglestack/beagletrack:v1.5.1` for Linux amd64 and arm64. The `stable` and `latest` aliases point to the verified Stable image. Use the versioned tag to pin this release. Use the [Quick Start](../README.md#quick-start) to obtain the versioned Compose file.

## Direct access on a private network

In the Compose directory, create an `.env` file before starting the service. Substitute your Docker host's private IPv4 address and the CIDR of your trusted client network.

```dotenv
BEAGLETRACK_BIND_IP=192.168.1.20
BEAGLETRACK_PORT=8080
BEAGLETRACK_ALLOWED_NETWORKS=192.168.1.0/24
```

```sh
docker compose config --quiet
docker compose pull
docker compose up -d --wait
```

Open `http://192.168.1.20:8080/` from an admitted device. The first permitted visitor can create the administrator with a username and matching passwords. Finish initialization while the service is reachable only from trusted devices.

The default host bind is loopback. Apache also checks the connection source against the configured networks. If Docker or a reverse proxy replaces the client address, apply the client network restriction at that proxy and allow only the proxy's backend address at Apache. Use HTTPS for normal operation. [Reverse proxy and cookie settings](../CONFIGURATION.md#network-access)

## Persistent data and removal

The named volume contains SQLite, the encryption key, preferences, custom files and server-side sessions. Preserve it when replacing the container. A manually provisioned bind directory must be writable by UID 33. Compose runs Apache as that user on port 8080 with a read-only container filesystem and all Linux capabilities dropped.

| Action | Command | Effect |
| --- | --- | --- |
| Stop | `docker compose stop` | Stops the container and preserves the volume. |
| Remove the container | `docker compose down` | Removes the container and project network. The named volume is preserved. |
| Erase the installation | `docker compose down --volumes` | Also permanently removes the project's BeagleTrack volume, including SQLite and the key. |

[Upgrade](UPGRADE.md) · [Backup and restore](BACKUP-RESTORE.md)

## Build locally

From the release checkout or its matching source archive, in the directory containing the Dockerfile and Compose file, run the following.

```sh
docker build -t beagletrack:v1.5.1 .
BEAGLETRACK_IMAGE=beagletrack:v1.5.1 docker compose up -d --wait
```
