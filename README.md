# BeagleTrack RC01

![BeagleTrack cover](assets/brand/cover.png)

**Your trackers. Your server. Your data.**

BeagleTrack is a private, self-hosted dashboard for BitTorrent tracker accounts. It brings together tracker-reported upload, download, ratio and account statistics, including unread-message indicators when a tracker provides them. It keeps historical samples in SQLite. The dashboard can also show transfer speeds and torrent activity from a separately configured SeedBox.

## What RC01 includes

- Single administrator, Argon2id password hashing, protected sessions and encrypted connector credentials.
- Tracker setup from published presets or manual entry, search and sorting, individual and bulk refresh, and tracker JSON import and export.
- Tracker reachability checks and an account history view.
- SeedBox clients for qBittorrent, Transmission and Deluge.
- English by default on new installations, Italian selectable in Settings, and additional language packs and tracker presets available from the BeagleStack platform.
- Docker and standalone PHP distributions from the same source, with a shared first-run wizard.

### Integrations

The tracker picker lists presets published by BeagleStack and any presets installed locally by the administrator. The separate connector package supplies editable definitions for the platform. Custom tracker setup supports manual entry and documented HTTPS JSON endpoints. The connector engine supports declarative tracker recipes and legacy UNIT3D, MyAnonaMouse and catalog API adapters. Available trackers depend on the live catalog. Provider approval and API support govern what each connector can read.

At RC01 review, the central catalog advertised MyAnonaMouse and SeedPool. This verifies catalog discovery, while authenticated provider access is covered by synthetic test fixtures.

The RC01 regression suite checks HTTP, database and integration behavior with synthetic data. The SeedBox adapters, tracker response parsing, central preset withdrawal and offline fallback have fixture coverage. Live account access, permissions, fork-specific API variants and hosting-specific WebUI paths depend on the provider. This release candidate does not certify integrations against every live service.

## Requirements and installation

### Docker

The official registry target is `ghcr.io/beaglestack/beagletrack:rc01`. Use `docker compose up -d` once the approved image is available. For local builds, published ports and the setup code, see the [Docker installation guide](docs/INSTALL-DOCKER.md).

### Standalone PHP

Use PHP 8.3 or later with libcurl 7.85 or later, cURL, PDO SQLite, SQLite3, Sodium, sessions, JSON, Filter and Argon2id. RC01 testing uses Apache and PHP 8.4.28. Download and verify the native ZIP when available, expose only `public/` and provide an out-of-tree writable data directory. See the [native PHP guide](docs/INSTALL-PHP.md) for root and subdirectory configurations or the [Debian helper](INSTALL.md) for dedicated Debian installations.

See [CONFIGURATION.md](CONFIGURATION.md) for server settings, SeedBox requirements and custom files. See [SECURITY.md](SECURITY.md) for deployment boundaries and private reporting.

## Screenshots

The application screens below use fictional tracker accounts and demonstration torrent data.

![RC01 dashboard with demonstration trackers](assets/screenshots/dashboard.png)

![RC01 SeedBox view with Linux distribution torrents](assets/screenshots/seedbox.png)

## Privacy and limitations

The database, credentials and history live on your installation. BeagleTrack contacts configured trackers and the configured SeedBox, and makes credential-free requests to the public platform for catalog and language updates. Data imported from a torrent client remains distinct from statistics credited by the tracker. Covering a tracker with its own API does not imply access to every account field.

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
