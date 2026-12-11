# Contributing

Use the issue forms for bugs, feature ideas and tracker requests. Include a reproducible example with synthetic data. Report security issues through [SECURITY.md](SECURITY.md). Contact tracker staff through their authorized channels before proposing an authenticated integration. Private technical discussions can be directed to `tracker@beaglestack.com`.

Run `php tests/run.php` from the source archive or repository checkout with the extensions in the installation guide. The distribution smoke suite requires Docker Compose. Build `beagletrack:ci`, create a package with `python3 scripts/package-php.py`, then run `python3 tests/distributions.py --image beagletrack:ci --zip dist/beagletrack-v1.0.5.zip`.

Keep changes focused. Verify the normal entry point and any security boundary the change touches. Preserve the licensing and attribution of bundled and contributed materials.
