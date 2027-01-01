# Modules and editions: spec (step 1)

Status: agreed 2027-01-01. Delivered as the pull requests in §7.

## 1. Why

Two directions need the same foundation:

- **Cloud for SMBs and startups.** A small company starts with the books and turns on payroll, equity or compliance when it needs them. New modules, first of all **Treasury** (wallets you can pay from), plug into the same system.
- **Household edition.** A free, self-hosted version for family finances: same ledger, most business modules off, its own categories and screens. It runs as its own instance, never inside a company's.

Step 1 builds only the foundation. **After upgrading, an existing instance looks and behaves exactly as before**, apart from one new screen: Settings → Modules.

### Goals

1. An owner can turn a module off and on without losing data.
2. A module that is off is off everywhere: web, MCP, API, scheduled jobs, emails, navigation.
3. Turning a module off never loosens a protection.
4. Adding a module means registering it in one place, with tests that fail if something is forgotten.
5. Everything that differs by edition is read from one place.

### Not in step 1

- The household edition itself (step 2), and Treasury (separate spec).
- Third-party plugins. Modules are built in, reviewed and released with the core.
- Modules per company. A module is on or off for the whole instance; who uses it in which company is already decided by roles.
- Paid gating. Every module stays in the open-source core. Cloud plans are not decided here.
- Moving code into `modules/*` packages. Folders stay as they are.

## 2. Modules

### Always on (core)

Sign-in, users, roles, SSO, activity log, settings, document types, integrations, MCP; companies with their documents, notes and fields; the ledger, money accounts, transactions, drafts, income and spending categories and exchange rates; bank inbox; counterparties; P&L, financial reports and forecast; the **people directory** (`/persons`) and the personal portal (`/me`).

The people directory is core because officers, shareholders, personal accounts, agreements and equity all point to a person. So `people.view` and `people.manage` are core permissions.

### Switchable

| Key           | Name                              | Needs        | Permissions it owns                              | Web routes                                                                                                                   |
| ------------- | --------------------------------- | ------------ | ------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------- |
| `accounting`  | Accounting tools                  | –            | `finance.journal_manual`, `finance.period_close` | `/finance/chart`, `/finance/rules`, `/finance/periods`, `/finance/reports/trial-balance`, `/pnl/structure` (added in step 2) |
| `structure`   | Ownership and officers            | –            | – (uses `entities.*`)                            | `/structure`, `/entity-groups`, officer and ownership routes under `/entities/{entity}`                                      |
| `employment`  | Employment, pay and time off      | –            | `compensation.*`                                 | `/engagements`, `/compensations`, `/calendar`, `/time-off`, people policy, "pays with", `/me/payout`                         |
| `payroll`     | Payroll                           | `employment` | `payroll.*`                                      | `/payroll`                                                                                                                   |
| `agreements`  | Agreements and e-signature        | –            | `agreements.*`                                   | `/people/agreements`, `/people/agreement-templates`, `/me/sign`, `/sign`                                                     |
| `compliance`  | Compliance (KYC)                  | `structure`  | `compliance.*`                                   | compliance routes under `/entities/{entity}`, `/settings/compliance`                                                         |
| `equity`      | Equity                            | –            | `equity.*`                                       | `/equity`                                                                                                                    |
| `budgets`     | Budgets                           | –            | `budget.*`                                       | `/budgets`                                                                                                                   |
| `commitments` | Commitments and payments calendar | –            | – (uses `finance.*`)                             | `/finance/commitments`, `/finance/payments`, `/finance/cards`, `/finance/recurring`                                          |
| `invoicing`   | Invoices and bills                | –            | – (uses `finance.*`)                             | `/finance/invoices`, `/finance/bills`                                                                                        |
| `crypto`      | Crypto wallets                    | –            | `wallets.*`                                      | `/finance/wallets`                                                                                                           |

`agreements` works without `structure`: company signers are then only the users with `agreements.sign_as_company`, not officers.

Who sees a person depends on their connections to a company (engagement, officer role, shareholding; `PeopleAccess`). Existing connections keep counting while their module is off, otherwise people would vanish from the directory. With both `employment` and `structure` off, new people have no connection, so only someone with `people.view` for all companies sees them.

Person ID documents (`/person-documents`, profile wizard) stay in core: they are used by the profile, agreements and compliance, and `ComplianceAccess` already decides who sees them.

Later: `treasury` (needs `crypto`, off by default).

## 3. Design

### 3.1 Registry

`App\Modules\Module` is a string enum with the keys above. Like `Permission`, it is code-defined, so every check can be found with a search. Each case answers:

```php
label(): string            // translated
description(): string      // translated, one sentence
requires(): array          // list<Module>
permissions(): array       // list<Permission> it owns
```

