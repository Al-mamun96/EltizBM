# Client API and automation settings

## Status and rollout

Implemented in code; this change does not deploy to production, register provider webhooks,
connect Meta accounts, or start n8n workflows. The new migration is allowlisted after an isolated MariaDB restore rehearsal.
Production deployment must still capture a fresh backup during maintenance.

1. Capture and independently verify current production backups, including APP_KEY.
2. Rehearse `2026_10_23_000001_create_business_automations.php` against an isolated restored
   MariaDB database. It only adds `business_automations` and `bot_api_requests`.
3. Review and allow this migration in `.github/scripts/deploy-remote.sh` only after that rehearsal.
4. Deploy application and migration together. Keep API consumers paused during the transition.
5. Each business owner/admin opens **Settings → API & Automation**. Generate a token, copy it
   once, select permissions, enable API access, and save.
6. Put the token in an n8n Bearer credential and test `/health` before enabling write workflows.

**Breaking authentication change:** the old shared `BOT_API_TOKEN` / `BOT_BUSINESS_ID` environment
configuration is no longer accepted. No request falls back to the first business. Existing API
consumers need a new business-specific token from Settings. No existing environment secret is
modified by this change.

## Client settings

Only active business owners/admins can view or change credentials. Settings always use the logged-in
user's business, never a supplied business ID. Provider fields have empty instructional placeholders.
Saved secrets never populate HTML fields and are excluded from validation session input.
Blank secret fields preserve values; explicit Remove clears them. Secrets are encrypted with
Laravel APP_KEY. API tokens are cryptographically random, SHA-256 hashed at rest and shown once.
Replacing/revoking a token invalidates its old value. The issuing user must remain active and have
owner/admin role. Each business has one active API token in this version.

Fields: OpenRouter API key/model (vision-capable for image events), voice transcription model, Telegram bot token and allowed staff IDs, Facebook Page ID/token,
Meta app secret/webhook verify token, n8n workflow webhook URL and its authentication secret.
These are storage/configuration fields, not proof that credentials are valid. The downstream
workflow must enforce the Telegram allowlist and validate Meta signatures.

## Requests

Base URL: `https://app.leen.com.bd/api/v1/bot`

Headers:

```http
Authorization: Bearer <business-token-from-settings>
Accept: application/json
Content-Type: application/json
Idempotency-Key: telegram-message-123456
```

The Idempotency-Key header is mandatory for writes, 8–128 ASCII letters/digits or `_.:-`.
Reuse it with the exact same path and JSON bytes when retrying. Same business/key/request replays
the original successful response; a changed request returns 409. Validation failures are not stored.
Write operations and their response record commit in one database transaction. API writes serialize
per business. Rate limit: 60 requests/minute/business, not shared across all clients on one n8n IP.

| Method | Route | Permission |
| --- | --- | --- |
| GET | /health | Any enabled valid token |
| GET | /products?search=Fabric&limit=10 | catalog:read |
| GET | /products?search=Black%2042&per_page=100&page=1&updated_since=2026-12-01T00:00:00+06:00 | catalog:read |
| GET | /products/{id} | catalog:read |
| GET | /stock?product_id=123 | catalog:read |
| GET | /stock?variant_id=456 | catalog:read |
| GET | /stock?sku=PP-BLK-42 | catalog:read |
| GET | /stock?product_id=123&size=42&colour=Black | catalog:read |
| POST | /facebook-events/claim `{limit:10}` | automation:write |
| POST | /facebook-events/{id}/order | orders:write + Idempotency-Key |
| GET | /orders/{orderNumber} | orders:read |
| POST | /orders | orders:write |
| GET | /reports/summary | reports:read |
| GET | /account-categories | transactions:write |
| POST | /transactions | transactions:write |
| GET | /automation/config | automation:read |

`/automation/config` deliberately exposes this business's decrypted provider credentials ONLY
when the owner enables the separate `automation:read` permission. Never expose that token to
customers or frontend scripts. In n8n, disable execution-data storage for steps that retrieve secrets,
and avoid logging or forwarding raw credentials to an AI provider. Other endpoints never return them.
All authenticated API responses use `Cache-Control: no-store, private`.

## Order example

```json
{
  "customer": {"name": "Test Customer", "phone": "01700000000", "address": "Mirpur, Dhaka"},
  "items": [{"product_id": 123, "quantity": 2}],
  "source": "telegram",
  "payment_method": "cod",
  "shipping_charge": 80,
  "paid_amount": 0
}
```

Resolve real product/variant IDs from this business's catalog. Prices come from ERP; client-provided
prices are ignored. Orders use EltizBM's existing StockService for auditable/reversible stock movement.
Integer quantities only: fractional yards need a separate ERP quantity migration.

### Variant-level stock (opt-in per product)

