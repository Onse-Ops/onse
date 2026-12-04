# onse-ops — Product Requirements Document

**Status:** v1.4 · 2026-11-27 · Phases 0–7 implemented (v1 scope)
**Owner:** Onse maintainers
**Type:** Internal, self-hosted operations control panel for a single holding group

---

## 1. Purpose

One place to see and control a holding group across multiple legal entities:

- **Where the money is.** Bank, cash, and crypto wallets across all entities, in one reporting currency.
- **Where it went.** Every operational income, expense, and transfer, kept as auditable double-entry books.
- **Who works for us, and on what terms.** Contracts, salaries, equity, and signed documents.
- **How we're doing against plan.** Monthly P&L budget vs actual, per entity and consolidated.

Operators get a simple UI. Underneath, the books are accountant-grade.

### Non-goals (v1)

- Multi-tenant SaaS. One installation serves one holding.
- Statutory or tax accounting and filings, VAT returns, and country payroll tax engines. Taxes are entered as manual lines.
- Moving funds. Crypto wallets are tracked read-only: no private keys, no sending.
- Bank API feeds. v1 supports CSV import only. Open-banking connectors may come later.
- Qualified e-signatures (QES/KEP). v1 provides only an eIDAS _simple_ electronic signature.

---

## 2. Users & roles

| Persona              | Typical role | Needs                                                                                           |
| -------------------- | ------------ | ----------------------------------------------------------------------------------------------- |
| Owner / CEO          | `owner`      | Sees everything, approves payroll, sets budgets, gets the consolidated view                     |
| Finance              | `finance`    | Logs transactions, reconciles wallets, closes periods, runs payroll payments                    |
| HR / People          | `hr`         | Manages employees, contracts, and signing. Salary visibility only with an explicit permission   |
| Entity manager       | `manager`    | Read and limited write access in their own entity: their budget lines and the expenses they log |
| Accountant / Auditor | `auditor`    | Read-only access to the GL, journals, attachments, and audit log                                |
| Employee             | `employee`   | Self-service portal: profile, documents to sign, own payments, own equity                       |

Roles are configurable. These are the seeded defaults.

---

## 3. Tech stack

The stack follows `cleaningpoint`'s frontend and `larunda`'s backend versions.

| Layer              | Choice                                                                                                        |
| ------------------ | ------------------------------------------------------------------------------------------------------------- |
| Runtime            | PHP 8.5, Laravel 13                                                                                           |
| Frontend           | Inertia 2 + React 19 + TypeScript, Tailwind 4, shadcn/Radix, lucide icons, Vite                               |
| Routing helpers    | Wayfinder (ships with the current Laravel React starter kit; replaces Ziggy)                                  |
| DB / cache / queue | PostgreSQL 17, Redis (predis), Laravel queues + scheduler                                                     |
| Storage            | S3-compatible (flysystem-aws-s3-v3), with private buckets for documents                                       |
| Auth               | Session auth with email/password fallback. Authentik OIDC via Socialite (`socialiteproviders/authentik`)      |
| RBAC               | Own small RBAC layer (see §9.1): code-defined permission enum, DB roles, assignments global or per entity     |
| Money math         | `brick/money` + `brick/math`. Never floats                                                                    |
| Audit              | `spatie/laravel-activitylog`, plus the immutable ledger itself                                                |
| PDFs               | Document generation with `spatie/laravel-pdf` (or dompdf). Signature stamping with `setasign/fpdi`            |
| Spreadsheets       | `phpoffice/phpspreadsheet` for CSV/XLSX import and export                                                     |
| Observability      | Sentry (Laravel + React)                                                                                      |
| AI / ops           | `laravel/mcp` server exposing read/write tools (see §11)                                                      |
| i18n               | en, uk                                                                                                        |
| Dev tooling        | Boost, Pint, PHPUnit 12, Vitest, ESLint, Prettier, Pail                                                       |
| Deploy             | One Docker image with `CONTAINER_MODE` = app / queue / scheduler / ssr (same pattern as cleaningpoint), Caddy |

---

## 4. Module: Holding structure

### 4.1 Legal entities