`Permission::module(): ?Module` is the reverse lookup; null means core. A permission belongs to at most one module.

`App\Modules\Modules` is the only class that answers "is it on?":

```php
Modules::on(Module $m): bool
Modules::enabled(): array                      // list<Module>
Modules::blockers(Module $m): array            // why it can't be turned off now
Modules::set(Module $m, bool $on, User $actor) // the only writer
```

It is a scoped container binding, so the state is read once per request or queued job and a long-running worker never keeps an old answer.

### 3.2 State

One `settings` row, `modules`, holds **only explicit choices**: `{"payroll": false}`. A module that isn't listed takes the edition's default. This gives us:

- no data migration: existing instances have no row, so everything stays on;
- a future module such as Treasury can ship **off** and doesn't appear in anyone's instance after an upgrade;
- unknown keys (after a downgrade) are ignored.

`Modules::set` runs in a transaction with a lock on the settings row and checks:

- turning on: everything in `requires()` is on, otherwise refuse and name what is missing;
- turning off: nothing that needs it is on, and there are no blockers (§4);
- the change is written to the activity log (area `admin`).

**Only an owner** can change modules. It changes what every role can do, and later it will control a module that can propose payments. The routes join `DemoGuard::BLOCKED`.

### 3.3 Where "off" is enforced

Hiding a menu entry is not enough. There are six layers, and each has a test.

**1. Permissions.** `UserAccess` ignores permissions whose module is off. This covers most of the app at once, because controllers, MCP tools, entity scopes and navigation flags all ask it.

- The check must come **before the owner shortcut**. Today both `Gate::before` and `UserAccess::can()` return true for an owner without looking at the permission, so an owner would walk straight into a disabled module.
- It also applies to integration service users and to the rights a company director gets from the officer record (`DIRECTOR_PERMISSIONS`). Directors get `entities.view` only for the sake of compliance, so with `compliance` off they get none of these rights.
- Setting up an integration requires holding every permission it hands out. Appointing a director who has a login works the same way, because the record gives compliance rights. Both checks use `UserAccess::granted()`, which ignores module state: otherwise nobody could hand out "Read" while crypto is off, or someone could hand out wallet access they don't have, which would start working once crypto is turned on.
- Role grants stay in the database. `Role::syncPermissions` replaces the whole set, so saving a role while a module is off would silently erase its grants. The role form hides those permissions, and saving keeps the stored ones.

**2. Routes.** A `module:{key}` middleware answers **404** when the module is off. It is required for modules without permissions of their own (`structure`, `commitments`, `invoicing`) and applied to all of them. It runs before authorisation, so the answer is the same for everyone.

**3. Navigation and pages.** A shared prop `modules` (key → bool) feeds `buildNavigation`. Shared pages leave out the parts of a disabled module (§3.4). An empty section disappears, as it does today.

**4. Scheduled jobs and commands.** A module's command extends `ModuleCommand`, which checks the module before it runs and exits with a message. The check is there and not in `routes/console.php`, so there is one answer whether the scheduler or a person starts it, and a switch works without restarting the scheduler. `SyncWalletJob` checks again when it starts, since it may have been queued earlier.

| Command                                                  | Module                              |
| -------------------------------------------------------- | ----------------------------------- |
| `payroll:draft`                                          | `payroll`                           |
| `pnl:alerts`                                             | `budgets`                           |
| `commitments:run`, `payments:alerts`                     | `commitments` (see §3.4 for alerts) |
| `compliance:reminders`                                   | `compliance`                        |
| `agreements:reminders`, `counterparties:file-agreements` | `agreements`                        |
| `wallets:sync`                                           | `crypto`                            |

Always running: `fx:fetch`, `ledger:verify`, document reminders for companies and counterparties, the health heartbeat, and `compliance:sweep-exports`, which deletes leftover files and must not stop.

**5. MCP.** `laravel/mcp` skips a tool whose `shouldRegister()` returns false. `OnseTool` implements it from a `modules()` method (default: none), so the assistant never sees a tool it can't use.

| Tool                                                    | Module       |
| ------------------------------------------------------- | ------------ |
| `PayrollStatusTool`                                     | `payroll`    |
| `AddEngagementsTool`, `SetPayTool`, `ListEmployeesTool` | `employment` |
| `DraftAgreementsTool`, `PendingSignaturesTool`          | `agreements` |
| `AddShareholdingsTool`, `AddOfficersTool`               | `structure`  |
| `AddEquityGrantsTool`                                   | `equity`     |
| `SetBudgetTool`                                         | `budgets`    |
| `WalletInboxTool`, `CategoriseWalletTxTool`             | `crypto`     |

`EndRecordsTool` covers engagements, pay, shareholdings and officers, so it checks the module per item. `ReferenceDataTool` leaves out the lists of disabled modules.

