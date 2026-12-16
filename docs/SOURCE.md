# Corresponding source

The BeagleTrack v1.5.1 release assets include `beagletrack-v1.5.1-source.zip`. It identifies the exact Git commit in `SOURCE-COMMIT.txt` and includes editable PHP, JavaScript, CSS, SQL and JSON, installation and packaging scripts, and Docker build and runtime configuration. The release page provides the archive and SHA-256 checksum. [v1.5.1 release](https://github.com/beaglestack/BeagleTrack/releases/tag/v1.5.1) · [GNU GPL version 3](../LICENSE)

The native package includes editable runtime files. The public packager builds the native and corresponding source ZIPs from a reviewed release ref.

Rebuild the v1.5.1 source archive from the release checkout with `python3 scripts/package-php.py --distribution source`. The runtime package inventory is checked against the source index on both architectures.

## Catalog separation

BeagleStack distributes tracker definitions and catalog icons through its official catalog. The publisher belongs to the BeagleStack platform. Keep those files outside the public application tree before tagging a release. GitHub generates its own source downloads directly from the tagged tree. The public application includes its connector engine, catalog client, legacy adapters and applicable license notices.

The application and catalog have independent release cycles. Manage tracker enablement, publishing configuration and catalog deployments in the separate maintenance source. Releasing the application leaves the live catalog and its enabled set as they were. Local and custom tracker definitions remain supported through `connectors.d/`, the tracker editor and the application import flow.

CI checks the tracked release tree, public ZIPs, filtered Docker build context and image layers. Synthetic recipe fixtures under `tests/fixtures/` may use reserved example hosts. The PHP publishing workflow also validates GitHub attachment names against the release allowlist. Docker publishing scans the final multi-architecture OCI archive before transferring that archive to GHCR. Historical refs that include catalog material fail the current guard. Preserve the corresponding source and notices for distributed builds when planning changes to historical packages.

For Docker, run `docker build -t beagletrack:local .` from the exact source archive. The published image embeds the license, attribution and this source notice. OCI labels identify the Git revision and release downloads. [Third-party notices and browser asset sources](../THIRD_PARTY_NOTICES.md)

The independently maintained Docker runtime consists of the pinned Debian Trixie Slim image and signed Debian packages. The Dockerfile records the base digest and Debian security snapshot. Its final stage copies the merged runtime to avoid carrying superseded base binaries in separate layers. Debian publishes the runtime package sources, including PHP, and the distribution patches. Keep the corresponding runtime source for the specific images accessible to recipients when redistributing those binaries. [Debian image build tooling](https://github.com/debuerreotype/debuerreotype) · [Debian archive snapshot](https://snapshot.debian.org/archive/debian/20261211T180000Z/) · [Debian security snapshot](https://snapshot.debian.org/archive/debian-security/20261211T180000Z/)

The Docker build takes the fixed `shadow` packages from a separate signed Debian security snapshot. The [runtime source index](runtime-source-index.tsv) records the source package versions and download locations across both snapshots. [Shadow security update](https://security-tracker.debian.org/tracker/CVE-2026-150246) · [Shadow package snapshot](https://snapshot.debian.org/archive/debian-security/20261216T120000Z/) · [Historical v1.0.5 index](https://github.com/beaglestack/BeagleTrack/blob/v1.0.5/docs/runtime-source-index.tsv)