- Fields: name, legal name, short code, jurisdiction (country), legal form, registration number, tax ID, VAT ID, address, incorporation date, **functional currency**, fiscal year start month, status (active / dormant / liquidated), logo.
- **Ownership graph.** Shareholders of each entity are other entities or persons, with ownership % and effective dates. The UI renders this as an org chart (tree/graph).
- Every finance, wallet, employee-engagement, contract, and budget record belongs to exactly one entity.
- Entity directors and signatories are persons, recorded with a role and dates. A signatory signs documents on the company side.

### 4.1a Implementation notes (Phase 1)

- Shareholdings are effective-dated; on any day an entity's shares total at most 100%, and entity-to-entity ownership can never be circular. Ending a holding means setting an end date, so history is kept.
- Persons (§7.1) start in Phase 1 as the shareholder/officer directory: contact details plus encrypted date of birth, tax ID and address. Directory access is holding-wide (`people.view` / `people.manage` granted for all entities); per-entity people access arrives with engagements in Phase 4.
- The header **entity switcher** ("All entities" or one entity) is a viewing filter remembered per session; it never grants access.

### 4.2 Entity groups (optional)

- Tags or groups such as "EU ops" or "Crypto" for filtering and partial consolidations.

---

## 5. Module: Finance (double-entry core, operational UI)

### 5.1 Principles