**6. REST API.** Every `/api/v1` endpoint today is core. Nothing changes except that permissions of disabled modules drop out through layer 1.

### 3.4 Where modules touch each other

These places call another module directly and need an explicit check:

| Place                                                                                    | When the other module is off                                                                                                                                      |
| ---------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `PaymentMatcher` calls in `BankInbox`, `SyncWallet`, `Invoices`, `EntryChanges`          | `commitments` off: the matcher returns at once. Checked inside `PaymentMatcher`, not at each call.                                                                |
| `PaymentAlerts` and the payments calendar                                                | `invoicing` off: no invoice rows                                                                                                                                  |
| `Forecast`                                                                               | leaves out commitments or payroll                                                                                                                                 |
| `InboxPayment` in the bank and wallet inboxes, payments calendar                         | `commitments` off: no hint. `invoicing` off: a bill that a line or payment belongs to is still named, without a link, since booking it again would count it twice |
| Invoices                                                                                 | `crypto` off: drafts show and are issued without wallets; issued documents stay as they were sent                                                                 |
| Payroll run                                                                              | `crypto` off: pay in crypto says wallets are off, and no wallet is suggested                                                                                      |
| Adding a person                                                                          | `employment` off: only holding-wide HR can, since anyone else's new person must start with an engagement                                                          |
| Saving a company                                                                         | `structure` off: its groups stay as they are                                                                                                                      |
| `DeleteEntity`                                                                           | the refusal names the part that is off when only its records block it                                                                                             |
| `Budgets` helper that fills in pay                                                       | `employment` off: not offered                                                                                                                                     |
| Dashboard tasks                                                                          | already permission-based, covered by layer 1                                                                                                                      |
| `HandleInertiaRequests` (`inboxCounts`, `timeOffCount`, `calendar` and `payments` flags) | not computed; zero / false                                                                                                                                        |
| Company page                                                                             | no ownership, officers, people policy, "pays with" or compliance parts                                                                                            |
| Counterparty page                                                                        | no Invoices, Services or agreement parts; files stay                                                                                                              |
| Person page and portal                                                                   | no engagements, pay, payslips, agreements, equity or compliance parts                                                                                             |
| Payout details in the profile wizard                                                     | `employment` off: step hidden. `crypto` off: bank details only, and the wallets ticked for payroll stay ticked                                                    |
| `Signing` filing a signed contract with the counterparty                                 | both sides are in `agreements` or core: no change                                                                                                                 |
| Ledger entry pages                                                                       | entry stays visible; the link to its invoice, payroll run or wallet transfer is left out                                                                          |

Rule for new code: **the module being called decides whether it runs**, so callers don't collect conditions. Pages are the exception: they leave the part out.

### 3.5 What stays on, always

Off means "not shown and not running". It never means "no longer protected":

- Posted entries, balances and reports don't change. An invoice booked last year stays in the P&L with invoicing off.
- `TransactionController` keeps refusing changes to entries that come from payroll or invoices, also while that module is off.
- Ledger guards, locked months and the approval limit apply as before.
- `ComplianceAccess` and the payout seal keep deciding on person documents and payout details.
- Activity log lines stay. Owners and auditors still see all of them.
- `DeleteEntity` keeps counting a disabled module's records as blockers, and the refusal names the module, because the user can't see those records.

### 3.6 Editions

`App\Modules\Edition` is an enum with one case for now, `Business`. It is the seam step 2 uses:

```php
Edition::current(): self        // ONSE_EDITION, default business
defaultModules(): array         // on unless the owner chose otherwise
chartTemplate(): array          // config/chart_of_accounts.php for business
pnlTemplate(): array            // config/pnl.php for business
systemRoles(): array            // seeded by RoleSeeder
```

Changes in step 1:

- `ChartOfAccounts::ensureFor` reads the chart through `Edition`.
- The default P&L lines are inserted by migration `2026_12_03_100000_create_pnl_tables`, which runs before any seeder. It reads them through `Edition` too. For business the result is identical, and instances that already ran it aren't affected.
- A migration records the edition in settings: `business` for a database that existed before, `ONSE_EDITION` for a new one. The seeder, which runs on every deploy, compares the two first: if `ONSE_EDITION` differs from the recorded one, startup stops with a clear message. Changing edition on a live database would mix two charts of accounts, so it isn't supported.
- A test checks that every edition's chart has all the system accounts the engine looks up (`fx_gain_loss`, `opening_balance`, `network_fees`…).

Only these methods may depend on the edition. There are no `if (household)` checks in controllers or pages; if step 2 needs a different behaviour, it becomes a module or a template.

## 4. Turning a module off

Unfinished work blocks it. The screen lists what is open, with links:

