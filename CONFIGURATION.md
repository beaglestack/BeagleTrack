# Configuration

The Debian installer sets `APP_CONFIG_FILE` to `/etc/beagletrack/beagletrack.ini` and `APP_DATA_DIR` to `/var/lib/beagletrack` in the dedicated PHP-FPM pool. For CLI commands, supply the same values through the environment. An individual environment variable overrides the matching INI setting. When `APP_CONFIG_FILE` is absent, the application checks `secrets/beagletrack.ini` under the environment's data directory or the default directory.

| Setting | Purpose |
|---|---|
| `APP_ENCRYPTION_KEY` | Optional existing base64-encoded 32-byte key. With no override, web setup generates `secrets/encryption.key` under the private data directory. Keep the key outside SQLite. |
| `APP_DATA_DIR` | Writable persistent directory outside the web root. |
| `APP_CONFIG_FILE` | Path to the private INI file. |
| `APP_COOKIE_SECURE` | `auto` follows HTTPS as seen by PHP. Use `1` behind a trusted HTTPS terminator. `0` allows cookies over HTTP for local testing. |
| `APP_SESSION_NAMESPACE` | Installation-specific identifier for browser session cookies. The installer generates it; a fresh installation uses a different cookie namespace. |
| `APP_ALLOWED_API_HOSTS` | Optional comma-separated restriction on custom API hostnames. The network transport also validates HTTPS and public DNS. |
| `APP_ALLOWED_SEEDBOX_ORIGINS` | Optional comma-separated restriction on SeedBox WebUI origins. |
| `APP_LANGUAGE_PLATFORM` | Set to `0` to disable remote language discovery. |

## Network access

The native installer accepts `BEAGLETRACK_BIND_IP`, `BEAGLETRACK_PORT` and `BEAGLETRACK_ALLOWED_NETWORK` for an explicit private IPv4 listener and client CIDR. Docker Compose accepts `BEAGLETRACK_BIND_IP`, `BEAGLETRACK_PORT` and the space-separated `BEAGLETRACK_ALLOWED_NETWORKS` list. Bind only the intended interface and complete the initial setup while access is limited to trusted devices.

For regular use, terminate TLS at a trusted reverse proxy and forward to the private Apache listener. Preserve the requested path and set `APP_COOKIE_SECURE=1` for the backend. Apply the client network restriction at the proxy when it is the only client Apache sees.

## Trackers and platform catalogs

Official presets and translations are retrieved from the public BeagleStack platform over HTTPS. If the connector catalog is unreachable, the picker reuses the last valid catalog when available. Before the first successful fetch, the picker offers custom tracker setup and any local presets. When the platform withdraws a managed preset, BeagleTrack hides linked trackers and pauses their checks. The account and history remain in SQLite.

An administrator can place local UTF-8 JSON files in `connectors.d/` and `languages/` under the data directory. Keep passwords, tokens and session cookies out of these files and out of endpoint URLs. Use unique IDs for presets and filenames matching language codes, such as `fr.json`. Use the [bundled English pack](app/languages/en.json) as a language template. For an example UNIT3D preset:

```json
{
  "version": 1,
  "id": "sample-tracker",
  "name": "Sample tracker",
  "connector": "unit3d",
  "acronym": "ST",
  "url": "https://tracker.example.net"
}
```

Version 2 connector files define the tracker-specific request and response rules in the same file. The `recipe` contains an HTTPS `origin`, an `auth` object, one or two HTTP `steps`, and the account `fields` to read. Steps declare the method, path, query parameters, optional response envelope and success conditions. Field rules select paths or add numeric counters, with optional volume conversion. The shared engine uses stored credentials and checks URLs, authentication and rate limits. Recipes do not contain executable PHP.

Platform updates to a saved version 2 connector can change paths or mappings while retaining the same origin and authentication. A new origin or authentication mode pauses sync until the user chooses **Use published definition** in the tracker editor and confirms the credentials. A version 1 entry uses its legacy adapter. Trackers migrated from databases predating preset IDs retain their existing account configuration and are treated as local.

The BeagleStack platform publishes managed definitions under `/beagletrack/connectors/`. An optional `icon` names a matching PNG or WebP under `/beagletrack/connectors/icons/`, for example `seedpool.png`. BeagleTrack validates and caches these icons and uses the tracker's initials when the image is unavailable.

## SeedBox

Choose a client under Settings and enter the WebUI origin without a path. qBittorrent requires an API key from version 5.2 or newer. Transmission uses the default `/transmission/rpc` endpoint and supports optional RPC credentials. Deluge uses the WebUI password and requires that the WebUI already be connected to its daemon. For a public WebUI use HTTPS. A private IPv4 LAN origin can use HTTP. Use a uniquely scoped credential wherever the client offers one.

Use the SeedBox column headings to sort and click the same heading again to reverse the order. The Tracker heading includes a filter for all torrents, a configured tracker, or unassociated torrents. The search field filters by name. Sorting and filtering apply before pagination. The browser remembers the order and tracker filter.

## Appearance and news

Settings offers Light, Dark and System. Dark is the first-run default. System follows the browser's color-scheme preference. It is an instance preference and is included in a SQLite backup.

The News page reads the English-language BeagleStack feed and loads older entries as the reader scrolls. The News controls and dates use English in every interface language.
