# Household edition: spec (step 2)

Status: agreed 2027-01-01. Builds on `product/modules.md` (step 1).

## 1. Why

A family has the same problem as a small holding: several people, accounts in several banks and currencies, bills that repeat, and no single picture. Onse already has the hard part: a correct ledger, currencies, wallets, budgets, and access per person. What is missing is a version that speaks about a home instead of a company.

The household edition is **free and self-hosted**, one instance per family, from the same code and the same image. The cloud stays for companies.

### Goals

1. A person who knows nothing about accounting can set it up in ten minutes and keep it up in ten minutes a week.
2. It answers four questions: what do we have, where did the money go, are we within budget, what is due soon.
3. Two adults can share the books, each with their own login.
4. The ledger underneath stays the same: double entry, nothing posted is ever changed, currencies exact.
5. Improvements that a company needs too go into the core, not into the edition.

### Not in this step

- Connecting to banks automatically (open banking). Statements are imported as CSV, or read by an AI assistant through MCP.
- A phone app. The web app must work well on a phone.
- Investment tracking by lots, prices and returns.
- Tax returns.
- Turning a business instance into a household one, or back.
- A hosted household service.

## 2. What a family sees

| Sidebar      | Screens                                                                  |
| ------------ | ------------------------------------------------------------------------ |
| Home         | What we have, this month, budget, what is due                            |
| Inbox        | Bank lines to sort, payments to confirm, drafts                          |
| Transactions | All, payments calendar, subscriptions and bills                          |
| Accounts     | Bank, cash, cards, and wallets when `crypto` is on                       |
| Reports      | Income and spending, categories, budgets, forecast, net worth            |
| Payees       | Shops, landlords, utilities, with their contracts and papers             |
| Household    | Details, documents (lease, insurance, warranties) with expiry reminders  |
| Settings     | People and access, categories, modules, currency and rates, AI assistant |

Gone: payroll, invoices, agreements, compliance, equity, structure, manual journals, posting rules, period closing, trial balance.

### Modules

| Module                                                                                  | Household | Why                                                               |
| --------------------------------------------------------------------------------------- | --------- | ----------------------------------------------------------------- |
| `budgets`, `commitments`                                                                | on        | The core of a family's month                                      |
| `crypto`                                                                                | asked     | Setup asks; off unless the answer is yes                          |
| `accounting` (new, §4.1)                                                                | off       | For people who want journals and closing                          |
| `invoicing`, `payroll`, `employment`, `agreements`, `compliance`, `equity`, `structure` | off       | An owner can still turn one on, e.g. `invoicing` for a freelancer |

## 3. Who sees what

| Role       | Can                                                                                  |
| ---------- | ------------------------------------------------------------------------------------ |
| **Owner**  | Everything, including people, modules and settings. Every instance has at least one. |
| **Adult**  | See and record money, categories, budgets, wallets, household documents              |
| **Viewer** | See, change nothing. For an older child, or an accountant                            |

These are new system roles, seeded only in this edition. Business keeps its seven. As everywhere, roles can be edited.

**Shared and private money.** The household is one set of books (an "entity" in the code). Most families need just that. Someone who wants separate money adds a second set of books and gives access to whom they choose. This already works: access is per entity. Two limits must be said plainly on the screen where it is set up:

- An owner sees all books. So does anyone who runs the server.
- Moving money between two books needs the right to record in both (as `finance.post` does now).

## 4. Changes in the core

These help companies as well, so they come first and carry no mention of a household.

### 4.1 Categories without accounting

Today `finance.journal_manual` guards manual journals, posting rules **and** editing categories. They become separate:

- New permission **`finance.categories`** (core): add, rename and turn off income and spending categories, and choose their report line. Balance-sheet accounts stay with `finance.journal_manual`.
- A migration gives `finance.categories` to every role that has `finance.journal_manual`, so nobody loses anything.
- New module **`accounting`**, on by default for business: manual journals, posting rules, periods, trial balance, the full chart of accounts, report structure. It owns `finance.journal_manual` and `finance.period_close`.

