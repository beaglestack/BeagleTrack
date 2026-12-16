# Changelog

## v1.5.1 Stable

- Save persistent alternative 2FA tokens encrypted and reuse them during synchronization. Keep TOTP and ambiguous legacy OTP declarations temporary.
- Count trackers with no account status as active by default. Keep site reachability as a separate dashboard indicator.
- Execute BCL Recipe v4 directly, including multistep form authentication, hidden values, verified encrypted sessions, multiple response formats and ordered normalization.
- Build the credential form from the imported Recipe and support an interactive temporary 2FA value. Return phase and field diagnostics for failed tests.
- Isolate invalid remote catalog entries, keep the last valid cache, support manual refresh and negotiate the catalog format by client version.
- Import BCL 2.1 Recipe JSON directly and generate the connection fields from its schema.
- Keep v1 and v2 connectors and migrate SQLite without replacing existing tracker or account records.
- Provide native PHP and multi-architecture Docker distributions, with native CI on Linux amd64 and arm64.
- Update the Docker runtime's Debian `shadow` packages to the version that fixes CVE-2026-150246.
- Include PHP DOM and mbstring in the Debian installer and container. Extend the package guard to reject official v4 tracker definitions.

## v1.0.5

- The Debian installer checks installed dependencies before asking permission to use APT. It supports a dedicated private-network listener and includes a disinstaller that preserves data by default.
- The first visitor admitted by the deployment can create the administrator in the browser. The wizard asks for a username and matching passwords.
- Custom tracker setup selects JSON synchronization when an HTTPS endpoint is provided and otherwise uses manual statistics.
- Docker uses Debian Trixie Slim and Debian's Apache and PHP runtime packages.
- English and Italian messages are localized when they reach the interface or API response.

## RC01

- First standalone release candidate for Debian 13, using Apache, PHP 8.4 and SQLite.
- Consolidates tracker account management, manual and scheduled refresh, history, and JSON import and export.
- Includes the qBittorrent, Transmission and Deluge SeedBox adapters, interface languages and central tracker and language catalogs.
- Uses generic tracker monograms in the release build and includes notices for bundled third-party assets.
- Uses an application-specific Apache listener, PHP-FPM pool and installer-generated encryption key.
- Adds version 2 tracker definitions containing the full tracker-specific HTTP request and statistics mapping, with platform-hosted tracker icons.
- Adds name search, tracker filtering, sorting and pagination to the SeedBox torrent table.
- Adds Docker and native PHP distributions from the same source, subdirectory routing and setup protected by a server-issued code.
