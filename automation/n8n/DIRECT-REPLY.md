# AI sheet direct reply (Gemma + Shobdo, local)

Connects the ERP+website knowledge sheet to Facebook comment/inbox replies.

## How it works

- ERP stores the versioned sheet (`ai_knowledge_sheets`), imported from
  `database/data/ai-reply-sheet.json` with `php artisan ai-sheet:import`.
- n8n workflow `facebook-direct-local.json` reads the sheet
  (`GET /api/v1/bot/ai-sheet`), live catalog/stock, and conversation history
  for every claimed event.
- Spelling-tolerant matching (aliases, misspellings, phonetic fold) in
  `sheet-match.cjs`. Routing:
  - clear match + safe intent (price/size/stock/delivery/faq) -> Gemma drafts,
    ERP guard validates, direct send.
  - ambiguous match -> clarify question (direct).
  - no match -> conversation continues collecting type/colour/size/budget.
  - generic "dam koto / price koto" with no product, image or context ->
    screenshot/photo request, never a guessed price.
  - comment on a product post -> post caption identifies the product; the
    answer goes to the commenter's inbox via private reply, with only a
    short public "check your inbox" confirmation.
  - complaint/payment/order/discount/uncertain -> human handover. Orders are
    never created by AI; existing human-approval order rule is unchanged.
- Sheet answers which sizes exist; live ERP catalog rows answer size stock
  at answer time. Exact stock counts are never quoted.
- Server-side guard (`AiDirectReplyGuard`): allowlisted intent,
  confidence >= 0.85, every number in the reply must exist in ERP/sheet data
  or the customer's own message, clarifying replies must not quote money.
  Blocked sends become handover with the reason recorded.
- Every customer message and page outcome is logged to
  `ai_conversation_memories` (encrypted text). Human corrections via
  `POST /api/v1/bot/ai-conversations/{id}/correction` become learning
  proposals listed by `php artisan ai-sheet:learn`; owner approves alias/FAQ
  additions, then re-imports the sheet. Knowledge-base learning, not model
  retraining.

## Speed (fast path, webhook, image resize)

- Fast path (`fastReply` in `sheet-match.cjs`): generic-price screenshot
  ask, clear-match product price, size list, delivery charge and COD are
  answered deterministically from sheet + live ERP catalog rows with Bangla
  templates — no Gemma call. Tiered/multi-price products, specific-size
  stock questions, image/voice events, complaints, orders and non-COD
  payment never take the fast path. Numbers come only from sheet/FAQ/live
  ERP, so the ERP number validator still applies.
- Webhook trigger: ERP already pushes on every Facebook event
  (`NotifyN8nFacebookEvent`) when `n8n_webhook_url` is set in ERP
  Settings > Automation. Set it to
  `https://n8n.leen.com.bd/webhook/eltiz-facebook-event` (the workflow's
  "ERP push webhook" node path). Payload contains no customer text; n8n
  still claims through the authenticated bot API, and the claim lease makes
  webhook + 5-minute schedule overlap duplicate-safe. Without the setting,
  the workflow runs schedule-only (up to 5 min delay). The optional
  `n8n_webhook_secret` signs the push (`X-Eltiz-Signature`); the workflow
  does not verify it today because the push carries no data and cannot
  trigger a send by itself — claim auth is the real gate.
- Image resize: customer image is downloaded in n8n, resized to max 768px
  (Edit Image node, only if larger, jpeg q80) and sent to Gemma as a data
  URL. Download/resize failures continue with the original FB CDN URL, so
  a missing GraphicsMagick in the n8n container degrades to the old
  behaviour. Vision `max_tokens` is 400.

Expected latency (event claimed -> reply saved/sent):

| Case | Before | After |
| --- | --- | --- |
| Generic price / clear price / size / delivery / COD | schedule wait 0-5 min + Gemma 10-30s | webhook ~seconds + template <1s (schedule fallback still 0-5 min if webhook URL unset) |
| Ambiguous/complex text | schedule + Gemma 10-30s | webhook + Gemma 10-30s |
| Image | schedule + vision up to ~111s (full-size) | webhook + resize + vision, target 15-40s |
| Voice | schedule + Shobdo + Gemma | webhook + Shobdo + Gemma (unchanged model time) |

## Safety gates

- Direct send additionally requires the `facebook:send` bot ability. Without
  it every send decision is blocked to handover, so deploying the code alone
  changes nothing customer-facing.
- Schedule is every 5 minutes (every-minute runs stacked during backlog and
  overloaded the capped Gemma container).

## Deploy steps (owner approved, in order)

1. Merge PR (master auto-deploys; migration runs with deploy - verify).
2. On the server: `php artisan ai-sheet:import` (business id if needed).
3. Enable `facebook:send` ability in ERP Settings > API & Automation.
4. Import `facebook-direct-local.json` in n8n as a new workflow, assign the
   LEEN ERP credential to its ERP HTTP nodes (incl. Read sheet), test with a
   page message + a post comment, then publish it and unpublish the
   draft-review workflow.
5. Meta permissions: Page access token needs `pages_messaging` (inbox +
   private replies), `pages_manage_engagement` / `pages_read_engagement`
   (comment read/reply) and feed webhook subscription; Advanced Access /
   App Review may be required for real customers outside test roles.
   Private reply: one per comment, within 7 days. Messenger free-form
   replies only inside the 24h window (enforced by FacebookReplySender).

## Tests

- `node tests/Feature/sheet-match.test.cjs`
- `php artisan test --filter=AiDirectReplyTest`