With `accounting` off, every protection stays. A closed month stays closed, and the dialog for turning the module off says so. Manual drafts and drafts made by a posting rule block it (`OpenWork`), and manual entries can't be reversed until it is on again. The account statement stays: it is how you look inside a category.

A **Categories** screen edits categories by name and group, without codes or debit and credit. Codes are given automatically.

With `accounting` off, category lists also stop offering balance-sheet accounts of modules that are off, such as "Salaries payable" without `payroll`, unless something was booked there. An accountant still sees them all.

### 4.2 Sorting bank lines quickly

The inbox today books one line at a time, suggests nothing, can't split a line, and can't put a refund back into a spending category. For a company with an accountant that is slow. For a family it is the reason to give up. It needs:

1. **Suggested category.** From how the same payee was booked before in these books, counted in code and shown with its reason ("like 6 earlier lines"). Nothing is booked without a person, unless they made a rule.
2. **Rules.** "Always like this" on a line: when the text contains X, use category Y and payee Z. Same idea as the wallet rules; can post by itself if the person says so.
3. **Many at once.** Select lines, book them with their suggestions or with one category.
4. **Split.** One line into several categories (a supermarket bill: food, home). The parts must add up to the line.
5. **Refunds.** Money in may go to a spending category and lowers it, both here and in the income form.
6. **Remembered file format.** Already there: the column mapping of the last file is offered again. Lines sent by the assistant or the API used to replace it; they no longer do.

### 4.3 Things you own and owe

Net worth needs the flat, the car and the mortgage, and those can't be entered without a manual journal. A simple form, **"Update value"**: choose the thing, type what it is worth or what is owed on a date. It books the difference against a "Change in value" category, or against the opening balance the first time. Mortgage payments already work: the principal part goes to the loan, interest to a category (with the split from §4.2).

The **Net worth** report: owned, owed and the difference, by month, in one currency. Money in other currencies counts at the rate of the day, as on the accounts page; the rest as it is in the books. The difference between the two is shown, so the total always ties to the trial balance.

As built: a value is refused before a later one of the same thing (it would change that one too), a loss above the approval limit waits for a second person, and value updates are left out of Funding, because no money moved.

## 5. The edition

`Edition::Household`, chosen with `ONSE_EDITION=household`. As agreed in step 1, only methods of `Edition` know about it. New ones next to the existing four:

```php
documentTypes(): array     // lease, insurance, warranty, vehicle… instead of NDA, equity grant
wording(): ?string         // folder of replaced texts, null for business
homeWidgets(): array       // what the home screen is made of
setupSteps(): array        // empty for business
```

### 5.1 Categories and report

Income: salary, business, benefits, interest and dividends, gifts, other.
Spending, as report lines with categories under them:

| Line              | Categories                                              |
| ----------------- | ------------------------------------------------------- |
| Home              | Rent, utilities, internet and phone, repairs, furniture |
| Food              | Groceries, eating out                                   |
| Transport         | Fuel, public transport, car, parking and tolls          |
| Children          | School, activities, clothes and toys                    |
| Health            | Doctors, pharmacy, sport                                |
| Personal          | Clothes, beauty, hobbies                                |
| Subscriptions     | Streaming, software                                     |
| Travel            | Tickets, stays                                          |
| Giving            | Gifts, donations                                        |
| Insurance and tax | Insurance, taxes                                        |
| Fees and currency | Bank fees, network fees, exchange differences           |
| Other             | Everything else, loan interest                          |

The report ends with **Left over** instead of EBITDA and net profit. Owned: property, vehicles, investments, deposits. Owed: mortgage, loans, credit cards.

The chart still contains every account the engine looks up; `EditionTest` already checks that. Those of modules that are off are not shown (§4.1).

**Language.** Category names are stored text, not translations. Setup asks for the language of the books and writes them in it (en, uk, ru, pt). Each person still uses the app in their own language.

### 5.2 Wording

