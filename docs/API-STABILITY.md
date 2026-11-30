# FlowForm API Stability Promise

**Last updated:** November 2026 · **Spec version:** `1.0.0`

The machine-readable contract is the OpenAPI spec committed at [`public/docs/openapi.yaml`](../public/docs/openapi.yaml), served by every instance at `/docs/openapi.yaml`, with HTML reference docs at `/docs/` and a Postman collection at `/docs/collection.json`. CI fails if a registered `api/v1` route is missing from the spec, or if the committed spec is stale.

## v1 Stable Endpoints

All endpoints under `GET /api/v1/*` are designated as **v1 stable**. This means:

1. **No breaking changes** will be introduced to these endpoints without a minimum **6-month deprecation window**.
2. Breaking changes are announced via:
   - A `Deprecation` HTTP header in the API response
   - A `X-Sunset` HTTP header indicating the removal date
   - A changelog entry in the GitHub releases
   - An email to registered API consumers (if opted in)
3. After the deprecation window, the breaking change ships in a new major API version (e.g., `v2`).

## What counts as a breaking change

- Removing an endpoint
- Removing or renaming a request parameter or response field
- Changing a field's type
- Changing authentication requirements
- Changing error response formats
- Adding a new required parameter

## What does NOT count as a breaking change

- Adding a new optional request parameter
- Adding a new field to a response body
- Adding a new endpoint
- Adding a new enum value to a field (unless the field documents a closed set)
- Changing the order of fields in a JSON response
- Changing error message text (not structure)

## Stable endpoint list

The following endpoints are covered by this promise:

| Endpoint | Method | Auth | Status |
|---|---|---|---|
| `/api/v1/f/{slug}` | POST | none (optional `X-FlowForm-Secret`) | Stable |
| `/api/v1/forms` | GET | none, or token with `forms:read` (lists your own forms) | Stable |
| `/api/v1/forms/{uuid}` | GET | none | Stable |
| `/api/v1/forms/{slug}/by-slug` | GET | none | Stable |
| `/api/v1/forms/{uuid}/schema` | GET | none | Stable |
| `/api/v1/forms/{uuid}/submissions` | GET | `submissions:read` | Stable |
| `/api/v1/public/submissions` | POST | none (creates an unowned draft) | Stable |
| `/api/v1/public/submissions/{uuid}` | GET, PATCH | none (unowned drafts; the submission UUID is the access key) | Stable |
| `/api/v1/public/submissions/{uuid}/values` | POST | none (unowned drafts; the submission UUID is the access key) | Stable |
| `/api/v1/public/submissions/{uuid}/advance`, `/retreat` | POST | none (unowned drafts; the submission UUID is the access key) | Stable |
| `/api/v1/public/submissions/{uuid}/conditions` | GET | none (unowned drafts; the submission UUID is the access key) | Stable |
| `/api/v1/submissions` | POST | `submissions:write` | Stable |
| `/api/v1/submissions/{uuid}` | GET | `submissions:read` | Stable |
| `/api/v1/submissions/{uuid}` | PATCH | `submissions:write` | Stable |
| `/api/v1/submissions/{uuid}/values`, `/advance`, `/retreat` | POST | `submissions:write` | Stable |
| `/api/v1/submissions/{uuid}/conditions` | GET | `submissions:read` | Stable |
| `/api/v1/webhooks` | GET, POST | `webhooks:manage` | Stable |
| `/api/v1/webhooks/{uuid}` | DELETE | `webhooks:manage` | Stable |
| `/api/v1/compliance/dpa` | GET | none | Stable |
| `/api/v1/compliance/gdpr/export` | GET | every ability (or `*`) | Stable |
| `/api/v1/compliance/gdpr/erasure` | POST | every ability (or `*`) | Stable |
| `/api/v1/mcp` | POST | per tool (see below) | Stable |

### Auth contract
- Tokens are Laravel Sanctum bearer tokens (`Authorization: Bearer <token>`). Abilities: `forms:read`, `forms:write`, `submissions:read`, `submissions:write`, `webhooks:manage`; `["*"]` grants all. A missing ability returns `403` (except on MCP, see below); an invalid or expired token returns `401`. Tokens may carry an expiry (`expires_at`).
- MCP tools require: `list_forms` and `get_form_schema` → `forms:read`; `create_form` → `forms:write`; `submit_form` → `submissions:write`; `list_submissions` → `submissions:read`. Any valid token can call `/api/v1/mcp`; a tool call without the ability answers HTTP `200` with a JSON-RPC result carrying `isError: true`.

### Webhook contract
Deliveries (legacy per-form `webhook_url` and REST-hook subscriptions) are `POST` JSON with the headers below. The two signature headers are sent whenever a signing secret exists: always for subscriptions (`whsec_...`, returned once on creation), and for legacy form webhooks only when the form has a webhook secret.
- `X-FlowForm-Signature`: hex HMAC-SHA256 of the raw body (legacy)
- `X-FlowForm-Signature-256`: `t=<unix>,v1=<hex HMAC-SHA256 of "<t>.<raw body>">` (verify this one, and reject timestamps older than 5 minutes)
- `X-FlowForm-Delivery-Id` (stable per submission and subscription; use it for idempotency), `X-FlowForm-Event`, `X-FlowForm-Submission-Id`, `X-FlowForm-Timestamp`
- Body: `{ "event", "subscription_id", "form": { "id", "name", "slug" }, "submission": { "id", "status", "submitted_at", "data", "meta" } }`. All ids are UUIDs; `subscription_id` is `null` for legacy form webhooks. A `410 Gone` response deletes the subscription.

## Versioning strategy

FlowForm uses **URL-based versioning** (`/api/v1/`, `/api/v2/`). We do not plan to use header-based versioning.

When `v2` is introduced, `v1` will continue to be supported for at least 12 months from the `v2` release date.

## Feedback

If you have concerns about an upcoming change, open a GitHub Issue with the `api` label.
