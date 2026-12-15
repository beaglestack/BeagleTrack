# BeagleTrack 1.5 handoff

The candidate builds on `main` at `464200a`. The implementation branch is `feature/stable-1.5`. The public release baseline is `v1.0.5`.

The app owns the dispatcher, native v4 runtime, local setup form and remote manifest client. The private maintenance package owns the catalog publisher. Official tracker definitions, icons and publisher must stay outside the public Git tree, archives and Docker images. BCL itself is unchanged.

Run `php tests/run.php`, `php tests/recipe-v4.php`, `node tests/localization.js` and `python3 tests/public_distribution.py`. Use PHP 8.4 with DOM, cURL, SQLite, Sodium and mbstring. Run the distribution workflow for Docker and the native ZIP. The [release report](BEAGLETRACK_1.5_RELEASE_REPORT.md) records the remaining gates.

The user supplied the original BCL export privately. Use it unchanged in an isolated test with fabricated account data, then remove it from any staging roots that feed the public package. Any future live authentication check requires an authorized account and must keep the secret and captured pages private.

To release after every essential gate has passed, review the candidate diff and private catalog deployment, merge through GitHub, create `v1.5.0` from the exact approved commit and run the existing PHP and multi-architecture Docker release workflows. Verify downloads, checksums, image manifests, the runtime source index and the live versioned catalog. Keep existing tags and release assets intact.
