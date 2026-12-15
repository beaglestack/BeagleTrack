# BeagleTrack 1.5.0 release report

This report covers the 1.5.0 candidate on [feature/stable-1.5](https://github.com/beaglestack/BeagleTrack/tree/feature/stable-1.5). The current public Stable remains [v1.0.5](https://github.com/beaglestack/BeagleTrack/releases/tag/v1.0.5).

## Changes

- [Recipe v4 runtime](app/connectors/v4) and [dispatcher](app/connectors/ConnectorRegistry.php) execute portable BCL exports alongside the existing v1 and v2 adapters. HTTP checks enforce a public DNS address, pinned connections, same-origin HTTPS redirects, bounded responses and per-host throttling.
- [Catalog acquisition](app/platform-connectors.php) negotiates the manifest format, isolates invalid entries, retains the last valid cache and supports manual refresh in [Add Tracker](app/tracker-form.php). The old publisher emitted an experimental form Recipe as v2, which the v2 validator rejected. The old client then dropped the whole manifest.
- [Tracker persistence](app/trackers.php) retains durable credentials encrypted and handles short-lived 2FA input for the current foreground request. [Migration 010](app/migration-010.sql) creates an encrypted session cache keyed by tracker and recipe binding.
- A separate private publisher provides legacy and modern manifests. The [distribution guard](scripts/check_public_distribution.py) checks refs, ZIPs, Docker context and image layers for catalog-only material.

## Acceptance

| Case | Result |
| --- | --- |
| TC-01 and TC-02 | The client consumed a mixed manifest, skipped invalid records and retained its last valid cache during interruption. |
| TC-03 | Browser and isolated fixture tests covered Recipe v4 import, credential visibility, the login and form sequence, cookie handling and eight mapped metrics. |
| TC-04 | The PHP legacy suite passed in staging, including a UNIT3D API response fixture. |
| TC-05 | Fixtures exercised rejected credentials, failed authentication conditions, expired session, timeout, HTTP 502, missing HTML selector, missing required mapping, failed normalization and unavailable catalog. |
| TC-06 | A v1.0.5 SQLite database upgraded from schema 9 to 10 on isolated PHP 8.4. A repeat open preserved the administrator, tracker, history, encrypted credentials, SeedBox and theme. |
| TC-07 | The local native PHP and source ZIPs passed the packaging guard. Docker and the installer are tracked in [candidate CI](https://github.com/beaglestack/BeagleTrack/actions?query=branch%3Afeature%2Fstable-1.5). |
| TC-08 | Automated coverage includes origin and path rejection, rejection of literal secrets, per-tracker session storage, encrypted credentials, temporary code handling and secret-free export. |

## Publication gates

This initial candidate was succeeded by the 1.5.1 preparation. See the [current release report](BEAGLETRACK_1.5.1_RELEASE_REPORT.md) for publication gates and verification.

The original tracker export and publisher stay outside the Git branch and distributable artifacts. See the [schema](RECIPE_V4_SPECIFICATION.md), [BCL guide](BCL_INTEGRATION_GUIDE.md), [handoff](https://github.com/beaglestack/BeagleTrack/blob/feature/stable-1.5/CODEX_HANDOFF.md) and [upgrade and rollback](docs/UPGRADE.md).