1. **The double-entry journal is the single source of truth.** Every financial event is a balanced `journal_entry` (Σ debit = Σ credit in the entity's functional currency).
2. **Posted entries are immutable.** Corrections are made by reversal plus a new entry. Drafts can be edited.
3. **Period close.** Finance can lock a month per entity. Posting into a locked period is blocked, and reopening requires the owner and is audit-logged.
4. **Operators never see debits or credits unless they want to.** Every operational form maps deterministically to journal lines. A "Show journal" toggle reveals them.

### 5.1a Implementation notes (Phase 2)

- Functional amounts are rounded to the currency's precision per line; a transfer's or manual journal's functional difference is booked to _FX gains and losses_ (manual journals only up to one minor unit per line — anything larger is refused).
- Intercompany transfers are booked as receivable/payable ("Due from/Due to …") pairs; the PRD's _recharge_ variant (expense lands in B) is left for later.
- Approvals, recurring templates and CSV bank import move to Phase 7 as planned; balance sheet and cash-flow views come with the P&L work (Phase 6).
- Exchange rates are stored as the EUR value of one unit (ECB pivot); the rate for a day is the latest within 7 days.

### 5.2 Chart of accounts

- Per entity, seeded from a template that can be edited globally.
- Account types: asset, liability, equity, revenue, expense. Each account has a code, a name, a parent (hierarchy), and an optional currency restriction.
- **P&L mapping.** Each revenue or expense account maps to a P&L line (§8). These are the user-facing "categories".
- System accounts: intercompany receivable/payable per counterpart entity, salaries payable, FX gain/loss, opening balance equity, crypto unrealised gain/loss, and suspense (uncategorised).

### 5.3 Money accounts (operational view)

User-facing "where money sits" objects, each backed 1:1 by an asset or liability GL account:

- Types: bank account, cash, card, crypto wallet (§6), payment provider (Stripe, PayPal…), and **personal/manager account**, which records money a person paid on the company's behalf and is shown as a liability "owed to X". The same concept exists in cleaningpoint.
- Fields: entity, name, type, currency, institution, IBAN or address, owner person (for personal accounts), opening balance and date, archived flag.

### 5.4 Operational transaction types → journal mapping

| Operation (UI)                                            | Journal                                                                                                            |
| --------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------ |
| **Expense** (pay from account X, category C)              | Dr C (expense) / Cr X                                                                                              |
| **Income** (receive into X, category C)                   | Dr X / Cr C (revenue)                                                                                              |
| **Transfer** (same entity, X → Y)                         | Dr Y / Cr X. Different currencies → both amounts entered, difference to FX gain/loss                               |
| **Intercompany transfer / payment** (entity A → entity B) | Two linked entries: A: Dr IC-receivable(B) / Cr X; B: Dr Y / Cr IC-payable(A). Or recharge: the expense lands in B |
| **Owner/personal reimbursement**                          | Expense paid from a personal account → liability. Repayment = transfer from bank to the personal account           |
| **Payroll accrual / payment**                             | Generated by payroll (§7.5)                                                                                        |
| **Manual journal**                                        | Free-form balanced lines. Finance role only                                                                        |
| **Opening balance**                                       | Dr X / Cr Opening Balance Equity                                                                                   |

Common fields: entity, date, description, counterparty (vendor/customer/person/entity), amount + currency, optional exchange rate override, P&L category, cost center or project tag (optional dimension), attachments (receipts, invoices), status (draft / posted), created by, approved by.

Additional features:

- **Approval rule (optional).** Expenses above a configurable threshold per entity need a second approver before posting.
- **Recurring templates.** For rent, subscriptions and similar. A scheduler job creates drafts.
- **CSV import.** Map columns from a bank statement. Rows land in an "inbox" to categorise, with duplicate detection by date + amount + reference.
- **Counterparties registry.** Vendors and customers with defaults (default category, default entity).

### 5.5 Multi-currency

- Each line stores the transaction currency and amount, the rate used, and the amount in the entity's functional currency.
- Reports convert to a **reporting currency** (global setting, e.g. EUR or USD) using the period's rates. P&L uses average rates and balances use closing rates.
- Rates are fetched daily by a scheduled job behind a provider interface:
    - Fiat: ECB (via Frankfurter); NBU for UAH.
    - Crypto: CoinGecko (USDT, USDC, ETH, TRX, BNB, POL…).
- Stablecoins are their own currencies (USDT ≠ USD). They are valued at market rates.
- Amounts are stored as `numeric(38,18)` to support token decimals. Display uses each currency's precision.

### 5.6 Reports (finance)

- Balances by money account and entity, in native and reporting currency.
- General ledger, trial balance, and account statement with drill-down to entries and attachments.
- Cash-flow view: inflows and outflows by category per month.
- Balance sheet per entity and consolidated (basic).
- Export to XLSX/CSV.

---

## 6. Module: Crypto wallets (read-only tracking)

### 6.1 Supported chains (v1)

- **TRON:** TRX + TRC-20 (USDT, USDC). Provider: TronGrid.
- **EVM:** Ethereum, Base, Arbitrum, Optimism, Polygon, BSC. Native coins + ERC-20. Provider: Etherscan V2 multichain API (one key covers all of these). Alchemy can serve as a fallback provider.
- Chain and token support is driven by configuration. Tokens are allow-listed per chain to ignore spam and dust tokens.

### 6.2 Wallet

- Belongs to one entity and is backed by a money account per token held. A wallet is shown as a group of token sub-accounts.
- Fields: chain, address, label, custodian type (self-custody / exchange / multisig), tracked tokens, start-sync block/date.
- Address validation per chain (checksum EIP-55; TRON base58).

### 6.3 Sync & reconciliation

- A scheduled job (every N minutes, configurable) fetches new transfers and balances per wallet.
- Each on-chain transfer becomes a **wallet transaction** in the inbox, with hash, block, time, from, to, token, amount, and gas fee. Explorer links are included.
- Finance categorises each inbox item: expense, income, transfer between own wallets (auto-detected when both addresses are known), intercompany, or ignore. This posts the journal entry. **Gas fees** post automatically to a "Network fees" expense.
- **Auto-rules.** For example "transfers to address X → category Payroll, counterparty Y".
- **Reconciliation badge.** For each token account, the ledger balance is compared with the on-chain balance, with a warning on mismatch.
- Unrealised revaluation of crypto balances at month end is optional: it posts to crypto unrealised gain/loss.

---

## 7. Module: People (employees, contracts, signing, payroll, equity)

### 7.1 Person & engagement

- **Person:** legal name, preferred name, email (the login and SSO link key), phone, DOB, citizenship, tax ID, address, emergency contact, payout details (IBAN and/or crypto address per network), photo. Sensitive fields are encrypted at rest.
- **Engagement:** links a person to an entity. A person can have several engagements, for example a contractor in A and a director in B. Fields: type (employment / contractor-B2B / advisor / director), title, department, manager, start date, end date, probation end, status (onboarding / active / notice / ended), work location, FTE.

### 7.2 Agreements

- Types: employment contract, contractor/B2B service agreement, amendment, NDA, IP assignment, policy acknowledgment, equity grant agreement, termination agreement.
- Fields: entity, person, engagement, type, title, effective date, expiry date, auto-renew, status (draft / sent / partially signed / signed / void / expired), version, the document (generated or uploaded), and linked compensation terms.
- **Templates.** Rich-text or HTML templates with merge fields (`{{person.legal_name}}`, `{{entity.legal_name}}`, `{{compensation.amount}}`…) are rendered to PDF. Uploading an existing PDF instead is also supported.
- **Expiry reminders** go out N days before contract expiry or probation end.

### 7.3 Built-in e-signature (eIDAS SES)

- **Envelope:** a document plus an ordered list of signers (employee, then company signatory, or parallel).
- **Signing flow:**
    1. The signer is notified by email.
    2. They open the document in the portal.
    3. They review the full PDF.
    4. They confirm with an email OTP.
    5. They draw or type a signature.
    6. They consent to the e-sign checkbox.
- **Audit trail per event:** signer, email, IP, user-agent, timestamp, and the SHA-256 of the document before and after.
- **Final artifact:** a flattened PDF with signatures stamped, plus an appended certificate page (audit trail and hashes). Stored immutably and downloadable by all parties.
- Void and decline are supported, each with a reason. Reminders are sent to pending signers.

### 7.3a Implementation notes (Phases 4–7)

- **People access is entity-scoped**: `people.*` in entity X covers persons engaged by, officers of or owners in X. Engaging an existing person needs seeing them first. Personal identifiers and payout details need `people.manage`; pay needs `compensation.view` (the default HR role has neither payroll nor salaries).
- **Signing**: links are SHA-256-hashed tokens, spent on signing; 6-digit codes (bcrypt, 10 min, 5 tries); the agreement row is locked while signing/declining/voiding; emails go after commit. Signer name/email come from the person / officer / user record, never from the form. Templates hide tax ID/address from authors without `people.manage` and pay from authors without `compensation.view`. PDFs render in an empty dompdf chroot without remote access.
- **Portal**: own engagements (no HR notes), sent agreements, payout change requests (approved by someone else, against the exact request seen), payslips, equity.
- **Payroll** posts with `meta.source = payroll` (not reversible from the journal screen). Accrual at month end (rate of today if earlier); per-person sub-ledger via `journal_lines.person_id`; final payments clear the exact functional remainder, FX difference to 7100; crypto payouts can be matched to an unbooked transfer of the same amount. Net-agreed pay is drafted with a note to gross up.
- **P&L**: holding-wide structure (`pnl_lines`), accounts map one line (children inherit the parent's); consolidated views cover only entities the viewer may see, at monthly average rates (mean of the month's daily cross rates; the closing rate when a finished month has fewer than 10 rate days), without intercompany accounts; budgets convert at the same rate as their month's actuals, and the rates used are listed under each view. Budgets are holding-wide versions named by fiscal-year start; each entity's months use its own fiscal year. Alerts once per line/month after the mail is sent.
- **Approvals**: an expense above the entity's `expense_approval_threshold` (functional currency) stays a draft and can only be posted by another user with `finance.approve` (automation without a user is not held back).
- **MCP**: `/mcp` with Sanctum personal access tokens (Settings → API tokens), deactivated users are cut off per request; write tools create drafts unless `post: true`.

### 7.4 Compensation

- **Effective-dated history.** Each record has amount, currency, period (monthly / hourly / per-deliverable), gross/net flag, paying entity, payout method (bank / crypto + network), cost-center allocation (% split across entities or projects allowed), and the linked agreement.
- One-off items: bonus, allowance, reimbursement, deduction.
- **Visibility.** Requires the `compensation.view` permission, scoped per entity. HR without it sees engagements but not amounts.

### 7.5 Payroll runs

- A monthly run per entity is auto-drafted from the compensation records active in that period. Proration on start and end dates is applied.
- Lines: base, bonus, allowance, deduction, employer tax (manual), each with an override and a note.
- **Workflow:** draft → submitted → approved (owner/finance) → paid.
    - **Approve** posts the accrual: Dr Salaries/Contractor fees (expense) / Cr Salaries payable (per person).
    - **Pay** marks lines paid from a money account (bank or crypto wallet) and posts Dr Salaries payable / Cr Money account. Partial payments and batch payments are supported. A crypto payment can be matched to the synced on-chain transfer.
- Payslip or payment statement (PDF) for each person, visible in their portal.
- Contractors can upload an invoice or act of work attached to their line.

### 7.6 Equity / options

- **Equity plans** per entity: pool size and share class.
- **Grants:** person, plan, type (options / RSU / shares / phantom), quantity, strike price, grant date, vesting schedule (start date, cliff months, total months, frequency), acceleration notes, and the linked signed grant agreement.
- A vesting table is computed: vested, unvested, and exercised. Exercise and cancellation are recorded as events.
- A simple **cap table** per entity (shareholders from §4.1 plus the option pool).
- Employees see their own grants and vesting in the portal.

### 7.7 Employee portal

- Employees log in with SSO or email/password.
- They see: my profile (they can edit allowed fields and payout details, with changes approved by HR), my documents (to sign, signed), my payments and payslips, my equity, and my company info.

---

## 8. Module: P&L planning & control

### 8.1 P&L structure

- A configurable, ordered list of P&L lines with subtotals. The default:
  Revenue → COGS → **Gross profit** → Opex (Payroll, Contractors, Marketing, Software, Office, Professional fees, Travel, Network fees, Other) → **EBITDA** → D&A → Interest/FX → Tax → **Net profit**.
- Every revenue or expense GL account maps to exactly one P&L line. Unmapped accounts are flagged.

### 8.2 Budgets

- A budget version per fiscal year (for example "2027 Budget v1"), with status draft / approved / locked.
- Entry is a grid per entity: P&L line (or GL account) × 12 months, in the entity's currency.
- Helpers: copy from the previous year's actuals or budget, spread annual evenly, ±% adjustments, and "payroll from current compensation" (auto-fill from the people module).
- Entity managers can edit only their own entity's lines while the version is a draft.

### 8.3 Actuals & variance

- Actuals come live from posted journal entries by P&L line and month.
- **Views:**
    - **Entity P&L:** month or YTD, actual vs budget, variance amount and %, and the prior year.
    - **Consolidated holding P&L** in the reporting currency, with **intercompany elimination**: accounts flagged as intercompany revenue or expense are eliminated in consolidation.
    - **Matrix:** entities as columns, P&L lines as rows.
    - Drill-down from any cell to the underlying journal entries.
- **Alerts:** a P&L line over budget by more than X% in a month notifies the owner and finance.
- Export to XLSX.

### 8.4 Dashboard (home)

- Total cash and crypto in the reporting currency, split by entity and by currency.
- Month-to-date and year-to-date revenue, expenses, and net vs budget.
- Burn rate and runway (cash ÷ trailing-3-month net burn).
- Payroll due, documents awaiting signature, unreconciled inbox count, contracts expiring soon.

---

## 9. RBAC & authentication

### 9.1 Model

- **Implemented in Phase 0 as our own layer, not spatie/laravel-permission.** Spatie's teams mode stores the team in a non-nullable primary-key column, so a role "for all entities" would need a sentinel team and double checks. Instead: permissions are a code enum, roles live in `roles`/`role_permissions`, and `role_assignments(user, role, entity_id NULL = all entities, source manual|sso)`.
- A user can hold a role globally (all entities) or per entity. For example, Finance can be scoped to Entity A only.
- **All queries are entity-scoped** through a policy and query-scope layer. A user only ever sees entities they have access to.
- Permission catalogue: `{module}.{action}`. Examples:
    - `entities.*`
    - `finance.view`, `finance.post`, `finance.approve`, `finance.journal.manual`, `finance.period.close`
    - `wallets.manage`
    - `people.view`, `people.manage`
    - `compensation.view`, `compensation.manage`
    - `agreements.manage`, `agreements.sign_as_company`
    - `payroll.prepare`, `payroll.approve`, `payroll.pay`
    - `equity.view`, `equity.manage`
    - `budget.view`, `budget.edit`, `budget.approve`
    - `reports.consolidated`
    - `audit.view`
    - `settings.manage`, `users.manage`
- `owner` is a super-admin (Gate::before).
- Roles and permissions can be edited in the UI by `users.manage`.

### 9.2 Authentication

- **Local:** email + password, password reset, optional TOTP 2FA. Local login can be disabled entirely when SSO is on (`AUTH_LOCAL_ENABLED=false`). A break-glass owner login can be kept via an env allow-list.
- **Authentik OIDC (configurable):**
    ```
    AUTHENTIK_ENABLED=true
    AUTHENTIK_BASE_URL=https://auth.example.com
    AUTHENTIK_CLIENT_ID=...
    AUTHENTIK_CLIENT_SECRET=...
    AUTHENTIK_REDIRECT_URI=${APP_URL}/auth/authentik/callback
    AUTHENTIK_AUTO_PROVISION=true
    AUTHENTIK_GROUP_SYNC=true
    ```
    - Login links a user by stable `sub`. On first login it matches by verified email to an existing user or person, then auto-provisions (as `employee`) when allowed.
    - **Group → role mapping.** A mapping table is managed in the UI and seeded from config. Examples:
        - `onse-owners` → `owner` (global)
        - `onse-finance` → `finance` (global)
        - `onse-finance-acme` → `finance` @ entity `ACME`
    - Mapped roles are re-synced on every login. Roles granted manually in-app are marked `source=manual` and are not removed by sync.
    - Logout clears the local session. Optional RP-initiated logout at Authentik.

### 9.3 Audit

- Every create, update, and delete on sensitive models is logged (who, when, before/after), as are logins (local or SSO), role changes, and exports of salary data.
- The ledger has its own immutability: posted entries are never updated, only reversed.

---

## 10. Notifications

- Email via Resend, as in the other projects.
- In-app notifications.
- Optional Telegram bot for owner alerts, using the same pattern as cleaningpoint.
- Events:
    - Document to sign, or document signed.
    - Payroll submitted for approval.
    - Expense awaiting approval.
    - Wallet mismatch, or a large inflow/outflow above a threshold.
    - Budget overrun.
    - Contract or probation expiring.

---

## 11. MCP server (`laravel/mcp`)

- Authenticated per user with a Passport/Sanctum token. Each tool respects the same RBAC and entity scoping.
- Tools (v1):
    - Read: `balances`, `list-transactions`, `pnl-report` (entity / consolidated, period, vs budget), `list-employees`, `payroll-status`, `pending-signatures`, `wallet-inbox`.
    - Write: `record-expense`, `record-income`, `record-transfer`, `categorise-wallet-tx`. Write tools create **drafts** by default, and posting requires an explicit `post: true`.

---

### 11.1 REST API for external services

Services that cannot speak MCP (bank feeds, payment providers, n8n/Zapier, scripts) use `/api/v1` with **integration tokens** set up by an owner under Settings → Integrations: each integration is limited to chosen entities and abilities (read; bank lines to the inbox; income/expenses as drafts or posted; exchange rates), acts as its own non-login service user, and sends an `external_id` per item so resends are not booked twice. Posting respects the approval limit. Reference: `docs/api.md`.

## 12. Non-functional requirements

- **Security:**
    - Encrypted sensitive columns (tax IDs, IBANs, salaries optional).
    - Private S3 with signed temporary URLs.
    - CSRF and rate limits on OTP and login.
    - Strict entity scoping covered by tests.
    - No crypto private keys anywhere.
- **Integrity:** ledger balance checks are enforced in a DB transaction and by a DB constraint/trigger. A nightly integrity job asserts Σdebit = Σcredit per entry and per entity.
- **Performance:** reports for 5 years of data across 10–20 entities render in under 2 s. Monthly balance snapshots are materialised when needed.
- **Backups:** nightly Postgres dump to S3 (documented in the ops runbook).
- **Testing:** feature tests for every journal mapping, the payroll flow, signing, RBAC scoping, and SSO mapping. Vitest for key UI logic.
- **i18n:** all UI strings translated (en, uk). Formatting of dates, numbers, and money follows the locale.

---

## 13. Core data model (high level)

```
entities ─┬─ entity_ownerships (owner: entity|person, %, dates)
          ├─ entity_officers (person, role, dates)
          ├─ gl_accounts (type, code, parent, pnl_line_id, is_intercompany, counterpart_entity_id)
          ├─ money_accounts (type, currency, gl_account_id, person_id?, wallet_id?)
          ├─ journal_entries (date, status, source_type/id, reversal_of, posted_at, posted_by)
          │    └─ journal_lines (gl_account_id, debit, credit, currency, amount, rate, functional_amount, counterparty_id, dimension tags)
          ├─ accounting_periods (month, locked_at)
          ├─ engagements (person_id, type, title, dates, status)
          ├─ agreements ─ envelopes ─ envelope_signers ─ signature_events
          ├─ compensations (engagement_id, amount, currency, period, effective_from/to)
          ├─ payroll_runs ─ payroll_lines
          ├─ equity_plans ─ equity_grants ─ equity_events
          └─ budget_versions ─ budget_lines (pnl_line|gl_account, month, amount)

persons ─ users (auth, sso_sub) ─ model_has_roles (team_id = entity_id | null)
wallets (chain, address, entity) ─ wallet_tokens ─ wallet_transactions (inbox → journal_entry_id)
counterparties · pnl_lines · currencies · exchange_rates · attachments · sso_group_mappings · activity_log
```

---

## 14. Delivery plan

| Phase                        | Scope                                                                                                                                                                                                        | Outcome                              |
| ---------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | ------------------------------------ |
| **0. Foundation**            | Laravel 13 + Inertia/React scaffold, Docker (app/queue/scheduler), Postgres/Redis, Sentry, S3, i18n, app shell and layout, local auth, Authentik OIDC + group mapping, RBAC with entity teams, audit log, CI | Can log in via Authentik, roles work |
| **1. Holding**               | Entities, ownership graph, officers, persons, entity switcher and scoping                                                                                                                                    | Structure visible                    |
| **2. Ledger core**           | Currencies + FX job, CoA templates, money accounts, journal engine (post/reverse/lock), operational forms (expense/income/transfer/IC/manual), attachments, counterparties, balances, GL/TB reports          | Daily financial logging works        |
| **3. Crypto**                | Wallets (TRON + EVM), sync jobs, inbox, categorisation and auto-rules, reconciliation badge                                                                                                                  | Wallets tracked in books             |
| **4. People**                | Persons/engagements, agreements + templates, e-signature, employee portal, compensation                                                                                                                      | Contracts signed in-app              |
| **5. Payroll**               | Payroll runs → accrual/payment entries, payslips, crypto payout matching                                                                                                                                     | Salaries flow into books             |
| **6. P&L**                   | P&L structure, budgets, actual vs budget, consolidation with IC elimination, dashboard, alerts, XLSX export                                                                                                  | Holding P&L control                  |
| **7. Equity + MCP + polish** | Equity plans, grants, vesting, and cap table. MCP tools. CSV bank import. Recurring templates. Approvals                                                                                                     | v1 complete                          |

---

## 15. Open questions (defaults assumed until answered)

1. **Reporting currency.** Default: **EUR**, switchable in settings.
2. **Entity jurisdictions.** Which countries? This affects CoA templates and agreement templates. Default: a generic IFRS-style CoA.
3. **Fiscal year.** Default: calendar year for all entities.
4. **Cost centers/projects dimension.** Needed in v1? Default: an optional single "project" tag on lines.
5. **Employer taxes.** Manual line per payroll run (default), or fixed % per entity?
6. **Signature order.** Default: employee first, then company signatory.
7. **Exchange-held funds** (Binance, WhiteBIT…). Track via API later, or as manual money accounts for now? Default: manual.
8. **Domain/hosting target** for deployment and for the Authentik redirect URI.
