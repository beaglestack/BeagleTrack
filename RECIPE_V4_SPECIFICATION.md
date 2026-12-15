# Recipe v4 specification

BeagleTrack accepts the portable JSON exported by BCL 2. Use a single root object with integer `version: 4`, `identity` and a nonempty `mapping`. Supported sections are `authentication`, `retrieval`, `extractions` and `normalizations`. At least one request is required. References use IDs of 1–48 lowercase ASCII letters, digits, hyphens or underscores, starting with a letter.

## Identity and credentials

| Object | Properties |
| --- | --- |
| `identity` | Required strings `id`, `name`, `origin`. Optional `url`, `alternatives` (up to 10 URLs), `schema`, `type`, `acronym`, `tracker_type`, `description`, `notes`. The ID `custom` is reserved. The origin is a public HTTPS hostname on port 443. |
| `authentication` | `mode` defaults to `none`. Values are `none`, `bearer`, `header`, `query`, `cookie`, `basic`, `form`, `json`, `rpc`, `multi`. `credentials` is a list of up to 20 declarations. `steps` is a list of up to 8 requests. `verify` is an optional GET or HEAD request. |
| Credential | Required `id`. Optional strings `name` and `type`, and booleans `required`, `visible`, `sensitive`. BCL's current portable schema has no credential description or default value property. |
| Mode arguments | `credential` selects the declared input for bearer, header, query, cookie or RPC. Basic uses declared `username` and `password` IDs. `name` selects a header, query parameter or cookie. Header prefix is empty or `token `. RPC supports `rpc_method: "userInfo"`. |

Credentials are entered separately in the app. A full string such as `{api_token}` refers to a credential or a value from a preceding response. A placeholder occupying one path segment is additionally constrained to a safe identifier. Hidden values and response variables stay within the execution or its verified session.

The `Persistent 2FA Token` credential type explicitly requests encrypted storage. The existing `Alternative 2FA Token` type also persists when its ID is distinct from the legacy TOTP IDs or it binds to an explicit alternative-token parameter such as `alt2FAToken`. A one-time-code binding such as `otpkey` retains temporary handling. Older BCL exports can use `totp` for either credential, so a legacy ID and an ambiguous binding preserve one-time semantics. TOTP values are used only for the current foreground request. None of the credential values are included in connection definitions or BeagleTrack data exports.

## Requests and verification

`retrieval` accepts up to 12 requests. IDs are unique across authentication, verification and retrieval. Each request accepts:

- `id` and optional `name`, `description`, `notes`, `purpose`, `status` for identification and BCL metadata.
- `method` (`GET`, `HEAD`, `POST`), `path` (absolute path at the declared origin, query supplied separately), `query` (object, up to 32 entries), `headers` (object, up to 24 entries), and `user_agent`.
- `body_type` (`none`, `form`, `json`) and `body` for POST. A form may use `hidden: {"step":"login","selector":{"css":"form#login"}}`. Explicit fields override hidden inputs with the same name. An XPath selector uses the `xpath` key.
- `response_type` (`auto`, `json`, `html`, `xml`, `text`, `ignore`), optional JSON `root`, `extract` (object of named response variables), and `success` and `failure` conditions.
- `timeout` from 1 to 30 seconds, `delay` from 0 to 5000 ms, `redirects` (boolean, off by default) and `max_redirects` from 0 to 6. The app applies a 2100 ms minimum between step starts and a 58-second sequence deadline. Host rate limits and connection limits also apply to redirects.
- `auth_source` (`configured` or `none`) and optional boolean `authentication_required`. Anonymous retrieval receives an isolated jar and no credential variables. An explicitly authenticated request cannot be anonymous.

A condition uses `type` (`status`, `cookie`, `url`, `text`, `header`, `json`, `css`, `xpath`, `xml_xpath`), optional `expression`, optional `operator` (`present`, `absent`, `equals`, `contains`) and optional `equals`. Providing `equals` selects equality when `operator` is omitted. Groups use `{"all":[…]}` or `{"any":[…]}`. For session reuse supply a `verify` request with positive evidence from an authenticated page or response. A status code alone does not establish a reusable session.

## Extract, normalize and map

| Section | Rules |
| --- | --- |
| `extractions` | Up to 50 rules with `id`, `method`, `expression`, and a `source` request ID for response-based rules. Methods are `json`, `css`, `xpath`, `xml_xpath`, `regex`, `constant`, `header` and `variable`. Optional `attribute`, regex `group`, `value`, `name`, `notes` and `separator` apply to the relevant methods. `multiple` is `first`, `last`, `all`, `join` or `only`. `missing` is `null`, `default` or `error`. Set `default` explicitly when needed. |
| `normalizations` | Up to 50 pipelines with `id`, optional `name` and up to 24 ordered `operations`. Each operation contains `type` plus its arguments, selected from `value`, `format`, `units`, `search`, `values`. |
| `mapping` | An object keyed by a supported account statistics or detail field. A binding has an `extraction` ID, optional `normalization` ID and optional boolean `required`. A missing optional field leaves that value unchanged on synchronization. Zero remains a valid numeric result. |

Operations include `string`, `integer`, `float`, `boolean`, `date`, `timestamp`, `bytes`, `legacy_volume`, `human_size`, `ratio`, `trim`, `replace`, `regex_replace`, `decimal`, `thousands`, `upper`, `lower`, `null`, `map`, `add`, `subtract`, `multiply`, and `divide`. Use `search` and `value` for replacements, `values` for lookup objects, `format` for date input and `units` for byte parsing. Byte policies are `strict`, `si` and `legacy-binary`. An explicit `null` operation can supply a replacement value.

The decoder limits an individual v4 file to 64 KiB and JSON depth 48. The HTTP transport caps response bodies at 256 KiB. HTML requires PHP 8.4 with DOM. XML requires DOM and Unicode case conversion requires mbstring.

## Minimal complete export

```json
{
  "version": 4,
  "identity": {"id": "example", "name": "Example", "origin": "https://tracker.example.net"},
  "authentication": {"mode": "none", "credentials": [], "steps": []},
  "retrieval": [{"id": "account", "method": "GET", "path": "/api/account", "response_type": "json"}],
  "extractions": [{"id": "uploaded", "source": "account", "method": "json", "expression": "account.uploaded"}],
  "normalizations": [{"id": "as_bytes", "operations": [{"type": "bytes", "units": "si"}]}],
  "mapping": {"uploaded": {"extraction": "uploaded", "normalization": "as_bytes", "required": true}}
}
```

The example is for schema validation. Use the self-contained [recipe test](tests/recipe-v4.php) for offline execution and an eight-field HTML case. The validator and parsers are under [app/connectors/v4](app/connectors/v4).
