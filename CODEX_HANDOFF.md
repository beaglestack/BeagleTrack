# BeagleTrack 1.5.1 handoff

The implementation was prepared on `feature/stable-1.5`. The owner-tested candidate was `b321014`. Use the `v1.5.1` release tag to identify the exact Stable source. [Stable release](https://github.com/beaglestack/BeagleTrack/releases/tag/v1.5.1)

Keep the primary Docker deployment separate from the BCL development environment and its native BeagleTrack fixture. Consult the private operator handoff for infrastructure addresses. The release work does not update the primary installation.

The release owner confirmed healthy startup, preserved data, Recipe v4 import and a successful subsequent synchronization using the saved alternative 2FA token. Repository tests use synthetic recipes and responses. A recipe with no reusable verification step runs the login sequence on each sync.

Run `php tests/run.php`, `php tests/recipe-v4.php`, `node tests/localization.js` and `python3 tests/public_distribution.py`. Use PHP 8.4 with DOM, cURL, SQLite, Sodium and mbstring. The CI builds both Docker architectures, checks the runtime inventory and tests the native package and upgrades. [Release status](BEAGLETRACK_1.5.1_RELEASE_REPORT.md)

The application owns the connector engine, importer and catalog client. The private maintenance package owns the catalog publisher. Official definitions, icons and publisher code stay outside public Git, archives and images. New tracker definitions require a separate manual approval. The operator confirmed the modern manifest was complete with zero rejections, and both public manifest representations retained the four existing entries. Use synthetic fixtures for all catalog tests.

The Stable release is tagged at `1a962d17fb838a8c8b175c5305f20db6852fa361`. Verified download, CI and registry references are recorded in the [release report](BEAGLETRACK_1.5.1_RELEASE_REPORT.md). For an existing Docker deployment, apply the [documented upgrade](docs/UPGRADE.md#docker) within its existing Compose project and preserve the data volume and settings.

For later releases, verify both catalog representations and all public artifacts before promoting Docker aliases. Keep historical tags and artifacts tied to their original source.