Stock is product-level by default. An owner can opt a product into variant-level
stock (`products.track_variant_stock`, product edit page checkbox; quantities are
set per variant on the product page). Only then is each `product_variants.stock`
authoritative: `products.stock` is maintained as the sum of variants, bot
catalog/stock payloads report per-variant `stock`, `in_stock` and `stock_status`
(`in_stock` / `low_stock` / `out_of_stock` / `not_tracked`, threshold =
`low_stock_alert`), and every order line for that product must supply
`variant_id` (bot API returns `422 variant_required`; manual/POS orders are
rejected the same way). Deduct/restore/cancel move the named variant and
re-sync the product sum, with `stock_adjustments.variant_id` audit rows.
Product-level adjustments/receipts for such products are rejected with a
message to adjust the variant instead. Known scope limits: partial returns are
recorded per product (returned size/colour is not captured), so they restore at
product level — recount variants after a partial return on a variant-tracked
product. Restoring a pre-opt-in order line without a variant also restores at
product level so cancelling never blocks. Nothing is auto-enabled by the
migration (`2026_12_21_000001_...`, additive, default false); enabling a
product whose variant quantities were never entered will report those variants
as out of stock, so enter variant quantities first, then tick the box.
WooCommerce sync and purchase-order receiving are not variant-aware yet:
receiving into a variant-tracked product is rejected until it names a variant,
and a Woo import that writes variant stock does not re-sync the product sum
(re-save the product or set a variant quantity to re-sync).

Catalog search also matches variant name/SKU/attributes. `per_page` (max 100,
`limit` still accepted) + `page` paginate with a `meta` block; `updated_since`
(ISO-8601) filters by product `updated_at` for incremental sync. Payloads add
`stock_status`, `track_variant_stock` and `updated_at`; existing fields are
unchanged and cost/internal fields are never exposed.

### Facebook event claim, history and orders

`POST /facebook-events/claim` accepts `{limit: 1..10}` (default 1). The
response keeps the original `event` + `lease_token` fields for the first event
and adds an `events` array for batch consumers. Each claimed event includes
`product_context` (with variants and stock status when a rule maps the
Ad/Post) and `conversation_history`: up to 10 recent turns with the same
sender on the same Page/business (customer text + replies actually sent;
no sender ids, no drafts, no other customers).

Claimed event payloads may include `attachments: [{type, url}]` (max 3,
https Meta CDN hosts only: `*.fbcdn.net`, `*.fbsbx.com`,
`*.cdninstagram.com`) for image/screenshot and voice-note events; URLs are
signed and expiring — process promptly, never log them. Conversation
history notes media turns as `[Customer sent an image/screenshot]` /
`[Customer sent a voice note]` without URLs. The draft endpoint accepts an
optional `media_transcript` (max 2000 chars), stored in the encrypted
payload only for audio events so the owner-enabled product rule can match
it against the same allowlisted intents as typed text; it is ignored for
image events.

`POST /facebook-events/{id}/order` creates an ERP order from an event after
human approval. It requires `orders:write`, an `Idempotency-Key`, and
`human_approved: true` (plus optional `approved_by`); the body otherwise
matches `POST /orders`. One event produces at most one order (`409` after
that); the order id is linked on the event. AI-drafted text alone must never
call this — put a human approval step in the workflow first.
Paid amount must not exceed total. The API does not verify that a payment actually happened: n8n must
only send a verified/approved payment amount. It creates a pending order, not an automatic delivery.

## Settled income/expense example

```json
{
  "type": "expense",
  "category_id": 123,
  "title": "Office rent",
  "amount": "5000.00",
  "transaction_date": "2026-10-23",
  "payment_method": "cash",
  "notes": "Approved via Telegram"
}
```

Use a category ID returned by `/account-categories`; it must belong to the token's business and match
income/expense type. Positive BDT amount, at most two decimal places. This endpoint is for simple
settled transactions only. Credit bills, payroll settlement, stock/material purchases, production jobs,
transfers, refunds and order payments must use their dedicated business flows. Do not encode them as
ordinary expenses to bypass their ledgers. Approval and ambiguity handling belong in the n8n workflow.

## Verification

`php vendor/phpunit/phpunit/phpunit tests/Feature/BusinessAutomationTest.php tests/Feature/FacebookAgentGapFixesTest.php`

Tests use an isolated in-memory SQLite database, not local or production business data.
MariaDB restore/rehearsal and live provider/n8n end-to-end tests remain required before deployment.

## Production-copy rehearsal (2026-10-24)

A fresh read-only production SQL snapshot was restored into a separate local MariaDB instance.
The exact migration ran twice successfully. All 48 original tables were restored and checked;
every pre-existing business table retained its full-table checksum and row count (the migration
tracking table gains the expected record). Exactly the two intended new tables were added.
Blade views compiled successfully, and the temporary database server was shut down.
Private evidence and the full application/configuration archive remain outside version control.
The online backup is not an atomic database-plus-files snapshot; the deployment workflow must
still take its maintenance-mode backup. No production data was modified by this rehearsal.
