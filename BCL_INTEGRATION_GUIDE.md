# BCL integration guide

Export the portable Recipe from BCL 2.1. BCL can design, validate and test a connector without an application code change. In BeagleTrack 1.5.1 open **Add Tracker**, choose **Import Recipe JSON** and select that file. Review the tracker origin and dynamically generated credential fields, then use **Test connection**. Save the tracker after checking the result. A persistent alternative 2FA token is encrypted and reused by normal synchronization. Enter a one-time TOTP for the test or use **Sync with entered credentials** in the saved tracker's edit dialog. If your tracker was saved before the alternative-token support, enter and save the token once.

A deployment can provide a Recipe through the official catalog instead. The picker builds the credential form from `authentication.credentials`. Normalized statistics flow into the existing account history from the same synchronization path used by legacy connectors. See the [schema](RECIPE_V4_SPECIFICATION.md) and [fixture](tests/recipe-v4.php).

## Export and compatibility

- Export the v4 root object with the original BCL identifiers. Keep credentials, cookies, captured responses and workspace state outside the portable export.
- Set response types and confirm every extraction references a response-producing step. Use steps of type `ignore` for intermediate requests whose response is used only for the HTTP exchange or immediate checks.
- Define verification with a positive authenticated marker if the sequence can safely resume. The app uses a private, encrypted session of up to 15 minutes. A recipe that needs responses from its login steps reruns authentication.
- A locally expired session is replaced during synchronization when the saved credentials suffice. If the origin rejects a cached session before its local expiry, the app discards it and keeps earlier statistics. The next synchronization starts a new login. A recipe without a reusable verification step runs its login on every synchronization.
- Account mappings must match supported BeagleTrack fields. The application requires at least one mapping at import. BCL can save unfinished workspaces without a mapping.
- Request metadata exported by BCL, including description, notes, purpose and status, survives import. `authentication_required` is also checked against the selected authentication source.

## Diagnostics

| Stage | What to check |
| --- | --- |
| Import | v4 root, valid IDs, allowed keys, defined references and mapping |
| Authentication | Enter the required values, confirm the prior form selector and set a reliable success rule |
| Retrieval | Verify the HTTPS origin, path, authentication source, redirect policy and response type |
| Extraction | Re-run the selector or JSON path against a synthetic capture matching the page shape |
| Normalization | Check the selected byte policy, decimal and thousands separators and ordered operations |
| Mapping | Verify required fields are present and that the emitted value matches the account field's type |
| Catalog | Refresh the picker and check skipped-entry counts. An unavailable or partial manifest can reuse prior entries. |

The synchronization response exposes a stage, step or field identifier. Upstream bodies, credentials and session cookies remain outside the diagnostics. Existing applications that understand only v1 and v2 receive the compatibility manifest.
