# Security

## Supported versions

| Version | Security support |
| --- | --- |
| [RC01](https://github.com/beaglestack/BeagleTrack/releases/tag/rc01) | Current public prerelease. Security reports are accepted for both the Docker and native PHP distributions. |
| Earlier development builds | Unsupported. |

## Deployment

BeagleTrack stores privileged tracker and SeedBox credentials. Keep it behind a private network, VPN or HTTPS reverse proxy. Compose binds to loopback by default. First-run setup requires a code obtained through the local server CLI and a valid CSRF token. Use HTTPS or loopback during setup. Once the administrator exists, the setup code can no longer be used.

Keep SQLite, backups, sessions and the configuration file outside the Apache document root. Treat the encryption key and database backup together as sensitive. Give the web service account access only to the files it needs. Keep Debian security updates current.

Tracker requests use HTTPS with public DNS validation, pinned resolution and redirects disabled. SeedBox is an administrator-managed connection that permits exact LAN IPv4 origins. Review the optional server allowlists and isolate the application host when local network services need stronger separation. Dashboard website reachability checks carry no tracker credentials.

## Reporting

Report suspected vulnerabilities privately by emailing `tracker@beaglestack.com` with the subject `BeagleTrack security report`. Include the version, installation method, impact and sanitized reproduction steps. Please redact tokens, cookies, passkeys, passwords, database files and internal network details. Use public issues for ordinary bugs after removing sensitive material.
