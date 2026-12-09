# Corresponding source

The BeagleTrack RC01 release assets include `beagletrack-rc01-source.zip`. It identifies the exact Git commit in `SOURCE-COMMIT.txt` and includes editable PHP, JavaScript, CSS, SQL and JSON, installation and packaging scripts, and Docker build and runtime configuration. The release page provides the archive and SHA-256 checksum. [RC01 release](https://github.com/beaglestack/BeagleTrack/releases/tag/rc01) · [GNU GPL version 3](../LICENSE)

The native package includes editable runtime files. Build it from the tagged source with `python3 scripts/package-php.py --ref rc01`. Use `--distribution source` for the source archive and `--distribution connectors` for the editable tracker package. The connector archive includes the JSON definitions, the PHP publisher, project artwork, provenance and license.

For Docker, run `docker build -t beagletrack:rc01 .` from the exact source archive. The published image embeds the license, attribution and this source notice. OCI labels identify the Git revision and RC01 downloads. [Third-party notices and browser asset sources](../THIRD_PARTY_NOTICES.md)

The independently maintained Docker runtime consists of the pinned Docker Official PHP image and signed Debian packages. The Dockerfile records the base digest and Debian security snapshot. The upstream PHP source is published by the PHP project and the image build recipes by Docker Library. Debian publishes package source and patches in its source archive. Keep the corresponding runtime source for the specific images accessible to recipients when redistributing those binaries. [PHP 8.4.28 source](https://github.com/php/php-src/tree/php-8.4.28) · [Official PHP image build recipes](https://github.com/docker-library/php) · [Debian archive snapshot](https://snapshot.debian.org/archive/debian/20261209T150000Z/) · [Debian security snapshot](https://snapshot.debian.org/archive/debian-security/20261209T150000Z/)

The [RC01 runtime source index](https://github.com/beaglestack/BeagleTrack/releases/download/rc01/runtime-source-index.tsv) records the source package versions and download locations for the published Docker images.
