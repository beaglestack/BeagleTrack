# Corresponding source

The BeagleTrack v1.0.5 release assets include `beagletrack-v1.0.5-source.zip`. It identifies the exact Git commit in `SOURCE-COMMIT.txt` and includes editable PHP, JavaScript, CSS, SQL and JSON, installation and packaging scripts, and Docker build and runtime configuration. The release page provides the archive and SHA-256 checksum. [v1.0.5 release](https://github.com/beaglestack/BeagleTrack/releases/tag/v1.0.5) · [GNU GPL version 3](../LICENSE)

The native package includes editable runtime files. Build it from the tagged source with `python3 scripts/package-php.py --ref v1.0.5`. Use `--distribution source` for the source archive and `--distribution connectors` for the editable tracker package. The connector archive includes the JSON definitions, the PHP publisher, project artwork, provenance and license.

For Docker, run `docker build -t beagletrack:v1.0.5 .` from the exact source archive. The published image embeds the license, attribution and this source notice. OCI labels identify the Git revision and v1.0.5 downloads. [Third-party notices and browser asset sources](../THIRD_PARTY_NOTICES.md)

The independently maintained Docker runtime consists of the pinned Debian Trixie Slim image and signed Debian packages. The Dockerfile records the base digest and Debian security snapshot. Its final stage copies the merged runtime to avoid carrying superseded base binaries in separate layers. Debian publishes the runtime package sources, including PHP, and the distribution patches. Keep the corresponding runtime source for the specific images accessible to recipients when redistributing those binaries. [Debian image build tooling](https://github.com/debuerreotype/debuerreotype) · [Debian archive snapshot](https://snapshot.debian.org/archive/debian/20261211T180000Z/) · [Debian security snapshot](https://snapshot.debian.org/archive/debian-security/20261211T180000Z/)

The [v1.0.5 runtime source index](https://github.com/beaglestack/BeagleTrack/releases/download/v1.0.5/runtime-source-index.tsv) records the source package versions and download locations for the published Docker images.
