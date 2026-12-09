# BeagleTrack RC01

![BeagleTrack cover](assets/brand/cover.png)

**Your trackers. Your server. Your data.**

BeagleTrack is a private, self-hosted dashboard for BitTorrent tracker accounts. It brings together tracker-reported upload, download, ratio and account statistics, including unread-message indicators when a tracker provides them. It keeps historical samples in SQLite. The dashboard can also show transfer speeds and torrent activity from a separately configured SeedBox.

## Quick Start

[RC01 release](https://github.com/beaglestack/BeagleTrack/releases/tag/rc01) · [Native PHP ZIP](https://github.com/beaglestack/BeagleTrack/releases/download/rc01/beagletrack-rc01.zip) · [Docker image on GHCR](https://github.com/beaglestack/BeagleTrack/pkgs/container/beagletrack)

### Docker

On a Linux host with Docker Engine, Docker Compose v2 and `curl`, run the following from the directory where you want to keep the installation. The public image supports `linux/amd64` and `linux/arm64`. The arm64 runtime was tested under QEMU emulation.

```sh
mkdir -p beagletrack-rc01
cd beagletrack-rc01
curl -fL https://raw.githubusercontent.com/beaglestack/BeagleTrack/rc01/compose.yaml -o compose.yaml
docker compose pull
docker compose up -d --wait
docker compose exec -T beagletrack php bin/setup.php token
```

Open [http://127.0.0.1:8080/](http://127.0.0.1:8080/) on the Docker host. Enter the setup code printed by the last command, choose an administrator username and password of at least eight characters, and enter an email address. Treat the code like a password. For remote setup, connect through an SSH tunnel to the host's loopback listener. [Docker configuration and SSH tunnel instructions](docs/INSTALL-DOCKER.md)

### Standalone PHP

Download the [native PHP ZIP](https://github.com/beaglestack/BeagleTrack/releases/download/rc01/beagletrack-rc01.zip) and verify it against the [SHA-256 checksum](https://github.com/beaglestack/BeagleTrack/releases/download/rc01/beagletrack-rc01.zip.sha256). The package requires PHP 8.3 or later with the [required extensions](docs/INSTALL-PHP.md), a web server exposing only `public/` and a private writable data directory. RC01 was tested with Apache and PHP 8.4.28. [Native PHP guide](docs/INSTALL-PHP.md) · [Debian 13 installer](INSTALL.md)

See [CONFIGURATION.md](CONFIGURATION.md) for server settings, SeedBox requirements and custom files, and [SECURITY.md](SECURITY.md) for deployment boundaries and private reporting.

## What RC01 includes

- Single administrator, Argon2id password hashing, protected sessions and encrypted connector credentials.
- Tracker setup from published presets or manual entry, search and sorting, individual and bulk refresh, and tracker JSON import and export.
- Tracker reachability checks and an account history view.
- **SeedBox support for qBittorrent, Transmission and Deluge**, with live transfer speeds and a searchable torrent list. [Client requirements](CONFIGURATION.md#seedbox)
- English by default on new installations, Italian selectable in Settings, and additional language packs and tracker presets available from the BeagleStack platform.
- Docker and standalone PHP distributions from the same source, with a shared first-run wizard.

### Integrations

The tracker picker lists presets published by BeagleStack and any presets installed locally by the administrator. The separate connector package supplies editable definitions for the platform. Custom tracker setup supports manual entry and documented HTTPS JSON endpoints. The connector engine supports declarative tracker recipes and legacy UNIT3D, MyAnonaMouse and catalog API adapters. Available trackers depend on the live catalog. Provider approval and API support govern what each connector can read.

At RC01 review, the central catalog advertised MyAnonaMouse and SeedPool. This verifies catalog discovery, while authenticated provider access is covered by synthetic test fixtures.

The RC01 regression suite checks HTTP, database and integration behavior with synthetic data. The SeedBox adapters, tracker response parsing, central preset withdrawal and offline fallback have fixture coverage. Live account access, permissions, fork-specific API variants and hosting-specific WebUI paths depend on the provider. This release candidate does not certify integrations against every live service.

## Screenshots

The application screens below use fictional tracker accounts and demonstration torrent data.

![RC01 dashboard with demonstration trackers](assets/screenshots/dashboard.png)

![RC01 SeedBox view with Linux distribution torrents](assets/screenshots/seedbox.png)

## Privacy and limitations

Your account records, credentials and tracker history are stored on your installation. BeagleTrack sends the credentials needed for synchronization directly to the configured tracker or SeedBox endpoint.

RC01 has no analytics or telemetry reporting. BeagleTrack makes credential-free HTTPS requests to the BeagleStack platform to fetch public tracker catalogs, translations, tracker icons and news. These requests carry the application user agent and may include a public filename or a news pagination cursor. The platform can see ordinary connection metadata such as the source IP address.

Torrent-client activity and statistics credited by the tracker come from separate sources. Available account fields depend on the tracker API.

RC01 supports one administrator and one SeedBox connection. Tracker JSON export omits credentials, other application settings and custom files. The Search screen is a placeholder for a future feature. [Backup and restore](docs/BACKUP-RESTORE.md) · [Upgrade](docs/UPGRADE.md)

## Local checks

```sh
php tests/run.php
find app bin platform public tests -name '*.php' -exec php -l {} \;
bash -n install.sh
```

Run the HTTP suite against an isolated instance with synthetic data. It intentionally reaches the failed-login rate limit, so use a separate database. The test command and setup are in [INSTALL.md](INSTALL.md).

## Contributing and license

See [CONTRIBUTING.md](CONTRIBUTING.md) and [SECURITY.md](SECURITY.md) for testing and reporting. Official integration requests may be sent to `tracker@beaglestack.com`. [Official website](https://www.beaglestack.com/progetto.php?slug=beagletrack)

BeagleTrack RC01 and the separately packaged tracker definitions are licensed under GNU GPL version 3 only (`GPL-3.0-only`). BeagleTrack is provided without warranty. You may redistribute and modify it under the GPL. Third-party components retain the terms recorded in their notices. [License](LICENSE) · [Attribution and provenance](THIRD_PARTY_NOTICES.md)

The RC01 release provides the exact source archive for the native package and Docker image, including their build recipes. The tracker connector package contains the editable JSON definitions and its publisher. [Source and distribution](docs/SOURCE.md) · [RC01 release downloads](https://github.com/beaglestack/BeagleTrack/releases/tag/rc01)
