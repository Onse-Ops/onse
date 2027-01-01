# REST API for external services

External services (a bank feed, Stripe, n8n/Zapier, your own scripts) send finance data to onse-ops and read it back over `/api/v1`. People and AI assistants use the MCP server (`/mcp`) instead.

## Integrations and tokens

An owner (or anyone with `settings.manage`) creates an integration in **Settings → Integrations**:

- **Name**: shown as the author of everything the integration creates (audit log, "created by").
- **Abilities**: what it may do (table below).
- **Entities**: all entities, or a chosen list. Exchange rates need all entities.
- **Token**: shown once and expires after 30–730 days. **New token** replaces it immediately. **Revoke** turns the integration off for good; what it already sent stays.

You can only grant access you hold yourself. An integration acts as its own service user, never as you. That user cannot sign in, gets no email, and does not appear under Users. It cannot approve anything, so the approval limit still applies.

| Ability              | Endpoints                                                         |
| -------------------- | ----------------------------------------------------------------- |
| `read`               | `GET entities, accounts, categories, balances, transactions, pnl` |
| `bank_lines`         | `POST bank-lines` (plus `GET entities, accounts, categories`)     |
| `transactions.draft` | `POST transactions` with `mode: draft`                            |
| `transactions.post`  | `POST transactions` with `mode: draft` or `post`                  |
| `exchange_rates`     | `POST exchange-rates`                                             |

Send the token as `Authorization: Bearer <token>` with `Accept: application/json`. The limit is 300 requests per minute per integration.

## Where incoming money goes

The caller chooses, within the integration's abilities:

- **Inbox** (`POST /bank-lines`): raw statement lines go to the account's bank inbox, where a person books or matches them, or a bank rule someone set to book by itself does. Best for bank and payment-provider feeds.
- **Draft** (`POST /transactions`, `mode: draft`): categorised entries that someone reviews and posts.
- **Posted** (`POST /transactions`, `mode: post`): booked immediately. An entry above the entity's approval limit stays a draft and the approvers are notified; the response shows `status: draft`.

## Sending the same thing twice

Give every line or item an `external_id` (for example the provider's transaction id). The integration remembers it, so a resend (a retried webhook, an overlapping sync) is reported as `duplicate` and not booked again, even if someone has since deleted the draft. Bank-line ids are unique per account; transaction ids per integration. Lines sent without `external_id` still go through the inbox's own duplicate check (same date, amount and reference are flagged as a _possible duplicate_ for a person to decide).

## Endpoints

References accept codes and names as well as ids: an entity by code, name or id; an account by name, IBAN/identifier or id; a category by chart code (see `GET categories`); a counterparty by name or id. Amounts are strings with a dot as the decimal separator, dates are `YYYY-MM-DD`.

### `GET /api/v1/me`

Returns the token's integration name, abilities, entities and expiry. Useful as a connection test.

### `GET /api/v1/entities` · `GET /api/v1/accounts?entity=` · `GET /api/v1/categories?entity=`

Return entities, money accounts (with id, currency and IBAN/identifier), and the categories of one entity. Each category has `type`: `expense`, `income`, or `balance_sheet` (owner contributions, shareholder loans, dividends, prepayments…), which can be used for money in or out and never counts as profit or cost.

### `GET /api/v1/balances?entity=&date=`

Returns the balance of each money account in its own currency, in the entity's functional currency, and in the reporting currency.

### `GET /api/v1/transactions?entity=&from=&to=&type=&status=&limit=&cursor=`

Returns journal entries, newest first, with their lines. `limit` is 1–200 (default 50). Pass `next_cursor` back as `cursor` to get the next page; it is `null` on the last page.

### `GET /api/v1/pnl?entity=&year=&month=&mode=month|ytd`

Returns the P&L of one entity, or of the whole holding with `entity=all` (which needs an all-entities integration). It includes the exchange rates used for conversion.

### `POST /api/v1/bank-lines`

```json
{
    "entity": "HOLD",
    "account": "Revolut EUR",
    "source": "Revolut webhook",
    "lines": [
        {
            "external_id": "tx_8f2",
            "date": "2026-11-05",
            "amount": "-40.00",
            "description": "Taxi",
            "reference": "R1",
            "counterparty": "Bolt"
        }
    ]
}
```

Accepts up to 1000 lines. A negative amount is money out. Lines with a zero amount are skipped. The response returns `201` (or `200` when nothing new arrived) with `created`, `duplicates`, `skipped`, `possible_duplicates`, and a per-line `status` and `row_id`.

### `POST /api/v1/transactions`

```json
{
    "mode": "draft",
    "create_missing_counterparties": true,
    "items": [
        {
            "external_id": "inv_1042",
            "type": "income",
            "entity": "HOLD",
            "date": "2026-11-05",
            "description": "Invoice 1042",
            "amount": "1200.00",
            "account": "Revolut EUR",
            "category": "4100",
            "counterparty": "Acme Ltd"
        },
        {
            "external_id": "bill_77",
            "type": "expense",
            "entity": "HOLD",
            "date": "2026-11-06",
            "description": "Figma",
            "amount": "45.00",
            "account": "Revolut EUR",
            "category": "6400",
            "counterparty": "Figma"
        },
        {
            "external_id": "move_3",
            "type": "transfer",
            "entity": "HOLD",
            "date": "2026-11-07",
            "description": "To savings",
            "amount": "500",
            "from_account": "Revolut EUR",
            "to_account": "Savings"
        }
    ]
}
```

- `type` is `expense`, `income` or `transfer`, and `amount` is positive, in the account's currency.
- For a transfer between currencies, add `amount_to`.
- The optional `rate` sets the rate to the entity's currency; without it, the rate is looked up.
- Up to 200 items. Each one is saved on its own, so one bad item does not stop the others.
- `dry_run: true` checks everything and saves nothing.
- `atomic: true` saves all the items or none of them.

Each result shows `ok`, `id`, `number`, `status` (`draft` or `posted`) and `duplicate`, or an `error`. The response is `422` only when every item failed.

### `POST /api/v1/exchange-rates`

```json
{
    "rates": [
        { "date": "2026-11-05", "currency": "USD", "per_eur": "1.08" },
        {
            "date": "2026-11-05",
            "currency": "RUB",
            "per_eur": "81.5",
            "base": "USDT"
        }
    ]
}
```

Rates are quoted as units of the currency per 1 EUR. They are saved as manual rates, which the daily feeds never overwrite. Accepts up to 500 rates; `atomic` works as above.

## Errors

| Status | Meaning                                                                                                                                          |
| ------ | ------------------------------------------------------------------------------------------------------------------------------------------------ |
| `401`  | Missing, expired, rotated or revoked token, or a person's MCP token (not accepted here).                                                         |
| `403`  | The integration lacks the ability for this endpoint.                                                                                             |
| `422`  | Invalid request. The body has `message` and `errors: {field: [..]}`. Entities and accounts the integration cannot see are reported as not found. |
| `429`  | Too many requests.                                                                                                                               |

## Example

```sh
curl -s https://ops.example.com/api/v1/bank-lines \
  -H "Authorization: Bearer $ONSE_TOKEN" -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{"entity":"HOLD","account":"Revolut EUR","lines":[{"external_id":"tx_1","date":"2026-11-05","amount":"-40.00","description":"Taxi"}]}'
```
