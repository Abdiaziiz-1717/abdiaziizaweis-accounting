# abdiaziizaweis/accounting

Double-entry accounting for Laravel. The package stores the chart of accounts, transactions, journals, transfers, and reports, and exposes them as a JSON API inside your app. It does not ship pages and it does not know your industry.

**Current line: 2.6.** Tags `1.0.0`–`1.0.3` are an older design. Do not install those. `2.0.0` still contained leftovers removed in `2.1.0`.

```bash
composer require abdiaziizaweis/accounting:^2.6
php artisan accounting:install
```

Set `tenancy_mode` in `config/accounting.php` before the first migrate. `single_tenant` does not need `organizations` or `branches` tables.

## What the package does

- Creates accounting tables and seeds a chart of accounts (`accounts_receivable`, `sales_revenue`, `cost_of_sales`, `tax_payable`, and the rest).
- Does **not** seed mappings. Nothing posts until you save operation lines.
- When a host document is saved, stores an accounting transaction. If that operation has a balanced mapping, it posts the journal from those lines and the document payload. Otherwise the transaction stays `not_mapped`.
- Manual journals, transfers, fixed assets / depreciation, six reports, health, and close-books.

The API runs in the host process under `api/v1/accounting` (change `route_prefix`). It is not a separate online service. A copy lives in `vendor/` after install. Later edits or removal of Packagist/GitHub do not change hosts who already installed that version. They change only on the next `composer update`.

## What you build

Your UI, on top of the API:

- Chart of accounts
- Transactions (list, unmapped, map, unmap)
- Journal entries
- Transfers
- Mapping setup
- Reports: trial balance, profit and loss, balance sheet, cash flow, account statement, journal activity by month
- Settings: fiscal year, method, close books

Login is required (`accounting.middleware`, default `auth`). Permission Gates are optional: set `permissions.enabled` to `true` and define Gates (or Spatie abilities) matching `permissions.map` to protect map/unmap/close/bootstrap and other write routes via `accounting.permission`.

**Production checklist:** fill `operations` (and set `require_operation_catalog` true), enable `permissions`, keep `allow_global_super_admin` false unless you intentionally need org-less super-admins.

## Posting

1. Give each business event an operation key you choose, such as `sale.recorded`.
2. Optionally lock keys/sources in `config/accounting.php` under `operations` (see Operation catalog below).
3. In mapping setup, `PUT /operations/sale.recorded` with a label and lines. Each line is an account, `debit` or `credit`, and an `amount_source` (`amount`, `cost`, `tax_amount`, `discount_amount`, or any key you send).
4. On the model, implement the document adapter and use `HasAccountingDocument`.

`HasAccountingDocument` and `AccountingDocumentBridge::record()` are the same path.

- The trait calls `record()` on Eloquent `saved`, and voids on `deleting`.
- Call `record()` yourself for imports, queues, or when a save should not post.

There is no PHP journal-line escape hatch and no industry module list. Tax, discount, and cost are mapping lines plus payload fields.

Example lines for a sale:

```json
{
  "label": "Sale recorded",
  "is_enabled": true,
  "lines": [
    {"account_key": "accounts_receivable", "side": "debit", "amount_source": "amount"},
    {"account_key": "sales_revenue", "side": "credit", "amount_source": "amount"},
    {"account_key": "cost_of_sales", "side": "debit", "amount_source": "cost", "skip_when_zero": true},
    {"account_key": "inventory_asset", "side": "credit", "amount_source": "cost", "skip_when_zero": true}
  ]
}
```

At least two lines. For each amount source, debit line count must equal credit line count. A missing or unbalanced map leaves the transaction `not_mapped`.

`GET /operations` is the list for the mapping screen (label and amount sources come from saved rows).

## Operation catalog

By default `operations` is empty and any key/source is allowed. When the host fills it, `OperationMappingService::replace()` (and `PUT /operations/{key}`) only accepts listed keys and their `sources`.

```php
'operations' => [
    'sale.recorded' => [
        'label' => 'Sale recorded',
        'sources' => ['amount', 'cost'],
    ],
    'sale.payment' => [
        'label' => 'Sale payment',
        'sources' => ['amount'],
    ],
],
```

Unknown keys or amount sources throw a validation error. Keep this list aligned with each model’s `getOperationKey()` and `getAccountingPayload()` keys.

## Payment method & expense category maps

- Host lists which operations use payment-method maps in `config(accounting.payment_method_operations)` (e.g. `sale.payment`, `purchase.payment`, `hotel.payment`). Those keys must also exist in `accounting.operations` when that catalog is filled.
- `GET /payment-method-mappings` / `POST /payment-method-mappings/upsert` — one debit/credit pair per `(payment_method_id, operation_key)`.
- `GET /expense-category-mappings` / `POST /expense-category-mappings/upsert` — per expense category, debit/credit pair.

When a document payload includes `payment_method_id` (and the tx operation key is listed), or `expense_category_id`, auto-map uses those tables **before** the operation-key line map.

## Fixed assets & depreciation

Register assets, build a schedule, post monthly depreciation, dispose with gain/loss.

1. Bootstrap so CoA includes `accumulated_depreciation`, `depreciation_expense`, `gain_on_asset_disposal`, `loss_on_asset_disposal` (or pass account ids).
2. `POST /fixed-assets` — `method`: `straight_line` | `declining_balance` | `units_of_production`. Optional `capitalize` + `payment_account_id` posts the purchase journal.
3. `POST /fixed-assets/run` with `{ "period": "2026-03" }` — posts all pending schedule lines for that month (or `php artisan accounting:depreciate --period=2026-03`).
4. Units method: `POST /fixed-assets/{id}/depreciate-units` with `{ "period": "2026-03", "units": 8000 }`.
5. `POST /fixed-assets/{id}/dispose` with `{ "disposal_date", "proceeds", "cash_account_id" }`.

## Commands

**`php artisan accounting:install`**  
Writes config, migrates, seeds the chart of accounts.

**`php artisan accounting:bootstrap`**  
Seeds the chart of accounts again. Idempotent. Does not create mappings. No login required. Optional `--user-id=` stamps an owner. `--organization-id` and `--branch-id` apply only outside `single_tenant`.

**`php artisan accounting:depreciate --period=YYYY-MM`**  
Posts pending depreciation schedule lines for the period (default: current month).

**`php artisan migrate`**  
Laravel’s migrate. Install runs it. Upgrading to 2.1 drops old unused mapping tables if they exist.

## More detail

- [docs/KNOWLEDGE.md](docs/KNOWLEDGE.md) — API and posting rules
- [docs/EXAMPLE_INTEGRATION.md](docs/EXAMPLE_INTEGRATION.md) — model adapter
- [docs/BLADE_INTEGRATION.md](docs/BLADE_INTEGRATION.md) — trait vs manual `record()`
- [docs/UI_STRUCTURE.md](docs/UI_STRUCTURE.md) — screens to build
