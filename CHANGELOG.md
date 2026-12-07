# Changelog

All notable changes to the FlowForm engine. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](https://semver.org/). While FlowForm is `0.x`, a minor version may contain changes that need action on upgrade; they are always listed under **Upgrade notes**.

The HTTP API has its own version (`/api/v1`, OpenAPI `1.0.0`) and stability promise: see [docs/API-STABILITY.md](docs/API-STABILITY.md).

## [0.2.0] - 2026-12-07

### Upgrade notes

- **One new migration.** It clears the provider OAuth tokens previously stored in `social_accounts` (see Security). Run `php artisan migrate --force`, or let the Docker entrypoint do it.
- **Docker image:** the container now runs an entrypoint on every start. It creates the storage directories and the sqlite file, runs `migrate --force` (set `FLOWFORM_RUN_MIGRATIONS=false` to skip), seeds the default field types on an empty install, and runs `optimize`. If `APP_KEY` is empty, it generates one and saves it to `storage/app/.app_key` in the storage volume. **Back that key up**, or set `APP_KEY` yourself: encrypted data can't be decrypted without it.
- **Docker Compose:** the stock `docker-compose.yml` now reads `.env` through `env_file`, so every variable reaches the container. It always sets `APP_ENV=production`, `APP_DEBUG=false` and `LOG_CHANNEL=stderr`; override them in `docker-compose.override.yml` if needed. The sqlite volume (`flowform_db`) is now mounted at `/data` instead of over `/var/www/html/database`. It's the same volume, so existing data is kept at `/data/database.sqlite` with no manual step, unless your `.env` sets `DB_DATABASE` to the old `/var/www/html/database/database.sqlite` path: remove that line or change it to `/data/database.sqlite`.
- **Telemetry is off by default.** Installs that relied on the old default (no `FLOWFORM_TELEMETRY_ENABLED` in `.env`, or the stock compose file) stop sending the anonymous install ping. To keep it, set `FLOWFORM_TELEMETRY_ENABLED=true`. A previous opt-in is kept; pings still need an admin to have run `php artisan flowform:telemetry:opt-in`, as before.
- **Trusted proxies:** `TRUSTED_PROXIES` (default `*`) replaces the hard-coded "trust every proxy". `*` now trusts only the proxy that connects to the app. Behind a chain of proxies (for example Cloudflare → Traefik → app), set it to a comma-separated list of your proxies' IPs/CIDRs. If the app is exposed with no proxy in front, set it to empty.
- **Social login:**
  - Providers are listed in `FLOWFORM_AUTH_PROVIDERS` (default `github,google`). A provider's button and routes only appear when its client ID and secret are set; otherwise `/auth/{provider}/*` returns 404.
  - Social sign-in now needs an email the provider reports as verified; without one it is refused and no account is created.
  - A social login is now linked to an existing account only when both the provider's email and the local account's email are verified. Accounts created with a password are not email-verified, so they keep signing in with their password; they can't be linked to a social login.

### Added

- **Webhook delivery log in the admin panel** (#64):
  - a Deliveries tab on each form (status, response code, attempt, duration) with a manual retry for failed deliveries
  - a Settings → Webhooks page showing each subscription's and form webhook's health, where subscriptions can be disabled, re-enabled or deleted
- **OpenAPI 3 specification (`1.0.0`)** covering every `/api/v1` route, with auth requirements and request/response examples. It's served by each instance at `/docs/` (HTML) and `/docs/openapi.yaml`, plus a Postman collection. CI fails if the committed spec drifts from the code. `docs/API-STABILITY.md` now has the full endpoint table with auth requirements, the token-ability contract and the webhook contract (#2).
- **Self-hosting** (#9):
  - the Docker entrypoint described above
  - a scheduler (`schedule:work`) running next to the queue worker in the image
  - `php artisan flowform:make-admin {email}` to give an existing user admin rights
  - a Render Blueprint (`render.yaml`, with a persistent disk) and a DigitalOcean App Platform spec (`.do/deploy.template.yaml`, managed PostgreSQL), plus an updated `railway.json`. These were checked against each platform's spec format but not yet deployed end to end.
  - deploy buttons and a self-hosting section in the README
- `FLOWFORM_AUTH_PROVIDERS` to choose the social login providers (#4).
- `TRUSTED_PROXIES` to control which proxies' `X-Forwarded-*` headers are trusted (#118, #129).
- `FLOWFORM_TELEMETRY_CRON` now sets when the telemetry ping runs. An invalid value falls back to daily at midnight (#120).
- `.env.example` documents every `FLOWFORM_*` variable.
- Issue and pull request templates (#3).
- Project infrastructure for the hosted instances: CI builds an engine image for every commit on `main` and pushes it to GHCR tagged with the commit SHA (`<sha>` and `sha-<7>`, never `latest`) (#92). A deploy script for the hosted instances takes a database backup, waits for a health check and rolls back automatically on failure (#93). It replaces the deploy workflow, which had never worked (#29).

### Changed

- Telemetry is off by default (`FLOWFORM_TELEMETRY_ENABLED=false`). The opt-in prompt now defaults to No, and `flowform:telemetry:opt-in` refuses to run while telemetry is disabled in config. `docs/telemetry.md` lists the exact payload fields (#5).
- Social login matches emails case-insensitively and stores new social users' emails in lowercase (#127).
- Changing an account's email address clears its verified status (#4).
- The prod compose file and env template in `deploy/` match the real hosted layout: SHA-pinned images, sqlite in `/data`, and a health check (#91).
- `.do/deploy.template.yaml` replaces `deploy-do.json`, which wasn't a format DigitalOcean reads (#9). `deploy/vps-deploy.sh` is removed (#91).

### Fixed

- The Docker image failed to start, because supervisord's log directory was missing (#9).
- The stock `docker-compose.yml` passed only a fixed set of variables, so `MAIL_*`, social login and most `FLOWFORM_*` settings never reached the container. `.env.example` also left the published port out of `APP_URL`, so links in queued mail pointed at `http://localhost` (#9).
- `/docs/` returned 404 on Docker installs, because the API reference was never generated into the image (#2).
- Accounts created through social login weren't marked as email-verified. New ones now are; accounts created before 0.2.0 keep their current status (#4).
- The compose file turned telemetry on by default, contradicting the opt-in default (#9).
- The platform health checks pointed at `/api/v1/forms`; they now use `/up` (#9).

### Security

- **Social login account linking (high).** On instances with social login enabled and open registration, someone who registered another person's email address first could receive that person's later GitHub/Google sign-in. Linking now requires a verified email on both sides, and changing an account's email clears its verification. Upgrade if you use social login (#4).
- **Client IP spoofing in rate limiting (medium).** All proxies were trusted, so behind a proxy that appends to `X-Forwarded-For`, or with the app exposed directly, a client could choose the IP used for per-IP rate limits. Upgrade, and set `TRUSTED_PROXIES` as described in the upgrade notes if you run behind a proxy chain or with no proxy (#118, #129).
- **Provider OAuth tokens no longer stored (low).** On instances with social login, the GitHub/Google access and refresh tokens were stored in plain text and never used. They are no longer saved, and the new migration deletes existing ones (#119).
- **Docker build context (low).** Locally built images could include a developer's sqlite database, `.env.*` files or uploads. They are now excluded at any depth. If you pushed a locally built image to a registry, rebuild it and delete the old one (#125).

### Ecosystem

These live in their own repositories and aren't versioned with the engine:

- **Starter kits** ([Flowformhq/starter-kits](https://github.com/Flowformhq/starter-kits)):
  - The React, Vue and Livewire kits now work with the engine's guest submission routes; before, they failed without an API token. They also support endpoint mode (`POST /api/v1/f/{slug}`).
  - The Livewire kit's component now registers with Livewire and keeps working after the first request.
  - The browser kits no longer take an API token.
  - Each kit can be installed as a package of components. They are not yet published to npm or Packagist; use them from the repository for now.
- **n8n community node** ([Flowformhq/n8n-nodes-flowform](https://github.com/Flowformhq/n8n-nodes-flowform)): a trigger on new submissions through webhook subscriptions, with signature verification, plus Get Many / Get Schema actions. Not yet published to npm.
- **Docs** ([docs.flowformhq.com](https://docs.flowformhq.com)): a rewritten self-hosting guide; a corrected webhooks guide (`X-FlowForm-Signature-256` verification against the raw body, the real retry schedule, `X-FlowForm-Delivery-Id`); social login; and the starter kits.

## [0.1.0] - 2026-11-27

The first public engine release, rolled up from the releases deployed between 2026-11-24 and 2026-11-27.

### Added

- Form endpoints: `POST /f/{slug}` (HTML forms) and `POST /api/v1/f/{slug}` (JSON/multipart). They support:
  - a honeypot, Turnstile/hCaptcha, and Allowed Domains
  - `_next` redirects, including to a form's own allowed domains
  - a per-form server-to-server secret and `_source` attribution
- File uploads on endpoint forms (`FLOWFORM_UPLOADS_*`).
- Notifications: verified email recipients; Slack, Discord and Telegram channels per form; mail provider presets over SMTP (Resend, Postmark, SES); submitter Reply-To.
- Signed webhooks with retries; webhook subscriptions (REST hooks) via `/api/v1/webhooks`; every delivery attempt recorded.
- Scoped API tokens (`forms:read`, `forms:write`, `submissions:read`, `submissions:write`, `webhooks:manage`) with expiry, and an API Tokens page.
- The submissions list API (`GET /api/v1/forms/{uuid}/submissions`, cursor pagination) for polling and sample data.
- Multi-step forms with server-evaluated conditions, and guest submission routes.
- Field-level AES-256 encryption with a decryption audit log; GDPR export and erasure.
- An authenticated MCP server (`POST /api/v1/mcp`).

### Changed

- Metering and billing are off by default (`FLOWFORM_METERING_ENABLED`).
- Webhooks to private network addresses are blocked unless `FLOWFORM_WEBHOOKS_ALLOW_PRIVATE_TARGETS=true`.
- Global settings are admin-only; builder resources are scoped to their owner.

### Security

- Hardened guest submission access, legacy (ownerless) form access, redirect validation and webhook targets.

[0.2.0]: https://github.com/Flowformhq/flowform/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/Flowformhq/flowform/releases/tag/v0.1.0
