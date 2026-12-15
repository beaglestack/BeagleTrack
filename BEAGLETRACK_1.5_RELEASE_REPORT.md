# BeagleTrack 1.5.0 release report

This document tracks the candidate for BeagleTrack 1.5.0 Stable. The current public Stable remains v1.0.5.

## Changes

- Native BCL Recipe v4 validation and execution under `app/connectors/v4/`, routed through the existing connector registry alongside v1 and v2 adapters.
- Version-negotiated catalog acquisition, per-entry isolation, refresh diagnostics and last-known-valid cache under `app/platform-connectors.php`. The legacy publisher emitted an experimental form Recipe as v2, which the v2 validator rejected. A single rejected item previously prevented acquisition of all items in the same manifest.
- Dynamic credentials, private JSON import and manual refresh through `app/tracker-form.php`, `public/assets/app.js` and the authenticated HTTP endpoints.
- Migration 010 creates an encrypted session cache keyed by tracker and recipe binding. Existing statistics, credentials and account records keep their storage format. Failed syncs preserve the last valid data.
- The private publisher negotiates legacy and modern manifests. The public packaging guard rejects tracker definitions and publisher code in the distributable paths.

## Verification

Record the final acceptance results before publishing. See [schema](RECIPE_V4_SPECIFICATION.md), [integration guide](BCL_INTEGRATION_GUIDE.md) and [upgrade and rollback](docs/UPGRADE.md).

## Publication

The candidate is intended for `feature/stable-1.5`. Publication requires approval through the stated acceptance tests, including distribution verification and a successful rollout and smoke test of the official catalog endpoint. The tag and corresponding artifacts are created after those gates are met.
