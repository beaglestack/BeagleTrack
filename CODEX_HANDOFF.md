# BeagleTrack 1.5.1 handoff

The implementation branch is `feature/stable-1.5`. It builds on public `main` at `464200a`. The candidate previously tested by the release owner was `b321014`. The current public Stable remains `v1.0.5` until the 1.5.1 release gate passes.

Keep the primary Docker deployment separate from the BCL development environment and its native BeagleTrack fixture. Consult the private operator handoff for infrastructure addresses. The release work does not update the primary installation.

The release owner confirmed healthy startup, preserved data, Recipe v4 import and a successful subsequent synchronization using the saved alternative 2FA token. Repository tests use synthetic recipes and responses. A recipe with no reusable verification step runs the login sequence on each sync.

Run `php tests/run.php`, `php tests/recipe-v4.php`, `node tests/localization.js` and `python3 tests/public_distribution.py`. Use PHP 8.4 with DOM, cURL, SQLite, Sodium and mbstring. The CI builds both Docker architectures, checks the runtime inventory and tests the native package and upgrades. [Release status](BEAGLETRACK_1.5.1_RELEASE_REPORT.md)

The application owns the connector engine, importer and catalog client. The private maintenance package owns the catalog publisher. Official definitions, icons and publisher code stay outside public Git, archives and images. New tracker definitions require a separate manual approval. Verify the official endpoint's modern negotiation before making the Stable release. Use synthetic fixtures for all catalog tests.

After the gates pass, integrate the candidate without rewriting history, create `v1.5.1` from the exact approved main revision, produce and check the draft assets, build the multi-architecture versioned image, and publish the Stable GitHub release. Promote `stable` and `latest` only after external artifact verification. Preserve historical tags and releases.
