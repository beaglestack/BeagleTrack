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

## Publication verification

| Item | Result |
| --- | --- |
| Release commit | [1a962d17fb838a8c8b175c5305f20db6852fa361](https://github.com/beaglestack/BeagleTrack/commit/1a962d17fb838a8c8b175c5305f20db6852fa361) |
| GitHub release | [BeagleTrack 1.5.1 Stable](https://github.com/beaglestack/BeagleTrack/releases/tag/v1.5.1), marked latest Stable |
| Final CI | [Run 49860815516](https://github.com/beaglestack/BeagleTrack/actions/runs/49860815516), both native architectures passed |
| Native packaging | [Run 49861432523](https://github.com/beaglestack/BeagleTrack/actions/runs/49861432523) |
| Docker publication | [Run 49861530111](https://github.com/beaglestack/BeagleTrack/actions/runs/49861530111), both native smoke jobs passed and the inspected OCI archive was transferred to GHCR |
| Docker aliases | [Run 49863441090](https://github.com/beaglestack/BeagleTrack/actions/runs/49863441090), `v1.5.1`, `stable` and `latest` resolve to `sha256:778f524592dc698b68020619458d38435ce306284e1b0a844352587ebcb9a42b` |
| Download checks | Both native and source ZIPs and their checksums, the Debian runtime source index, and the automatic GitHub ZIP and TAR.GZ for the tag were verified through anonymous downloads. |

The initial amd64 scan flagged Debian's `shadow` packages. The release image uses `1:4.17.5-0+deb13u1` for `login.defs` and `passwd`, and the subsequent Trivy scan passed. Docker upgrades from v1.0.5 and the deployed candidate were exercised on both architectures. CI also covered Recipe v4, a Debian 13 native install and upgrade, the corresponding runtime source inventory, the public distribution guard and secret detection. [Debian security record](https://security-tracker.debian.org/tracker/CVE-2026-150246)

The release owner confirmed successful real synchronization and reuse of the saved persistent token. Automated tests exercised expiry and reauthentication against synthetic services. Recipe v4 files that use HTML selectors require PHP 8.4 with DOM when installed manually. The native Debian installer and Docker image include it.

## Upgrade from a locally built Docker candidate

Back up SQLite, the encryption key and private settings using the [backup guide](docs/BACKUP-RESTORE.md#docker). In the existing Compose project, set `BEAGLETRACK_IMAGE=ghcr.io/beaglestack/beagletrack:v1.5.1` in the existing `.env` and clear any conflicting shell override. Keep the existing project name and volumes.

```sh
test "$(docker compose config --images beagletrack)" = 'ghcr.io/beaglestack/beagletrack:v1.5.1' &&
  docker compose pull beagletrack &&
  docker compose up -d --no-deps --no-build --wait beagletrack &&
  docker compose ps beagletrack
```

The native package's tagged installer guide retains an introductory reference to the candidate. The current guide on `main` and the release page provide the verified Stable download. The tagged source and package bytes are preserved.
