# Onse

[![M8ven Score](https://m8ven.ai/badge/mcp/onse-ops-onse-j373ge?v=79a68f010b7799d0d8e3c71db8ca60e5)](https://m8ven.ai/mcp/onse-ops-onse-j373ge?s=readme)

**Onse** is an open-source back office for holding groups: several legal entities, their books, crypto wallets, people and payroll, in one place.

- **Holding**: legal entities with their details, shareholdings and officers over time, an ownership structure chart, entity groups.
- **Finance**: double-entry books per entity with a chart of accounts; bank, cash, crypto and personal accounts; expenses, income, transfers, intercompany and manual journals; drafts, posting and reversals; month close; multi-currency with daily ECB, NBU and CoinGecko rates.
- **Crypto wallets**: wallet sync (Tron, EVM chains), an inbox to categorise transfers, rules that do it automatically.
- **Bank statements**: CSV import into an inbox, matching to transactions and invoices.
- **Invoicing**: sales invoices, credit notes and purchase bills with VAT/GST presets for the EU, the US and offshore jurisdictions; PDF and email; payments with FX differences; intercompany invoices that book both sides ([docs/invoicing.md](docs/invoicing.md)).
- **People**: a people directory, engagements and pay, agreements from templates with e-signatures, ID documents (encrypted), an employee portal.
- **Payroll**: monthly runs (draft → approved → paid) paid from bank accounts or crypto wallets.
- **Planning**: P&L by entity and consolidated, budgets, forecasts, budget alerts, equity and vesting.
- **Control**: roles per entity, SSO (Authentik), an append-only activity log, approval thresholds.
- **AI and integrations**: an MCP server so assistants (Claude and others) can read the books and load documents; a REST API for external services ([docs/api.md](docs/api.md)).
- **Languages**: English, Ukrainian, Russian, Portuguese.

## Stack

Laravel 13 · PHP 8.5 · Inertia 3 · React 19 + TypeScript · Tailwind 4 / shadcn · PostgreSQL 17 · Redis · FrankenPHP

## Self-hosting

Onse ships as one Docker image that runs three times: the web app, the queue worker and the scheduler. You need Docker, a domain, and an SMTP account for mail.

### Quick try (local)

```bash
git clone https://github.com/Onse-Ops/onse.git && cd onse
docker compose up --build          # http://localhost:8180
```

This starts the app, queue, scheduler, Postgres and Redis with demo data. Sign in as `admin@example.com` / `password`, or set `ADMIN_EMAIL` and `ADMIN_PASSWORD` before the first start. `docker compose --profile sso up` adds a local Authentik on :9000.

### Production

Use [`docker-compose.coolify.yml`](docker-compose.coolify.yml), or run the released image `ghcr.io/onse-ops/onse` (linux/amd64 and arm64) three times with `CONTAINER_MODE=app`, `queue` and `scheduler`, or once with `CONTAINER_MODE=all`, which runs all three in one container (enough for a small team). Pin a version (`ghcr.io/onse-ops/onse:1.2.0`, or `:1.2` for patch updates); see [Releases](https://github.com/Onse-Ops/onse/releases) for what changed. To use the image in the Coolify file, replace its `build:` block with `image: ghcr.io/onse-ops/onse:<version>`. You can also build it yourself: `docker build --target production .`.

- **Coolify**: New resource → your fork of this repo → build pack _Docker Compose_ → `docker-compose.coolify.yml`. Give the `app` service your domain and fill the variables Coolify lists. Database and Redis passwords are generated for you. Only `APP_URL`, `APP_KEY` and `ADMIN_EMAIL` are required; set `ADMIN_PASSWORD` for the owner's first sign-in. Authentik SSO is optional: fill `AUTHENTIK_BASE_URL`, `AUTHENTIK_CLIENT_ID` and `AUTHENTIK_CLIENT_SECRET`, and set `AUTH_LOCAL_ENABLED=false` to make it the only way in.
- **Required**: `APP_KEY` (`php artisan key:generate --show`), `APP_URL`, `ADMIN_EMAIL`, `DB_*`, `REDIS_*`.
- **Edition**: `ONSE_EDITION` says what the instance is installed as: its chart of accounts, P&L lines, roles and default modules. `business` is the default; `household` is Onse Home, for a family ([docs/household.md](docs/household.md)). Choose it before the first start: it is stored in the database, and a later start with another value stops with a message instead of mixing two setups.
- **Recommended**: `MAIL_*`, `TRUSTED_PROXIES` behind a proxy, `DOCUMENTS_DISK=s3` + `AWS_*` for files, `SENTRY_LARAVEL_DSN`, and free API keys for `TRONGRID_API_KEY`, `ETHERSCAN_API_KEY`, `COINGECKO_API_KEY`.
- **Documents on S3**: agreements, receipts, ID scans, company records and logos go to the `storage` volume unless `DOCUMENTS_DISK=s3`. Set `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION` and `AWS_BUCKET`; for S3-compatible stores (Cloudflare R2, MinIO, Hetzner, Backblaze) also `AWS_ENDPOINT` and usually `AWS_USE_PATH_STYLE_ENDPOINT=true`. `AWS_ROOT` puts the files under a prefix so several instances can share a bucket. Keep the bucket private: files are served only through the app, which checks who may see them, and ID scans and company records are encrypted with `APP_KEY` before upload. The credentials need `s3:ListBucket`, `s3:GetObject`, `s3:PutObject` and `s3:DeleteObject`. To move an instance that already has files: `php artisan documents:copy s3` (add `--dry-run` to preview), set `DOCUMENTS_DISK=s3`, restart, and run the command once more to pick up uploads made meanwhile. The old files stay until you delete them. `/health` reports the documents disk as the `storage` check. Locally, `docker compose --profile s3 up` with `DOCUMENTS_DISK=s3` in `.env` uses a MinIO (console on :9101, `onse` / `onse-secret`).
- **Backups**: back up the Postgres database and the `storage` volume (or your S3 bucket). Keep `APP_KEY` safe. ID documents and some personal fields are encrypted with it and can't be read without it.
- **Monitoring**: `GET /health` returns 200 `{"status":"ok"}` or 503 when the database, cache, scheduler (a heartbeat every minute), queue or documents disk fails. Set `HEALTH_TOKEN` and send it as `Authorization: Bearer …` to also get the version and each check.
- **Updates**: change the image tag (or pull the new code) and redeploy; migrations run on start. `php artisan about` shows the version an instance runs.

Never set `SEED_DEMO_DATA=true` in production.

### Onse Home, for a family

[`docker-compose.household.yml`](docker-compose.household.yml) installs Onse for a household: family categories and wording, accounts, budgets, regular payments and net worth, with a nightly backup built in. The guide is [docs/household.md](docs/household.md).

### Public demo

[`docker-compose.demo.yml`](docker-compose.demo.yml) runs a public "try it" instance: demo data, one-click sign-in for every role, a nightly reset, and password, token and upload changes blocked. See [docs/demo.md](docs/demo.md).

## Authentication

| Setting                                                                                           | Effect                                                                         |
| ------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------ |
| `AUTH_LOCAL_ENABLED=true`                                                                         | Email + password, 2FA and passkeys                                             |
| `AUTHENTIK_ENABLED=true` + `AUTHENTIK_BASE_URL`, `AUTHENTIK_CLIENT_ID`, `AUTHENTIK_CLIENT_SECRET` | "Continue with Authentik" button                                               |
| `AUTH_LOCAL_ENABLED=false`                                                                        | SSO only (ignored while SSO is not configured, so you can't lock yourself out) |
| `AUTH_BREAK_GLASS_EMAILS=a@x.com,b@x.com`                                                         | These accounts can still use `/login?local=1`                                  |

### Setting up Authentik

1. In Authentik: **Applications → Create with provider → OAuth2/OpenID**. Client type _Confidential_, authorization flow _default-provider-authorization-implicit-consent_, strict redirect URI `https://<your-app>/auth/authentik/callback`, subject mode _Based on the User's hashed ID_. Bind a group to the application (e.g. `onse-users`) so only its members can sign in.
2. **Mark emails as verified.** Authentik sends `email_verified: false` by default, and the app only links an SSO sign-in to an existing account (the `ADMIN_EMAIL` owner, or users you added under Users) when the email is verified. Without this step those people get "email not verified".
    - **Customization → Property Mappings → Create → Scope Mapping**: name `email (verified)`, scope name `email`, expression:
        ```python
        return {"email": request.user.email, "email_verified": True}
        ```
    - On the provider, **Advanced protocol settings → Scopes**: remove _authentik default OAuth Mapping: OpenID 'email'_, add `email (verified)`, keep `openid` and `profile` (it includes `groups`). Leaving both email mappings selected doesn't work.
    - Make sure users can't change their own email in Authentik (the user settings flow), otherwise someone could set a colleague's email and take over their account. If your Authentik lets users choose their email, skip this step and let people sign in first, then grant roles.
3. Copy the client ID/secret into `.env` and set `AUTHENTIK_BASE_URL` (e.g. `https://auth.example.com`, without `/application/...`).
4. Optional: `AUTHENTIK_LOGOUT_URL=https://auth.example.com/application/o/<slug>/end-session/` to sign out of Authentik too.
5. In the app: **Administration → SSO mappings** — map Authentik groups to roles, globally or for one entity. Roles are re-synced at every SSO sign-in; roles granted manually in the app are never touched by sync.

First SSO sign-in links to an existing user by email (verified only), or creates one with `AUTHENTIK_DEFAULT_ROLE` (default `employee`, none in Onse Home; owner is never auto-granted). Someone who saw "email not verified" should sign out of Authentik and try again after step 2.

**Local Authentik for testing:** `docker compose --profile sso up` starts Authentik on http://localhost:9000 (bootstrap login: `ADMIN_EMAIL` / `AUTHENTIK_BOOTSTRAP_PASSWORD`). When the app runs in Docker, use `AUTHENTIK_BASE_URL=http://host.docker.internal:9000` so the browser and the container resolve the same host.

## Access control

Roles bundle permissions (`finance.post`, `people.manage`, …). A role is granted **for all entities** or **for one entity**. Owner = everything and can only be granted globally; the app refuses to remove the last active owner. Some permissions (`users.manage`, `audit.view`, `reports.consolidated`, `settings.manage`) only work on a global grant.

## Scheduled jobs

Run the scheduler (`php artisan schedule:work`, or the `scheduler` container): `fx:fetch` at 17:30 CET (exchange rates), `ledger:verify` at 03:00 (books integrity). Backfill rates with `php artisan fx:fetch --date=2026-01-31 --days=30`. Set `COINGECKO_API_KEY` (free demo key) for more crypto requests.

Also scheduled: `wallets:sync` (every few minutes), `payroll:draft` (20th of the month), `commitments:run` (06:30, moves commitments on to their next date and drafts those set to), `pnl:alerts` (08:00, budget overruns), `payments:alerts` (08:15, payments that may be blocked, the daily payments digest, expiring cards, renewals), `agreements:reminders` (09:00, signature reminders and expiring contracts). Mail is sent through the `queue` container.

## AI assistants (MCP)

The app is an MCP server at `/mcp`. Create a token in **Settings → AI assistant (MCP)** and configure your client with that URL and the header `Authorization: Bearer <token>`. Tools act as you, with your permissions: `balances`, `list-transactions`, `pnl-report`, `list-employees`, `payroll-status`, `pending-signatures`, `wallet-inbox`, and the write tools `record-expense`, `record-income`, `record-transfer`, `categorise-wallet-tx`, which create drafts unless called with `post: true`.

It is listed in the [MCP Registry](https://registry.modelcontextprotocol.io) as `io.github.Onse-Ops/onse` (`server.json`; each release publishes its version).

### Filling the system from documents

Give your assistant a spreadsheet, PDF, statement or contract and ask it to load it. The assistant reads the file itself; the server offers lookups to match names and bulk tools to write:

- **Lookups**: `reference-data` (currencies, P&L line codes, budget versions, allowed values), `list-entities`, `list-accounts`, `list-chart`, `find-counterparties`, `find-people`.
- **Company**: `create-entities`, `add-shareholdings` (no cycles, ≤ 100%), `add-officers`.
- **People**: `upsert-people` (matched by email), `add-engagements` (optionally with pay; creates missing people), `set-pay` (raises; `end_current` closes the old pay), `add-equity-grants`, `draft-agreements` (drafts only, never sent).
- **Money**: `upsert-counterparties` (matched by name), `create-money-accounts` (with opening balance), `record-transactions` (expenses, incomes, transfers), `record-journals` (manual journals), `import-bank-lines` (statement lines into the bank inbox, duplicates flagged), `set-exchange-rates`, `set-budget`, `attach-document` (keeps the source file with its transaction).

Bulk tools take `items` (up to 200; budgets 2000) and report each item as ok or with the reason it failed. `dry_run: true` checks everything and saves nothing; `atomic: true` saves all or none. Entries stay drafts unless `post: true`, and every item is checked with the same permissions and rules as the web app.

## Development

```bash
composer setup                 # install, .env, key, migrate, npm install + build
php artisan db:seed            # system roles (+ owner from ADMIN_EMAIL)
composer dev                   # http://localhost:8000
```

```bash
composer test        # pint, phpstan, phpunit
composer ci:check    # + frontend lint, types and unit tests (what CI runs, on Postgres)
```

See [CONTRIBUTING.md](CONTRIBUTING.md) for conventions and [CLAUDE.md](CLAUDE.md) for an architecture overview.

## Security

Please report vulnerabilities privately; see [SECURITY.md](SECURITY.md).

## License

Onse is free software under the [GNU Affero General Public License v3.0 or later](LICENSE). You may use, change and self-host it. If you run a modified version as a service for others, you must offer them its source code.
