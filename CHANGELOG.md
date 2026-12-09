# Changelog

## RC01

- First standalone release candidate for Debian 13, using Apache, PHP 8.4 and SQLite.
- Consolidates tracker account management, manual and scheduled refresh, history, and JSON import and export.
- Includes the qBittorrent, Transmission and Deluge SeedBox adapters, interface languages and central tracker and language catalogs.
- Uses generic tracker monograms in the release build and includes notices for bundled third-party assets.
- Uses an application-specific Apache listener, PHP-FPM pool and installer-generated encryption key.
- Adds version 2 tracker definitions containing the full tracker-specific HTTP request and statistics mapping, with platform-hosted tracker icons.
- Adds name search, tracker filtering, sorting and pagination to the SeedBox torrent table.
- Adds Docker and native PHP distributions from the same source, subdirectory routing and setup protected by a server-issued code.
