# BeagleTrack 1.5.1 Stable release report

## Candidate and release status

The candidate builds on the operator-tested `b321014` revision of `feature/stable-1.5`. Git identifies the exact reviewed candidate, and `SOURCE-COMMIT.txt` identifies the commit in each package. The tag and package manifest identify the exact release revision. [BeagleTrack 1.5.1 Stable](https://github.com/beaglestack/BeagleTrack/releases/tag/v1.5.1)

## Verification

- The release owner confirmed an existing Docker installation upgraded to the tested candidate, remained healthy and preserved its database, configuration and working tracker accounts.
- The release owner completed a real Recipe v4 import from BCL 2.1, connection test with eight recognized fields, save and synchronization. A later refresh succeeded without submitting credentials again. That recipe performs a new login each time and the refresh confirmed reuse of the stored alternative token.
- Synthetic tests cover v4 and legacy validation, encrypted credential persistence, temporary TOTP, a verified session reused before expiry, a new scheduled login after local session expiry, and recovery on the next scheduled sync after upstream session rejection. Signed-out responses preserve the last valid metrics.
- CI tests the amd64 and native arm64 Docker distributions, upgrade from the previous release and from the deployed 1.5.0 candidate, native Debian installation and migration, the public package allowlist and the dependency source inventory. [Candidate CI](https://github.com/beaglestack/BeagleTrack/actions?query=branch%3Afeature%2Fstable-1.5)

## Catalog gate

The public endpoint returns manifest version 1 by default and version 2 for `schema=4`. Both contain the same four existing definitions. The modern response reports `complete: true` and `rejected: 0`. Tests of mixed legacy and v4 catalogs use synthetic definitions. Distribution of new production definitions requires separate explicit approval.

## Artifacts and upgrade

The [release downloads](https://github.com/beaglestack/BeagleTrack/releases/tag/v1.5.1) provide the native PHP ZIP, the corresponding source ZIP, SHA-256 files and the Docker runtime source index. The [GHCR image](https://github.com/beaglestack/BeagleTrack/pkgs/container/beagletrack) provides the versioned multi-architecture index for Linux amd64 and arm64.

Before replacing the deployed candidate, retain the previous image and back up SQLite, the encryption key and private settings. Keep the existing Compose project, named volume, listener and settings. The 1.5.0 candidate and 1.5.1 use schema 10. Follow the [upgrade and rollback guide](docs/UPGRADE.md), [Docker guide](docs/INSTALL-DOCKER.md) or [native guide](docs/INSTALL-PHP.md) as appropriate.
