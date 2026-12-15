# BeagleTrack

![BeagleTrack cover](assets/brand/cover.png)

**Your trackers. Your server. Your data.**

BeagleTrack is a private, self-hosted dashboard for BitTorrent tracker accounts. It brings together tracker-reported upload, download, ratio and account statistics, including unread-message indicators when a tracker provides them. It keeps historical samples in SQLite. The dashboard can also show transfer speeds and torrent activity from a separately configured SeedBox.

## Quick Start

This tree targets **BeagleTrack 1.5.1**. The installation commands below use the public **v1.0.5** baseline while the 1.5.1 release gate is open. Follow the [1.5.1 release report](BEAGLETRACK_1.5.1_RELEASE_REPORT.md) for candidate artifacts and verification.

[v1.0.5 release](https://github.com/beaglestack/BeagleTrack/releases/tag/v1.0.5) · [Native PHP ZIP](https://github.com/beaglestack/BeagleTrack/releases/download/v1.0.5/beagletrack-v1.0.5.zip) · [Docker image on GHCR](https://github.com/beaglestack/BeagleTrack/pkgs/container/beagletrack)

### Docker

On a Linux host with Docker Engine, Docker Compose v2 and `curl`, run the following from the directory where you want to keep the installation. The public image supports `linux/amd64` and `linux/arm64`. The arm64 runtime was tested under QEMU emulation.

```sh
mkdir -p beagletrack
cd beagletrack
curl -fL https://raw.githubusercontent.com/beaglestack/BeagleTrack/v1.0.5/compose.yaml -o compose.yaml
docker compose pull
docker compose up -d --wait
```

Open [http://127.0.0.1:8080/](http://127.0.0.1:8080/) on the Docker host, or configure the [private LAN listener](docs/INSTALL-DOCKER.md#direct-access-on-a-private-network) before starting Compose. The first permitted visitor can set up the administrator with a username and matching passwords of at least eight characters. Complete setup on a trusted network.

### Standalone PHP

Download the [native PHP ZIP](https://github.com/beaglestack/BeagleTrack/releases/download/v1.0.5/beagletrack-v1.0.5.zip) and verify it against the [SHA-256 checksum](https://github.com/beaglestack/BeagleTrack/releases/download/v1.0.5/beagletrack-v1.0.5.zip.sha256). The package requires PHP 8.3 or later with the [required extensions](docs/INSTALL-PHP.md), a web server exposing only `public/` and a private writable data directory. The Debian distribution uses Apache and PHP 8.4. [Native PHP guide](docs/INSTALL-PHP.md) · [Debian 13 installer](INSTALL.md)

See [CONFIGURATION.md](CONFIGURATION.md) for server settings, SeedBox requirements and custom files, and [SECURITY.md](SECURITY.md) for deployment boundaries and private reporting.

## What BeagleTrack includes

- Single administrator, Argon2id password hashing, protected sessions and encrypted connector credentials.
- Tracker setup from published presets or manual entry, search and sorting, individual and bulk refresh, and tracker JSON import and export.
- Tracker reachability checks and an account history view.
- **SeedBox support for qBittorrent, Transmission and Deluge**, with live transfer speeds and a searchable torrent list. [Client requirements](CONFIGURATION.md#seedbox)
- English by default on new installations, Italian selectable in Settings, and additional language packs and tracker presets available from the BeagleStack platform.
- Docker and standalone PHP distributions from the same source, with a shared first-run wizard.

### Integrations

BeagleTrack 1.5.1 supports Recipe v4 natively. BeagleTrack Connector Lab 2.1 lets connector authors build, test and export recipes without modifying BeagleTrack source code. In Add Tracker, choose **Import Recipe JSON**, review the origin and fill the dynamically generated credential fields. **Test connection** checks them before saving. Persistent alternative 2FA tokens are encrypted when saved and reused during normal synchronization. TOTP codes are accepted for the current foreground request. **Refresh catalog** reports skipped definitions and keeps the last-known-valid cache. The existing v1 and v2 adapters remain available. [Recipe schema](RECIPE_V4_SPECIFICATION.md) · [BCL guide](BCL_INTEGRATION_GUIDE.md)

The tracker picker lists presets from the official BeagleStack catalog and any presets installed locally by the administrator. Connector definitions are approved and distributed separately from application releases. Custom tracker setup supports manual entry and documented HTTPS JSON endpoints. The connector engine supports declarative tracker recipes and legacy UNIT3D, MyAnonaMouse and catalog API adapters. Available trackers depend on the live catalog. Provider approval and API support govern what each connector can read.

The regression suite checks HTTP, database and integration behavior with synthetic data. The SeedBox adapters, tracker response parsing, central preset withdrawal and offline fallback have fixture coverage. Live account access, permissions, fork-specific API variants and hosting-specific WebUI paths depend on the provider. Live integration compatibility depends on each service.

## Screenshots

The application screens below use fictional tracker accounts and demonstration torrent data.

![RC01 dashboard with demonstration trackers](assets/screenshots/dashboard.png)

![RC01 SeedBox view with Linux distribution torrents](assets/screenshots/seedbox.png)

## Privacy and limitations

Your account records, credentials and tracker history are stored on your installation. BeagleTrack sends the credentials needed for synchronization directly to the configured tracker or SeedBox endpoint.

BeagleTrack has no analytics or telemetry reporting. BeagleTrack makes credential-free HTTPS requests to the BeagleStack platform to fetch public tracker catalogs, translations, tracker icons and news. These requests carry the application user agent and may include a public filename or a news pagination cursor. The platform can see ordinary connection metadata such as the source IP address.

Torrent-client activity and statistics credited by the tracker come from separate sources. Available account fields depend on the tracker API.

BeagleTrack supports one administrator and one SeedBox connection. Tracker JSON export omits credentials, other application settings and custom files. The Search screen is a placeholder for a future feature. [Backup and restore](docs/BACKUP-RESTORE.md) · [Upgrade](docs/UPGRADE.md)

## Local checks

Run these commands from the source archive or repository checkout. The native runtime package excludes test scripts.

```sh
php tests/run.php
find app bin platform public tests -name '*.php' -exec php -l {} \;
bash -n install.sh
```

Run the HTTP suite against an isolated instance with synthetic data. It intentionally reaches the failed-login rate limit, so use a separate database. The test command and setup are in [INSTALL.md](INSTALL.md).

## Contributing and license

See [CONTRIBUTING.md](CONTRIBUTING.md) and [SECURITY.md](SECURITY.md) for testing and reporting. Official integration requests may be sent to `tracker@beaglestack.com`. [Official website](https://www.beaglestack.com/progetto.php?slug=beagletrack)

BeagleTrack is licensed under GNU GPL version 3 only (`GPL-3.0-only`). BeagleTrack is provided without warranty. You may redistribute and modify it under the GPL. Third-party components retain the terms recorded in their notices. [License](LICENSE) · [Attribution and provenance](THIRD_PARTY_NOTICES.md)

The v1.0.5 release provides the source archive for the native package and Docker image, including their build recipes. [Source and distribution](docs/SOURCE.md) · [v1.0.5 release downloads](https://github.com/beaglestack/BeagleTrack/releases/tag/v1.0.5)
