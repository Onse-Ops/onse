# onse-ops

Operations control panel for a holding group: legal entities, finance and crypto wallets, people and agreements, payroll, and P&L planning. See [`product/PRD.md`](product/PRD.md).

**Status:** Phase 0 (foundation) and Phase 1 (holding) done — authentication (local + Authentik SSO), RBAC scoped per entity, users/roles/SSO-mapping admin, audit log, en/uk; legal entities with full details, shareholdings and officers over time, ownership structure chart, entity groups, people directory, header entity switcher; Phase 2 (ledger) done — double-entry books per entity with a default chart of accounts, money accounts (bank, cash, crypto, personal), expense/income/transfer/intercompany/manual forms, drafts → posting → reversal, month close, attachments, multi-currency with daily ECB/NBU/CoinGecko rates, trial balance and account statements (CSV).

## Stack

Laravel 13 · PHP 8.5 · Inertia 3 · React 19 + TypeScript · Tailwind 4 / shadcn · PostgreSQL 17 · Redis · FrankenPHP · Sentry · S3-compatible storage

## Local development

```bash
composer setup                 # install, .env, key, migrate, npm install + build
php artisan db:seed            # system roles (+ owner from ADMIN_EMAIL)
composer dev                   # http://localhost:8000
```

Set `ADMIN_EMAIL` / `ADMIN_PASSWORD` in `.env` before seeding to get a first owner account; `SEED_DEMO_DATA=true` adds sample entities and one user per role.

Full container stack (mirrors production — app, queue, scheduler, Postgres, Redis):

```bash
docker compose up --build      # http://localhost:8180
```

## Authentication

| Setting                                                                                           | Effect                                                                         |
| ------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------ |
| `AUTH_LOCAL_ENABLED=true`                                                                         | Email + password, 2FA and passkeys                                             |
| `AUTHENTIK_ENABLED=true` + `AUTHENTIK_BASE_URL`, `AUTHENTIK_CLIENT_ID`, `AUTHENTIK_CLIENT_SECRET` | "Continue with Authentik" button                                               |
| `AUTH_LOCAL_ENABLED=false`                                                                        | SSO only (ignored while SSO is not configured, so you can't lock yourself out) |
| `AUTH_BREAK_GLASS_EMAILS=a@x.com,b@x.com`                                                         | These accounts can still use `/login?local=1`                                  |

### Setting up Authentik

1. In Authentik: **Applications → Create with provider → OAuth2/OpenID**. Client type _Confidential_, redirect URI `https://<your-app>/auth/authentik/callback`, scopes `openid`, `profile`, `email` (the default _profile_ mapping includes `groups`).
2. Copy the client ID/secret into `.env` and set `AUTHENTIK_BASE_URL` (e.g. `https://auth.example.com`, without `/application/...`).
3. Optional: `AUTHENTIK_LOGOUT_URL=https://auth.example.com/application/o/<slug>/end-session/` to sign out of Authentik too.
4. In the app: **Administration → SSO mappings** — map Authentik groups to roles, globally or for one entity. Roles are re-synced at every SSO sign-in; roles granted manually in the app are never touched by sync.

First SSO sign-in links to an existing user by email, or creates one with `AUTHENTIK_DEFAULT_ROLE` (default `employee`; owner is never auto-granted).

**Local Authentik for testing:** `docker compose --profile sso up` starts Authentik on http://localhost:9000 (bootstrap login: `ADMIN_EMAIL` / `AUTHENTIK_BOOTSTRAP_PASSWORD`). When the app runs in Docker, use `AUTHENTIK_BASE_URL=http://host.docker.internal:9000` so the browser and the container resolve the same host.

## Access control

Roles bundle permissions (`finance.post`, `people.manage`, …). A role is granted **for all entities** or **for one entity**. Owner = everything and can only be granted globally; the app refuses to remove the last active owner. Some permissions (`users.manage`, `audit.view`, `reports.consolidated`, `settings.manage`) only work on a global grant.

## Scheduled jobs

Run the scheduler (`php artisan schedule:work`, or the `scheduler` container): `fx:fetch` at 17:30 CET (exchange rates), `ledger:verify` at 03:00 (books integrity). Backfill rates with `php artisan fx:fetch --date=2026-01-31 --days=30`. Set `COINGECKO_API_KEY` (free demo key) for more crypto requests.

Also scheduled: `wallets:sync` (every few minutes), `payroll:draft` (20th of the month), `recurring:run` (06:30, drafts from recurring templates), `pnl:alerts` (08:00, budget overruns), `agreements:reminders` (09:00, signature reminders and expiring contracts). Mail is sent through the `queue` container.

## AI assistants (MCP)

The app is an MCP server at `/mcp`. Create a token in **Settings → API tokens** and configure your client with that URL and the header `Authorization: Bearer <token>`. Tools act as you, with your permissions: `balances`, `list-transactions`, `pnl-report`, `list-employees`, `payroll-status`, `pending-signatures`, `wallet-inbox`, and the write tools `record-expense`, `record-income`, `record-transfer`, `categorise-wallet-tx`, which create drafts unless called with `post: true`.

### Filling the system from documents

Give your assistant a spreadsheet, PDF, statement or contract and ask it to load it. The assistant reads the file itself; the server offers lookups to match names and bulk tools to write:

- **Lookups**: `reference-data` (currencies, P&L line codes, budget versions, allowed values), `list-entities`, `list-accounts`, `list-chart`, `find-counterparties`, `find-people`.
- **Company**: `create-entities`, `add-shareholdings` (no cycles, ≤ 100%), `add-officers`.
- **People**: `upsert-people` (matched by email), `add-engagements` (optionally with pay; creates missing people), `set-pay` (raises; `end_current` closes the old pay), `add-equity-grants`, `draft-agreements` (drafts only, never sent).
- **Money**: `upsert-counterparties` (matched by name), `create-money-accounts` (with opening balance), `record-transactions` (expenses, incomes, transfers), `record-journals` (manual journals), `import-bank-lines` (statement lines into the bank inbox, duplicates flagged), `set-exchange-rates`, `set-budget`, `attach-document` (keeps the source file with its transaction).

Bulk tools take `items` (up to 200; budgets 2000) and report each item as ok or with the reason it failed. `dry_run: true` checks everything and saves nothing; `atomic: true` saves all or none. Entries stay drafts unless `post: true`, and every item is checked with the same permissions and rules as the web app.

## Tests & checks

```bash
composer test        # pint, phpstan, phpunit
composer ci:check    # + frontend lint/format/types (what CI runs, on Postgres)
```

## Deployment

Build `docker build --target production .` and run the same image three times with `CONTAINER_MODE=app|queue|scheduler`. Required: `APP_KEY`, `APP_URL`, `DB_*`, `REDIS_*`; recommended: `DOCUMENTS_DISK=s3` + `AWS_*`, `SENTRY_LARAVEL_DSN` (and `VITE_SENTRY_DSN` as a build arg), `TRUSTED_PROXIES`, `MAIL_*`. The app container runs migrations and the idempotent seeders on start.