| Module                           | Can't be turned off while…                                             | Warning only                                                                                         |
| -------------------------------- | ---------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------- |
| `payroll`                        | a run is submitted, or approved and not fully paid                     | drafts are kept                                                                                      |
| `invoicing`                      | an issued invoice or bill is unpaid                                    | drafts are kept                                                                                      |
| `agreements`                     | an agreement is waiting for signatures (its link would stop working)   | expiry reminders stop                                                                                |
| `employment`                     | a time-off request is waiting, or new payout details wait for approval | –                                                                                                    |
| `crypto`                         | –                                                                      | transfers in the inbox stay unbooked; syncing stops, so balances go out of date                      |
| `commitments`                    | –                                                                      | reminders about payments and expiring cards stop                                                     |
| `compliance`                     | –                                                                      | reminders about expiring documents stop; directors without another role lose access to their company |
| `structure`, `equity`, `budgets` | –                                                                      | –                                                                                                    |

Plus the dependency rule from §3.2.

The check runs when the switch is saved. Someone who submits a payroll, issues an invoice or sends an agreement in that same moment can still finish it afterwards. Nobody gains access and nothing is lost: the record is there when the module is on again. Locking every such step for it isn't worth it.

### Turning it on again

Everything is back as it was, including role permissions. Three jobs need care so they don't flood people:

- **Commitments.** `commitments:run` catches up with up to 12 drafts per commitment. After a break that would create months of drafts nobody asked for. Turning the module on first moves every commitment to its next date from today, without drafting, and lays out the calendar from there.
- **Payment alerts.** Payments whose last day passed during the break are not emailed as urgent. One that can still be paid in time is.
- **Wallets.** Sync continues from where it stopped and brings in every missed transfer. That is wanted: the books need them.

## 5. Screen: Settings → Modules

- In the `company` group of Settings; owners only.
- One row per module: name, one sentence, a switch, and "Needs Payroll…"-style text where it applies.
- Turning off opens the in-app dialog with what stops and what is kept. If something blocks it, the dialog lists that instead.
- Turning on a module whose requirements are off offers to turn them on together.
- The text states plainly: "Turning a module off hides it for everyone. Nothing is deleted."
- All text in en, uk, ru and pt.

## 6. Tests

**Coverage tests**, which make forgetting impossible:

- Every named route has a `module:` middleware or is on an explicit core list.
- Every MCP tool declares its modules or is on a core list.
- Every scheduled command is mapped to a module or is on a core list.
- Every permission's module lists it back; `requires()` has no cycles.

**Behaviour tests**

- `PageSmokeTest` runs again with each switchable module off (together with those that need it), and once with all of them off: no 500s, for every demo role.
- With a module off, an owner gets 404 on its routes, and `can()` is false for its permissions.
- Saving a role while a module is off keeps the hidden grants.
- Each blocker blocks; dependencies hold in both directions; two simultaneous switches can't leave a module on without what it needs.
- Turning commitments off and on after three months creates no drafts.
- Payroll and invoice entries still can't be edited while their module is off.
- Ledger reports show the same figures before and after turning modules off (the P&L loses its budget columns with `budgets`).

All of it on Postgres as well as SQLite.

## 7. Delivery

Five pull requests. Until the fifth, everything is on and nothing can be switched, so no release contains a half-disabled module.

1. **Registry and permissions.** `Module`, `Modules`, `Permission::module()`, the filter in `UserAccess` and `Gate::before`, role grants kept on save.
2. **Routes and navigation.** Middleware, shared prop, `buildNavigation`, route coverage test.
3. **Background and cross-module.** Schedule, commands, MCP, everything in §3.4.
4. **Edition.** `Edition`, templates, recorded edition and startup check.
5. **Settings → Modules.** Screen, a note on the role form naming the modules that are off and whose permissions the role still holds, blockers, turning on again, smoke test per module. Independent access review before merge.

Each updates `CLAUDE.md` where it changes a convention. The fourth documents `ONSE_EDITION` in the README.

## 8. What comes next

- **Step 2, household edition.** Needs its own chart, P&L lines, roles and home screen. Spec: `product/household.md`.
- **Treasury.** TRON is widely used for USDT payouts and Safe works on EVM networks only, so the current plan is **Turnkey first, then Safe**. To confirm in the Treasury spec: Turnkey's TRON support, policy engine and pricing. This replaces the PRD non-goal "Moving funds"; the new rule is that Onse proposes and tracks payments, and never holds keys.

## 9. Decisions (2027-01-01)

1. **Only an owner switches modules.** `settings.manage` is not enough.
2. **Open invoices block turning off invoicing**, otherwise receivables remain that nobody can mark as paid.
3. **New business instances start with everything on.** A short "What do you need?" step at setup, for SMBs in the cloud, can follow later.
4. **The people directory is core**; only employment, pay and time off can be turned off.
