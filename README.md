# FlowForm

**Build workflows, not forms.**

FlowForm is a headless, API-first form and workflow engine for developers. Define multi-step forms with conditional logic in the admin panel, then consume them via a clean REST API — no frontend coupling.

## Features

- Multi-step forms with drag-and-drop field ordering
- Conditional field visibility and required rules (show/hide/require)
- Schema-driven API — fetch the full form structure in one call
- Step-by-step submission with progress tracking
- Field value upsert (create or update in one call)
- Filament admin panel with export, dashboard widgets, and organized navigation
- TypeScript SDK included
- OpenAPI spec and interactive API docs

## Quick Start

```bash
# Clone and install
git clone https://github.com/flowformhq/flowform.git
cd flowform
composer install

# Configure environment
cp .env.example .env
php artisan key:generate

# Set up the database (SQLite by default)
touch database/database.sqlite
php artisan migrate --seed

# Publish Filament assets and start the server
php artisan filament:assets
php artisan serve
```

- **Admin panel:** http://localhost:8000/admin
- **API docs:** http://localhost:8000/docs

## Self-hosting

```bash
git clone https://github.com/Flowformhq/flowform.git && cd flowform
cp .env.example .env
docker compose up -d        # http://localhost:8000/admin
docker compose exec flowform php artisan make:filament-user
```

The container runs nginx, PHP-FPM, a queue worker and the scheduler. On start it runs migrations and, if `APP_KEY` is empty, generates one and saves it in the storage volume (back it up). Data lives in the `flowform_db` (sqlite) and `flowform_storage` (uploads, key) volumes.

[![Deploy to Render](https://render.com/images/deploy-to-render-button.svg)](https://render.com/deploy?repo=https://github.com/Flowformhq/flowform)
[![Deploy to DigitalOcean](https://www.deploytodo.com/do-btn-blue.svg)](https://cloud.digitalocean.com/apps/new?repo=https://github.com/Flowformhq/flowform/tree/main)

- **Render** (`render.yaml`): paid instance with a 1 GB disk for sqlite and uploads. You are asked for `APP_KEY` and `APP_URL`.
- **DigitalOcean App Platform** (`.do/deploy.template.yaml`): managed PostgreSQL. There is no persistent disk, so put uploads in Spaces (`FLOWFORM_UPLOADS_DISK=s3`).
- **Railway** (`railway.json`): create a service from this repo, attach a volume at `/data`, and set `DB_DATABASE=/data/database.sqlite`, `APP_KEY` and `APP_URL`.

On platforms without a persistent storage volume, always set `APP_KEY` yourself: `echo "base64:$(openssl rand -base64 32)"`. See the [deployment guide](https://docs.flowformhq.com/guide/deployment) for backups, TLS, rate limits and upgrades.

## API Overview

Full reference: `/docs/` on any instance, with the OpenAPI 1.0.0 spec at [`public/docs/openapi.yaml`](public/docs/openapi.yaml) (served at `/docs/openapi.yaml`). Stability promise and deprecation policy: [docs/API-STABILITY.md](docs/API-STABILITY.md).

All endpoints are prefixed with `/api/v1/`.

### Forms (public, no auth required)

| Method | Endpoint | Description |
|--------|----------|-------------|
| GET | `/forms` | List active forms (paginated) |
| GET | `/forms/{uuid}` | Get form by UUID |
| GET | `/forms/{slug}/by-slug` | Get form by slug |
| GET | `/forms/{uuid}/schema` | Full schema (steps, fields, options, conditions) |

### Submissions (requires Bearer token)

| Method | Endpoint | Description |
|--------|----------|-------------|
| POST | `/submissions` | Create a draft submission |
| GET | `/submissions/{uuid}` | Get submission with values |
| PATCH | `/submissions/{uuid}` | Update status or metadata |
| POST | `/submissions/{uuid}/values` | Upsert field values |
| POST | `/submissions/{uuid}/advance` | Move to next step |
| POST | `/submissions/{uuid}/retreat` | Move to previous step |
| GET | `/submissions/{uuid}/conditions` | Evaluate field visibility/required states |

### Authentication

FlowForm uses [Laravel Sanctum](https://laravel.com/docs/sanctum) for API authentication. Create a scoped token in the admin panel under **API Tokens** (user menu), or with the CLI:

```bash
php artisan token:create my-app you@example.com --abilities=submissions:read,submissions:write
```

Abilities: `forms:read`, `forms:write`, `submissions:read`, `submissions:write`, `webhooks:manage`. Submission reads need `submissions:read`, submission writes need `submissions:write`, and the GDPR export/erasure routes need every ability. Omitting `--abilities` creates a full-access (`*`) token, as do tokens created before abilities existed.

Then pass it as a Bearer token:

```bash
curl -H "Authorization: Bearer YOUR_TOKEN" http://localhost:8000/api/v1/submissions
```

## TypeScript SDK

A zero-dependency TypeScript client is included in [`sdk/typescript/`](sdk/typescript/).

```typescript
import { FlowFormClient } from "./flowform";

const client = new FlowFormClient("http://localhost:8000", "your-token");

// Fetch form schema
const { data: schema } = await client.getFormSchema("form-uuid");

// Create and complete a submission
const { data: sub } = await client.createSubmission(schema.uuid);
await client.storeValues(sub.uuid, [
  { field_code: "email", value: "alice@example.com" },
]);
await client.updateSubmission(sub.uuid, { status: "completed" });
```

See the [SDK README](sdk/typescript/README.md) for the full method reference.

## Examples

- [`examples/simple-form.ts`](examples/simple-form.ts) — Minimal: fetch form, submit values, complete
- [`examples/multi-step-form.ts`](examples/multi-step-form.ts) — Full: multi-step navigation with conditional fields

Run with:

```bash
FLOWFORM_URL=http://localhost:8000 FLOWFORM_TOKEN=your-token npx tsx examples/simple-form.ts
```

## Tech Stack

- **PHP 8.4** / **Laravel 13** — Backend framework
- **Filament 5** — Admin panel
- **Laravel Sanctum** — API authentication
- **Pest PHP** — Testing
- **Laravel Pint** — Code style

## Development

```bash
# Run tests
vendor/bin/pest

# Fix code style
vendor/bin/pint

# Regenerate API docs
php artisan scribe:generate
```

## Changelog

See [CHANGELOG.md](CHANGELOG.md) for release notes and upgrade steps, and [GitHub Releases](https://github.com/Flowformhq/flowform/releases).

## License

The FlowForm engine is dual-licensed:

- **AGPLv3-or-later** for open-source use. See [LICENSE](LICENSE).
- **Commercial license** available for organizations that cannot accept AGPLv3. Contact licensing@flowformhq.com.

Starter kits and the TypeScript SDK are licensed under the [MIT license](https://opensource.org/licenses/MIT).

See [LICENSE-PROMISE.md](LICENSE-PROMISE.md) for our commitment to keeping the engine open.

## Telemetry

Anonymous install-level telemetry is **off by default** (`FLOWFORM_TELEMETRY_ENABLED=false`) and never collects PII, emails, IPs, hostnames, form names, or submission data. See [docs/telemetry.md](docs/telemetry.md) for the exact allowlisted payload fields, schedule, opt-in/opt-out commands, and retention statement.
