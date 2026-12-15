# Third-party notices

Copyright © 2026 BeagleStack contributors for original BeagleTrack material and modifications. BeagleTrack is licensed under GNU GPL version 3 only. Third-party items retain their applicable notices and terms. [LICENSE](LICENSE)

| Component | Origin and license | Included notice |
|---|---|---|
| Chart.js 4.6.3 | MIT | [Source](https://github.com/chartjs/Chart.js/tree/027cc91d6ef936d545bb4eb630aecf298240c02a) · [Notice](public/assets/LICENSE-chartjs.txt) |
| @kurkle/color 0.6.6 | MIT, included in Chart.js UMD | [Source](https://github.com/kurkle/color/tree/95f376562d3440ee2293a561baad60d2f267d04e) · [Notice](public/assets/LICENSE-kurkle-color.txt) |
| Lucide static 1.88.0 | ISC with MIT notices for Feather-derived icons | [Source](https://github.com/lucide-icons/lucide/tree/2f44fd7ca3943a86f73de4416ab316c8261eb232) · [Notice](public/assets/LICENSE-lucide.txt) |
| Barlow Semi Condensed, Fontsource package 5.3.1 | SIL Open Font License 1.1, retained for the bundled font files | [Font source](https://github.com/jpt/barlow) · [Packaged version](https://registry.npmjs.org/@fontsource/barlow-semi-condensed/5.3.1) · [Notice](public/assets/LICENSE-barlow.txt) |

The bundled Chart.js UMD JavaScript has its source map reference removed. The font files are four Latin WOFF2 styles from Fontsource's Barlow Semi Condensed 5.3.1 package. The Lucide SVGs are combined into a local sprite.

## Yata-Dash

BeagleStack adapted tracker interoperability material from the Yata-Dash contributors on 2026-12-09. The reference is `Beta-20261207`, commit `6c982140dd1a79130ab696e8ee0e5083e518caeb`. The upstream GNU GPL version 3 license, including its original Free Software Foundation notice, is reproduced in this distribution. [Upstream source and contributors](https://github.com/Yata-Dash/Yata-Dash/tree/6c982140dd1a79130ab696e8ee0e5083e518caeb) · [Upstream license](https://github.com/Yata-Dash/Yata-Dash/blob/6c982140dd1a79130ab696e8ee0e5083e518caeb/LICENSE)

| BeagleTrack component | Adaptation and upstream scope |
|---|---|
| `CatalogApiConnector.php` | PHP adaptations of request patterns and response mappings for AnimeBytes, Anthelion, BroadcastTheNet, GazelleGames, Hawke-uno, Nebulance, Orpheus, Redacted, RetroFlix and SpeedApp. References include their files under `defs/trackers/`, the shared Gazelle definitions in `defs/types/`, and `internal/fetch/fetch.go`. BeagleTrack uses its own request validation and persistence. |
| `MamConnector.php`, `Unit3dConnector.php`, `TrackerDetails.php` | Existing PHP connectors extended with selected account fields and mappings. References include `defs/trackers/mam.json`, `defs/types/unit3d.json`, tracker-specific JSON definitions and the upstream fetcher. BeagleTrack retains its own cookie and bearer-token transport and distinguishes counts from boolean flags. |
| Tracker definitions in historical distributions | 33 definitions translated to BeagleTrack's JSON schema. The historical provenance record maps every ID to its upstream file and names the shared source profiles. Current official definitions are maintained in the separate BeagleStack catalog. [Historical definition provenance](https://github.com/beaglestack/BeagleTrack/blob/rc01/platform/beagletrack/connectors/PROVENANCE.tsv) |

BeagleTrack adapts its native v4 schema helpers, HTTP execution, parser and response filtering from BeagleStack's own BCL 2.0 modules. The corresponding adapted source ships under `app/connectors/v4/`.

BeagleTrack implements the PHP recipe engine, HTTP safeguards, administrator setup, credential storage, data model, dashboard, charts integration, SeedBox adapters, news client and distribution tooling in its own code. The recipe engine executes BeagleTrack JSON definitions. The deployed presets contain API mappings for account metrics. Yata-Dash's scraping rules, selectors, invite datasets, permissions and approvals are outside this distribution.

BeagleTrack and BeagleStack names and the beagle image identify the project. The platform package includes BeagleTrack's monogram PNG artwork. The project logo is supplied as SVG.
