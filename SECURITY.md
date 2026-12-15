# Security

## Supported versions

| Version | Security support |
| --- | --- |
| [v1.0.5](https://github.com/beaglestack/BeagleTrack/releases/tag/v1.0.5) | Docker and native PHP. |
| v1.5.1 candidate | Release verification on `feature/stable-1.5`. |
| RC01 | Superseded by v1.0.5. |
| Earlier development builds | Unsupported. |

## Deployment

BeagleTrack stores privileged tracker and SeedBox credentials. Keep it behind a private network, VPN or HTTPS reverse proxy. Compose binds to loopback by default. Any visitor admitted by the deployment can create the administrator on an empty instance. Complete setup while access is limited to trusted clients. Setup requires a valid CSRF token and closes after an atomic database write creates the administrator.

Keep SQLite, backups, sessions and the configuration file outside the Apache document root. Treat the encryption key and database backup together as sensitive. Give the web service account access only to the files it needs. Keep Debian security updates current.

Tracker requests use HTTPS with public DNS validation, pinned resolution and redirects disabled. SeedBox is an administrator-managed connection that permits exact LAN IPv4 origins. Review the optional server allowlists and isolate the application host when local network services need stronger separation. Dashboard website reachability checks carry no tracker credentials.

## Reporting

Report suspected vulnerabilities privately by emailing `tracker@beaglestack.com` with the subject `BeagleTrack security report`. Include the version, installation method, impact and sanitized reproduction steps. Please redact tokens, cookies, passkeys, passwords, database files and internal network details. Use public issues for ordinary bugs after removing sensitive material.
