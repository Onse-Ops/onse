# Contributing to Onse

Thanks for helping. Onse keeps the books of real companies, so we care most about correctness: money that adds up, permissions that hold, and history that can't be rewritten.

## Before you start

- **Bugs**: open an issue with steps to reproduce, what you expected and what happened. Leave out real company data.
- **Features**: open an issue first and describe the problem you want to solve. We can then agree on the approach before you write code.
- **Security issues**: don't open a public issue; see [SECURITY.md](SECURITY.md).

## Setting up

You need PHP 8.5, Composer, Node 24 and, for the database tests, Docker.

```bash
composer setup                 # install, .env, key, migrate, npm install + build
php artisan db:seed            # roles, plus an owner from ADMIN_EMAIL / ADMIN_PASSWORD
composer dev                   # http://localhost:8000
```

`SEED_DEMO_DATA=true` in `.env` adds sample entities and one user per role. `docker compose up --build` runs the full stack instead (http://localhost:8180).

## Checks

CI runs `composer ci:check` on PostgreSQL. Run it before you open a pull request:

```bash
composer ci:check              # lint, types, frontend unit tests, pint, phpstan, phpunit
npm run check:fix              # fix frontend lint and formatting
vendor/bin/pint                # fix PHP formatting
```

Tests use SQLite by default. Queries and constraints can behave differently on Postgres, so run tests that touch the database there too:

```bash
docker compose up -d postgres
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5446 DB_DATABASE=onse_ops_testing \
DB_USERNAME=onse_ops DB_PASSWORD=secret php artisan test
```

After changing routes, run `php artisan wayfinder:generate --with-form`. The generated files are not committed.

## Rules of the codebase

[CLAUDE.md](CLAUDE.md) describes the architecture in detail. The rules that matter most:

- **Ledger**: write only through `App\Ledger\Ledger` and the operations built on it. Posted entries are immutable; corrections are reversals.
- **Money**: never use floats. Use `App\Ledger\Money` (brick/math) and `numeric(38,18)` columns.
- **Permissions**: every endpoint checks its own permission (`$user->can('finance.post', $entity)`). Hiding something in navigation is not access control.
- **Domain services**: the web controllers, MCP tools and REST API share domain services. Don't write tables directly from a controller or tool.
- **Audit**: new models go into `App\Audit\AuditScope`. Never log encrypted or secret fields.
- **Translations**: no hard-coded user-visible strings. Wrap them in `t('…')` / `__('…')` and add the key to every `lang/*.json`. A test fails if one is missing.
- **Navigation**: add new screens as tabs of an existing section in `resources/js/lib/navigation.ts` before adding a sidebar entry.
- **UI**: use the shared pickers (`components/finance/pickers.tsx`, `ui/combobox`) and `ConfirmButton` for destructive actions. Never use the browser's `confirm()`.
- **Static analysis**: Pint and Larastan must pass. Don't add ignores or baselines.

## Pull requests

- Keep each pull request to one change, with tests: a feature test for behaviour, a unit test for pure logic.
- Describe what changed and why. For UI changes, add a screenshot.
- Database changes come as new migrations. Never edit a migration that has already shipped.
- Commit messages: a short summary line ("Invoicing: credit notes for part of an invoice"), then details if needed.

## Releases

Maintainers release from `main` with [semantic versions](https://semver.org): a new major version for changes self-hosters must act on, a new minor version for features, a new patch version for fixes. Pushing a tag (`git tag v1.2.0 && git push origin v1.2.0`) runs the `release` workflow. It publishes `ghcr.io/onse-ops/onse:1.2.0` (plus `1.2`, `1` and `latest`) for amd64 and arm64, creates the GitHub Release with notes from the merged pull requests, and lists the version in the MCP Registry. A tag such as `v1.3.0-rc.1` makes a pre-release: only its own image tag, not listed in the registry. PR titles become the release notes, so write them for users.

## License

Onse is licensed under the [AGPL-3.0-or-later](LICENSE). By submitting a contribution, you agree that it is licensed under the same terms.