The app says "entity", "company", "counterparty", "P&L". A household needs "household", "payee", "income and spending". Changing each page would put the edition everywhere, so instead there is a layer on top of the translations: `lang/household/{en,uk,ru,pt}.json`, keyed by the same English text and read last, in the backend and the frontend. Screens don't change.

The words: a set of records is "books" (a family may have private ones next to the shared), the section about the home is "Household", a counterparty is a "payee", the P&L is "Income and spending" and its result "Left over". In Ukrainian and Russian "книга обліку" / "книга учёта", in Portuguese "livro de contas".

A test checks that every replaced text exists in the app, is there in all four languages and keeps its placeholders. Another renders each household page and fails on words that don't belong ("entity", "intercompany", "EBITDA").

### 5.3 Setup

First sign-in without any books opens a short setup for the owner:

1. Name, main currency, language of the books.
2. Accounts: name, currency, balance today.
3. Do you hold crypto? Turns the module on.
4. Who else uses it: an invitation as Adult or Viewer. Without working email the owner gets a link to pass on (only an owner, never for another owner).

Every step but the first can be skipped. It is built so that a business setup ("What do you need?") can use it later.

### 5.4 Home

- **What we have**: total, by account, change since last month. Starting balances entered this month are not a gain; the change is left out when a rate for it is missing.
- **This month**: came in, went out, left over, next to the usual month: the average of up to three finished months, from the first one recorded from its start.
- **Budget**: the lines closest to or over their limit.
- **Due soon**: payments of the next 14 days, and whether the accounts cover them (said only when every payment listed could be checked; a card that runs on credit is never short).
- **To sort**: bank lines waiting.

Each is a widget that checks permissions and modules itself. An edition without widgets (business) keeps its dashboard.

### 5.5 Installing

`docker-compose.household.yml`: the released image with `CONTAINER_MODE=all`, plus Postgres. Needs an address, an email and a password for the owner, and `APP_KEY`. The guide covers backups first, because a family has no administrator: a nightly database dump into a folder, how to restore it, and that `APP_KEY` must be kept with it.

## 6. What must stay true

1. **Business is unchanged.** Same chart, roles, texts, dashboard and modules; `accounting` is on.
2. Nobody gains or loses a right through the split in §4.1.
3. An automatic rule never posts unless someone chose that for the rule, and never above the approval limit.
4. The edition can't be changed after installing (already enforced).

## 7. Tests

- The full suite runs for business, as now. CI also installs a household database from scratch and runs the household group: every page for every role, setup, wording, templates.
- Rights: for each role, before and after the §4.1 migration, the same answers to every permission question.
- Bank inbox: suggestions, rules, bulk, splits that don't add up, refunds, duplicates, closed months, and two people booking the same line at once.
- Net worth equals assets minus liabilities of the trial balance, in every month and currency, plus the exchange differences it names.
- All of it on SQLite and Postgres.

## 8. Delivery

Each pull request gets a code review before merging, and the first also an access review.

| #   | What                                                                     | For      |
| --- | ------------------------------------------------------------------------ | -------- |
| 1   | `finance.categories`, module `accounting`, Categories screen (§4.1)      | everyone |
| 2   | Bank inbox: suggestions, many at once, refunds, remembered format (§4.2) | everyone |
| 3   | Bank inbox: rules and splits (§4.2)                                      | everyone |
| 4   | "Update value" and net worth (§4.3)                                      | everyone |
| 5   | `Edition::Household`: categories, report, roles, document types, wording | family   |
| 6   | Setup and home screen (§5.3, §5.4)                                       | family   |
| 7   | Compose file, guide, demo data, README (§5.5)                            | family   |

`household` is accepted by `ONSE_EDITION` only from PR 7, so nobody installs a half-finished one. Until then tests switch it on.

## 9. Decisions (2027-01-01)

1. **The bank inbox comes before the edition** (PRs 2 and 3): companies benefit at once.
2. **One shared set of books by default.** Private ones are added by whoever wants them.
3. **Category names are in one language, chosen at setup**, so search, exports and the AI assistant see the same names.
4. **The name is "Onse Home".**
