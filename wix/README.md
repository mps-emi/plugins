# MPS for Wix (Payment Provider service plugin)

MPS as a payment provider on a merchant's **own Premium Wix site**: a Velo *Payment Provider service plugin*
the merchant copies into the site. The shopper pays on the MPS-hosted checkout; the order is settled from the
payment as MPS reports it — the same wire contract as the Drupal module (`../drupal/commerce_mps`), in Wix's
shape. Merchant-facing install steps are on the docs site (`src/Mps.Payments.Docs/content/docs/wix.mdx`).

Becoming an official Wix PSP (the REST *Payment Service Provider service plugin* / an App Market app) needs
Wix's approval and is a separate track (decision Jan, 2026-11-26). The MPS logic is in plain modules
(`backend/mps/*.js`) with the Wix modules passed in, so it moves unchanged into a Wix CLI app's
payment-provider extension; only `wix.js` and the two glue files are Velo-specific.

| Path | What lives there |
|---|---|
| `mps-payments/` | What is zipped: the site's `backend/` exactly as the Wix code panel shows it. |
| `mps-payments/backend/service-plugins/payment-provider/mps-payments/mps-payments-config.js` | `getConfig()`: title and the hosted-page method **Powered by MPS**, one credentials field (`siteUrl`). |
| `mps-payments/backend/service-plugins/payment-provider/mps-payments/mps-payments.js` | `connectAccount`, `createTransaction`, `refundTransaction` — one line each, into `provider.js`. |
| `mps-payments/backend/http-functions.js` | `post_mpsWebhook` → `https://<site>/_functions/mpsWebhook`. |
| `mps-payments/backend/mps/provider.js` | Everything the plugin decides: connect, open, refund, the webhook. Wix modules injected. |
| `mps-payments/backend/mps/api.js`, `signature.js`, `outcome.js`, `refund.js` | The MPS calls and pure rules (ports of the Drupal module's `Api`, `Signature`, `Outcome`, `Refund`). |
| `mps-payments/backend/mps/wix.js` | The only file importing Wix modules: `wix-fetch`, `wix-secrets-backend.v2` (+ `wix-auth` `elevate`), `wix-payment-provider-backend`. |
| `mps-payments/backend/mps/version.js` | The version — the one place `build.sh`, `check-plugin-versions.sh` and the release read it. |
| `tests/` | `node:test` suite; `register.mjs`/`loader.mjs` map `wix-*` to `tests/stubs/` and Velo's `backend/…` imports to `mps-payments/backend/`; `fake-gateway.mjs` is an in-process (and HTTP) fake of the MPS API. |
| `dev/fake-run.mjs` | Paid, declined, abandoned, partial and refused refund against the fake gateway over HTTP. |
| `dev/staging-run.mjs` | The real flow against staging with a test key and Playwright (below). |
| `build.sh` | Syntax check, tests, `dist/mps-payments-wix-<version>.zip` (+ `mps-payments-wix.zip`). Node 20.6+ and zip; no container, no npm install. |
| `package.json` | Not shipped: only `"type": "module"` so Node reads the files as ES modules, as Wix does. |

## The Wix contract, as the docs give it

Taken from Wix's documentation (2026-11-26), not from memory:

- Tutorial (file layout, `getConfig`, the three functions, deploy steps, HTTP endpoints with `submitEvent`):
  https://dev.wix.com/docs/develop-websites/articles/code-tutorials/wix-pay/tutorial-payment-provider-service-plugin.md
- Reference: [introduction](https://dev.wix.com/docs/velo/events-service-plugins/payments/service-plugins/wix-payments/payment-provider/introduction.md),
  [getConfig](https://dev.wix.com/docs/velo/events-service-plugins/payments/service-plugins/wix-payments/payment-provider/get-config.md),
  [connectAccount](https://dev.wix.com/docs/velo/events-service-plugins/payments/service-plugins/wix-payments/payment-provider/connect-account.md),
  [createTransaction](https://dev.wix.com/docs/velo/events-service-plugins/payments/service-plugins/wix-payments/payment-provider/create-transaction.md),
  [refundTransaction](https://dev.wix.com/docs/velo/events-service-plugins/payments/service-plugins/wix-payments/payment-provider/refund-transaction.md),
  [reason codes](https://dev.wix.com/docs/velo/events-service-plugins/payments/service-plugins/wix-payments/payment-provider/reason-codes.md),
  [submitEvent](https://dev.wix.com/docs/velo/apis/wix-payment-provider-backend/submit-event.md).
- The REST PSP spec the Velo plugin mirrors, for what the Velo pages leave out (units, idempotency, refund
  flow): [create-transaction](https://dev.wix.com/docs/api-reference/business-management/payments/payment-service-provider-service-plugin/transactions/create-transaction.md)
  (`totalAmount` "in a currency's smallest unit", `returnUrls` success/error/cancel/pending),
  [refund-transaction](https://dev.wix.com/docs/api-reference/business-management/payments/payment-service-provider-service-plugin/refunds/refund-transaction.md)
  (`refundAmount` in minor units), [processing-payments](https://dev.wix.com/docs/api-reference/business-management/payments/payment-service-provider-service-plugin/processing-payments.md)
  (idempotent per `wixTransactionId`; never a contradicting or pending event after a final one),
  [processing-refunds](https://dev.wix.com/docs/api-reference/business-management/payments/payment-service-provider-service-plugin/processing-refunds.md)
  (refunds are synchronous: an answer without `reasonCode` is a refund made; confirm with `submitEvent` carrying
  `wixRefundId`; idempotent per `wixRefundId`), [sample-refund-flows](https://dev.wix.com/docs/api-reference/business-management/payments/payment-service-provider-service-plugin/sample-refund-flows.md).
- Velo modules: [wix-http-functions post](https://dev.wix.com/docs/velo/velo-only-apis/wix-http-functions/post.md)
  (URL `https://www.<domain>/_functions/<name>`, `request.body.text()`, `response()`),
  [write an HTTP function](https://dev.wix.com/docs/develop-websites/articles/coding-with-velo/integrations/exposing-services/write-an-http-function.md),
  [wix-fetch](https://dev.wix.com/docs/velo/apis/wix-fetch/fetch.md),
  [Secrets getSecretValue (v2)](https://dev.wix.com/docs/velo/apis/wix-secrets-backend-v2/secrets/get-secret-value.md)
  ([v1 getSecret](https://dev.wix.com/docs/velo/apis/wix-secrets-backend/get-secret.md) is deprecated since 2025-09-07),
  [Secrets Manager names](https://dev.wix.com/docs/develop-websites/articles/workspace-tools/developer-tools/secrets-manager/manage-secrets-in-the-secrets-manager.md).

## How a payment goes

1. **Connect** (`connectAccount`, the merchant's **Connect** in Accept Payments). Refuses a non-EUR site (2009),
   a site address that is not public https (2002), a missing/odd `mps_api_key` or a missing `mps_webhook_secret`
   (2004), a key MPS refuses (2004, proved by reading `mps-credential-check`: 404 = accepted). Returns
   `credentials: { siteUrl }`, `accountId` `mps-test`/`mps-live`, `accountName` *Powered by MPS (test key)*.
2. **Open** (`createTransaction`, the shopper's **Place Order**). EUR only (else 3003); `totalAmount` is an
   integer string of cents (anything else, or outside 1 … 5,000,000, is 3001 — a decimal is refused, never
   rounded). `POST /api/payments/internet/create` with `amount`, `reference` = `wixTransactionId`,
   `successUrl` = `returnUrls.successUrl`, `failureUrl` = `errorUrl`, `cancelUrl`, `locale` (buyer language
   en/nl/fr), `callbackUrl` = `<siteUrl>/_functions/mpsWebhook?amount=<cents>`; `Idempotency-Key`
   `wix-<wixTransactionId>`, one resend after a 409. Answers `{ pluginTransactionId: paymentReference,
   redirectUrl: checkoutUrl }`.
3. **Settle** (`post_mpsWebhook`). No `mps_webhook_secret` → 200, ignored. Bad `X-Mps-Signature`/stale
   timestamp → 401. Otherwise `GET /api/payments/internet/{paymentReference}`; the `wixTransactionId` is the
   payment's `reference` as MPS reads it back (and must equal the webhook's `merchantReference`); non-EUR → 200,
   nothing. `executed` (≥ the `amount` in the callback URL) → `submitEvent` approved; `executed` for less → declined
   4000 *MPS_PARTIAL_APPROVAL* (Wix takes 5012 only when it asked for partial auth); `failed` → 3000;
   `abandoned` → 3030 *BUYER_CANCELED*; pending/unknown → 503, nothing sent (MPS retries). Read failure or
   `submitEvent` failure → 503. A repeat reads the same final state and sends the same event.
4. **Refund** (`refundTransaction`, the dashboard's refund). `POST /api/payments/{pluginTransactionId}/refunds`
   `{ amount, reason: "requested_by_customer" }`, `Idempotency-Key` `wix-refund-<wixRefundId>` (Wix reuses the
   id on a retry and gives each partial refund a new one), one resend with the same key on no answer/5xx.
   `pending`/`refunded` → `{ pluginRefundId: refundId }`; `failed`/`canceled` → 3022 with the reason; HTTP
   400/401/403/404/409/429 → 3022 with the Drupal module's messages; no answer → 6000. Every refund MPS made is
   confirmed with `submitEvent({ refund: { wixTransactionId, wixRefundId, pluginRefundId, amount } })` before
   answering. MPS's own `refund.*` webhooks are only logged (a later cancel in MPS is a warning for the merchant).

### Why the Secrets Manager, and why a site-address field

- Wix hands `merchantCredentials` to `createTransaction` and `refundTransaction` only; an HTTP function (the
  webhook) gets the request and nothing else. The webhook must read the payment back with the API key, so the key
  (and the signing secret) live in the Secrets Manager, read with `wix-secrets-backend.v2` `getSecretValue`,
  elevated as Wix's examples do.
- `getConfig` must declare at least one credentials field, and `createTransaction` is not told the site's
  address, which the `callbackUrl` needs. So the one field is `siteUrl`, entered on Connect.
- Wix's return URLs are Wix's own (`cashier-services.wix.com`); the plugin never sees the shopper come back, and
  Velo has no cron the plugin could use without storage. The signed webhook is therefore the only way an order
  becomes paid, and connecting without `mps_webhook_secret` is refused. A browser return hop through an HTTP
  function was ruled out: Wix states HTTP functions are for server-to-server calls.

## Validation

```bash
./build.sh                                                     # syntax, 26 tests, zip
node --import ./tests/register.mjs dev/fake-run.mjs            # fake gateway over HTTP
node --import ./tests/register.mjs dev/staging-run.mjs --key-file <file with MPS_API_KEY=mps_test_…>
```

`staging-run.mjs` uses staging (`--gateway`, default `https://gateway.mps-emi.dev`) and the e2e folder's
Playwright (`--e2e`): connect (key proved), createTransaction twice (one payment), a webhook before payment (503),
pay with the Visa *Approved* test card, the signed webhook re-reads `executed` → approved `submitEvent`, a repeated
webhook, a €3.00 partial refund (accepted, pending) and its retry (same refund), then a second order paid with the
*Declined* test card → 3000. Screenshots in `dist/staging-shots/`. The key is never printed; MPS's real webhook
cannot reach a laptop, so the run signs the body itself with a throwaway signing secret (`dev/webhook.mjs`).

### Not validated without a real Premium Wix site

- That Wix loads the files as laid out: the service-plugin folder name, Velo resolving `backend/mps/wix.js`,
  and `wix-secrets-backend.v2` + `wix-auth` `elevate` working inside a service plugin and an HTTP function.
- The real shapes Wix sends: `totalAmount`/`refundAmount` as minor units (from the REST spec; the Velo examples
  agree), `merchantCredentials.siteUrl` coming back from `connectAccount`, `buyerLanguage`.
- That the redirect to the MPS checkout and the return to Wix's `successUrl`/`errorUrl`/`cancelUrl` show the
  right Wix pages, and that Wix marks the order paid/declined on our `submitEvent`.
- That a refund `submitEvent` sent *before* `refundTransaction` answers is accepted (Wix's docs say "right after";
  Velo runs nothing after a function returns). If Wix rejects it, the refund still stands from the synchronous
  answer, and the warning shows in Logs.
- MPS's real webhook reaching `/_functions/mpsWebhook` (headers' case as Velo hands them over, query `amount`
  kept), and the `[MPS]` lines in Wix Logs.
- What Wix does with a payment that stays pending: MPS sends no webhook for a failed or abandoned payment, so
  such an order relies on Wix's own handling of the shopper's return on the error/cancel URL.

## Build and publish

Released through CD - MPS like the other plugins (`../README.md`): mirrored to github.com/mps-emi/plugins,
released as `wix-v<version>` and `wix-latest` (`mps-payments-wix.zip`). CI - MPS refuses a change to
`mps-payments/` without a higher `VERSION` in `backend/mps/version.js` and its `## <version>` entry in
`CHANGELOG.md`. Changes to `tests/`, `dev/` and this README need no bump.

## Configuration Settings

| Setting | Source | Type | Required | Default | Description | Example |
|---------|--------|------|----------|---------|-------------|---------|
| `mps_api_key` | Wix Secrets Manager | string | Yes | — | The MPS API key, sent as `Authorization: Bearer` on every call. `mps_test_…` is a test key (test cards only, nothing charged); connecting is refused without it. | `mps_test_…` |
| `mps_webhook_secret` | Wix Secrets Manager | string | Yes (to connect) | — | The key's webhook signing secret: `X-Mps-Signature` is checked with it (5 min tolerance). While absent, webhooks are answered 200 and ignored. | `whsec_…` |
| `mps_gateway_url` | Wix Secrets Manager | URL | No | `https://gateway.mps-emi.com` | The MPS gateway. Set only when MPS asks (staging: `https://gateway.mps-emi.dev`). | `https://gateway.mps-emi.dev` |
| `siteUrl` | Wix dashboard, Accept Payments › Powered by MPS › Connect (credentials field) | URL (https) | Yes | — | The site's public address; the webhook URL `<siteUrl>/_functions/mpsWebhook` sent as `callbackUrl` is built from it. Path kept for free Wix addresses. | `https://www.myshop.be` |
| `--key-file` | arg of `dev/staging-run.mjs` | path | Yes (dev only) | — | File holding `MPS_API_KEY=mps_test_…` for the staging run; a live key is refused. | `~/staging-test-key.env` |
| `--gateway` | arg of `dev/staging-run.mjs` | URL | No | `https://gateway.mps-emi.dev` | Gateway the staging run calls. | `https://gateway.mps-emi.dev` |
| `--e2e` | arg of `dev/staging-run.mjs` | path | No | `/Users/jti/dev/mps/MPS/e2e` | Folder whose `node_modules` has Playwright. | `../../../e2e` |
| `--shots` | arg of `dev/staging-run.mjs` | path | No | `dist/staging-shots/` | Where the run's screenshots go. | `/tmp/shots` |
