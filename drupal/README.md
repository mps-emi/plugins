# Commerce MPS for Drupal Commerce

A Drupal Commerce payment gateway (module `commerce_mps`) that sends the shopper to the MPS-hosted checkout and
settles the order from the payment as the gateway reports it — the same flow and wire contract as the Magento
(`../magento`) and WooCommerce (`../woocommerce`) plugins, in Drupal Commerce's shape. Merchant-facing install steps
are on the docs site (`src/Mps.Payments.Docs/content/docs/drupal.mdx`).

| Path | What lives there |
|---|---|
| `commerce_mps/` | The module, exactly as it is zipped. Plain PHP and YAML — no build step to run it. |
| `commerce_mps/src/Plugin/Commerce/PaymentGateway/Mps.php` | The gateway: an off-site gateway (`OffsitePaymentGatewayBase`) with `SupportsRefundsInterface` and `SupportsNotificationsInterface` — settings and the key check, `onReturn`, `onNotify`, `refundPayment`. |
| `commerce_mps/src/PluginForm/OffsiteRedirect.php` | The payment step: opens the payment and redirects to its `checkoutUrl`. |
| `commerce_mps/src/Settlement.php` | Reads the payment and moves the Commerce payment and the order — the one place either changes; the scheduled checks. |
| `commerce_mps/src/Api.php` | The two internet-payment calls and the refund call, with the API key as the bearer, over Drupal's `http_client`. |
| `commerce_mps/src/Signature.php`, `CallbackUrl.php`, `Outcome.php`, `Notification.php`, `PaymentAttempt.php`, `Schedule.php`, `Refund.php` | The pure rules, with no Drupal dependency (`Signature`, `CallbackUrl` and most of `Notification`, `Outcome`, `Refund` are the Magento module's, re-namespaced). |
| `commerce_mps/src/EventSubscriber/FilterGateways.php` | Hides MPS at checkout for an order not in EUR, or while the gateway has no API key. |
| `commerce_mps/commerce_mps.module` | `hook_cron` (the scheduled checks) and where the translations are found. |
| `commerce_mps/commerce_mps.commerce_log_templates.yml` | The order activity lines (Commerce Log, when it is enabled). |
| `commerce_mps/translations/` | `nl.po`, `fr.po`. English is the source; Drupal imports them when the language is added (`locale`). |
| `tests/run.php` | The pure rules, the gateway calls and the translations' completeness, tested without Drupal (`tests/stubs.php` stands in for the two Guzzle interfaces). |
| `build.sh` | Lint (PHP 8.1 and 8.5), tests, writes `dist/`. |
| `dev/` | A throwaway Drupal 11 / Commerce 3 shop with the module mounted from source (`up.sh`), and the end-to-end check against `fake-gateway.php` (`check.sh`, `browser/`, `qa.php`). |

## How an order is settled

1. **Pay** — Drupal Commerce keeps an order a cart (state *draft*) until it is placed. On the review step the
   shopper clicks **Pay and complete purchase**; the payment step (`OffsiteRedirect`) opens an internet payment —
   `POST /api/payments/internet/create` with `amount` (cents), `reference` (the **order ID**: Commerce numbers an
   order only when it is placed, so the ID is the only number it has while it is paid; by default the order number
   equals it), `successUrl`/`failureUrl` (both Commerce's return page, `/checkout/{order}/payment/return`, told
   apart by `?result=success|failure`) and, when the shop is publicly reachable over HTTPS, `callbackUrl` (the
   gateway's notify URL, `/payment/notify/{gateway}`) — and redirects the browser to the `checkoutUrl`. The opened
   payment is a Commerce payment in state *new*, with the MPS `paymentReference` as its **remote ID**.
   **Idempotency-Key** `drupal-<order ID>-<32 random hex>` per **attempt** (`PaymentAttempt`, order data
   `commerce_mps_attempt`): kept on the order before the call, so the payment step loaded twice, the back button
   or a resend after a 409 (MPS still opening the first; one resend a second later) sends the same key with the
   same body and gets the one payment. Unlike Magento, a Drupal order is paid again after a declined or abandoned
   payment — the cart stays — so that next attempt, like a changed cart total, gets a new key and a new payment.
   The random part keeps two shops on one MPS key apart.
2. **Return, webhook and scheduled check** all call `Settlement::settle`: read
   `GET /api/payments/internet/{paymentReference}` and act on `state`, under the order's update lock
   (`OrderStorage::loadForUpdate` — Commerce's own: the return page takes it, `settleOrder` takes it for the webhook
   and the cron) with the order re-read inside it, so a return and a webhook arriving together move the payment
   once. A payment read back in another currency than EUR, or with a `reference` other than the order ID, moves
   nothing (*left as it is* in the log). Only a Commerce payment still *new* is moved.
   A webhook is only acted on when a **webhook signing secret** is configured and its `X-Mps-Signature`
   (`v1=` HMAC-SHA256 over `{X-Mps-Timestamp}.{raw body}`, five minutes' tolerance, either of two signatures during
   a rotation) matches — otherwise 401. Without a secret the module ignores notifications — 200, nothing read,
   *Webhook ignored: no signing secret configured* in the log. The order is found by the Commerce payment of this
   gateway whose remote ID is the notification's `paymentReference`, and, when the notification carries a
   `merchantReference`, only when that is the payment's order ID.
3. `executed` with the full amount → the Commerce payment *completed*. `executed` with less (a partial approval) →
   completed for the approved amount, so the order's balance shows the shortfall, with an activity note to check
   before shipping. `failed` or `abandoned` → the payment *Authorization (Voided)*. Anything else is pending.
   On the **return**: paid or partial (or pending on the success URL) → checkout completes and Commerce places the
   order; failed, abandoned, or pending on the failure URL → back to the review step with *Your payment was not
   completed*, the cart intact, to pay again. From the **webhook or cron**, a paid order still in checkout is
   placed by the module (checkout step *complete*, the `place` transition — the cart becomes an order, numbered,
   and the receipt goes out); a returning shopper then lands on the complete page. A placed order whose payment
   fails afterwards is canceled where its workflow has a `cancel` transition from its state (the default workflow
   has none from *completed*: the payment is voided and the activity says so).

The scheduled checks (`hook_cron`; each open payment at 10 min, 30 min, 1 h and 6 h after it was opened — order
data `commerce_mps_payments`) are what settle an order on a shop that cannot receive webhooks — localhost, or a
private network — when the shopper closes the tab. Drupal's cron has to run (system cron, or the *Automated Cron*
module on a site with traffic).

The module connects with an **API key** (`mps_live_…`, or `mps_test_…` for a test key), pasted with the webhook
signing secret from the MPS platform (Online › Get started) and sent as `Authorization: Bearer` on every call —
there is no token request and no other credential. Saving the gateway proves the key by reading a payment that
does not exist (MPS answers 404 to a key it accepts; 401/403 refuse the save). The key decides the gateway's mode
(test or live): the mode radios are hidden. A test key: the MPS checkout shows a test-mode banner and accepts only
the MPS test cards — no card is charged, nothing is paid out — while orders still move exactly as live; the save
message says so.

Settings are configuration (`commerce_payment.commerce_payment_gateway.<id>`), so the API key and secret are
exported with `drush config:export` like any Commerce gateway's. Keep them out of the export with a
`settings.php` override (see the table below).

## Refunds

A completed MPS payment offers **Refund** on the order's **Payments** tab, in full or in parts
(`SupportsRefundsInterface::refundPayment`). It calls `POST /api/payments/{paymentReference}/refunds`
(`../../Mps.Payments.Docs/content/docs/refunds.mdx`) for the payment's remote ID (URL-encoded as one path segment)
with `{"amount": <cents>, "reason": "requested_by_customer"}`. The payment is named by the path only. MPS refuses
anything over what is left (Commerce's form refuses it first).

- **Idempotency-Key** `drupal-<paymentReference>-refund-<refunded before, cents>-<amount, cents>`: submitting the
  same refund again after a timeout sends the same key, and MPS answers with the first refund; the next refund
  starts from a higher refunded total and gets its own key. After MPS refused one (`failed` / `canceled`), the same
  key would only return that refusal, so a count of refused attempts (key-value expirable store, a day) numbers the
  next key (`…-2`).
- **Accepted** — `pending` (or a status the module does not know) and `refunded`: the Commerce payment's refunded
  amount grows (*Partially refunded* / *Refunded*), the refund is kept in order data `commerce_mps_refunds`, and the
  message and activity say *being processed* — sent after `cancelableUntil` (UTC) and cancelable in MPS until then.
  Every refund is held 4 hours before it is sent.
- **Refused** — a `PaymentGatewayException`, shown on the form, nothing recorded: `failed` / `canceled`; 400 (with
  MPS's message per field); 401; 403 (the key lacks `payments:refund` — a live key holds it only when MPS granted
  it, a test key always); 404 (test and live keys do not see each other's payments); 409/429 (not paid yet or busy);
  no answer or 5xx (may have been made: submit again, same key).
- Not done here: reading a pending refund back, cancelling it. Both are in the MPS platform.

## Requirements

Drupal 10.3 – 11, Drupal Commerce 3 (`commerce_payment`, `commerce_checkout`), PHP 8.1 – 8.5. The order's currency
must be EUR.

## Build and publish

Releases go through CD - MPS like the other plugins (`../README.md`): published to github.com/mps-emi/plugins,
whose Release workflow releases a new version as `drupal-v<version>` and `drupal-latest` (`commerce_mps.zip`). CI -
MPS refuses a pull request that changes `commerce_mps/` without raising the version and its changelog entry
(`../check-plugin-versions.sh`).

The module is also on Drupal.org: [drupal.org/project/commerce_mps](https://www.drupal.org/project/commerce_mps)
(maintainer account `mobilepaymentsolutions`, source at `git.drupalcode.org/project/commerce_mps`). That is
where merchants get it with `composer require 'drupal/commerce_mps:^1.0'`; Drupal.org's Composer facade names
the package `drupal/commerce_mps` whatever `composer.json` says. CD - MPS does not push there: a new version
reaches Drupal.org by pushing the contents of `commerce_mps/` to that repository, tagging it with the version
(`1.0.1`, no `v`), and creating the release on the project page. Do it after the GitHub release of the same
version, so both carry the same code. The project is not covered by Drupal's security advisory policy (opt-in).

```bash
./build.sh      # what the release runs, to try it locally
```

Before releasing: bump `version` in `commerce_mps/commerce_mps.info.yml` **and** `commerce_mps/composer.json` (the
build refuses a mismatch) and add a `## <version>` entry to `CHANGELOG.md`. When strings change, add them to both
`.po` files (`tests/run.php` fails otherwise).

## Run it locally

```bash
MPS_API_KEY=mps_test_… MPS_WEBHOOK_SECRET=whsec_… ./dev/up.sh https://gateway.mps-emi.dev      # staging
MPS_API_KEY=mps_test_… ./dev/up.sh http://host.containers.internal:<gateway-port>                # local Aspire
./dev/drush.sh cron                                    # the scheduled checks; the container runs no system cron
./dev/drush.sh watchdog:show --type=commerce_mps       # the debug log
./dev/down.sh
```

End to end, against the fake gateway (no MPS involved):

```bash
./dev/check.sh                                         # Drupal 11 / PHP 8.4
podman build -t localhost/mps-drupal:10-php8.1 --build-arg PHP_VERSION=8.1 --build-arg DRUPAL_VERSION=^10.3 dev
IMAGE=localhost/mps-drupal:10-php8.1 ./dev/check.sh 2  # Drupal 10 / PHP 8.1
```

It declines, abandons and then pays one cart in the browser (three attempts, three payments), checks the payment
step loaded twice opens one payment, saves the gateway (the test key named, a wrong key refused), refunds the paid
order in two parts, has a webhook place an order before the shopper returns, and then (`dev/qa.php`) checks the
Idempotency-Keys, the webhook's refusals and the no-secret case, the scheduled check settling a partial approval,
that the debug log holds no secret, and that nothing was logged as an error.

## Configuration Settings

Merchant settings live on the payment gateway: **Commerce › Configuration › Payment gateways › (MPS gateway) ›
Edit**, stored in `commerce_payment.commerce_payment_gateway.<id>` under `configuration`. Any of them can be set in
`settings.php` instead, which keeps it out of the configuration export:
`$config['commerce_payment.commerce_payment_gateway.mps']['configuration']['api_key'] = getenv('MPS_API_KEY');`

| Setting | Source | Type | Required | Default | Description | Example |
|---------|--------|------|----------|---------|-------------|---------|
| `api_key` | gateway settings, or `settings.php` override | string | Yes | — | API key, sent as the bearer on every call — the only credential. Must start `mps_live_` or `mps_test_`; checked with MPS on save (404 = accepted, 401/403 refuse the save). A `mps_test_` key is a test key: MPS test cards only, no card charged, valid until replaced or revoked; it also sets the gateway's mode to `test`. Without it MPS is not offered at checkout. Never logged. | `mps_test_abcdef123456_…` |
| `webhook_secret` | gateway settings, or `settings.php` override | string | No | empty | Signing secret, shown with the key in the MPS platform. When set, notifications are acted on only when `X-Mps-Signature` matches (else 401). When empty, notifications are ignored (200) and orders are settled by the return and the scheduled checks only. | `whsec_…` |
| `gateway_url` | gateway settings (Advanced) | URL | No | `https://gateway.mps-emi.com` | Gateway the module calls for payments and refunds; staging or a local gateway for development. | `https://gateway.mps-emi.dev` |
| `debug` | gateway settings (Advanced) | bool | No | `false` | Log every call and webhook in the site log, channel `commerce_mps` (method, path, status, duration, payment reference, state, Idempotency-Key). Never the API key, secrets, `checkoutUrl` or return URLs. Warnings and errors are logged either way. | `true` |
| `display_label` | gateway settings (Commerce) | string | No | `Powered by MPS` | The gateway's name at checkout, the same in every language. | `Powered by MPS` |
| `mode` | set from `api_key` (radios hidden) | `test` \| `live` | — | from the key | Commerce's gateway mode; marks payments as test payments. | `test` |
| `DRUPAL_PORT` | env var for `dev/up.sh` | int | No | `8088` | Port of the dev shop. | `8090` |
| `POD` | env var for `dev/up.sh`, `dev/down.sh`, `dev/drush.sh` | string | No | `mps-drupal` | Name of the dev shop's pod. | `mps-drupal-qa-1` |
| `IMAGE` | env var for `dev/up.sh`, `dev/check.sh` | string | No | `localhost/mps-drupal:dev` | Shop image to run. | `localhost/mps-drupal:10-php8.1` |
| `MPS_API_KEY` | env var for `dev/up.sh` | string | No | unset (gateway disabled) | API key the dev shop is configured with. | `mps_test_…` |
| `MPS_WEBHOOK_SECRET` | env var for `dev/up.sh` | string | No | unset | Webhook signing secret the dev shop is configured with. | `whsec_…` |
| `FAKE_PORT` | env var for `dev/up.sh` | int | No | unset | Run `dev/fake-gateway.php` in the pod on this port (`dev/check.sh` sets it). | `9101` |
| `KEEP` | env var for `dev/check.sh` | bool | No | unset | Leave the checked shop running afterwards (on port 8100 + slot). | `1` |
| `SHOTS` | env var for `dev/check.sh` | path | No | unset | Save screenshots there. | `$PWD/dist/shots` |
| `PHP_VERSION`, `DRUPAL_VERSION`, `COMMERCE_VERSION` | build args of `dev/Containerfile` | string | No | `8.4`, `^11`, `^3` | The PHP image and the Drupal and Commerce releases the shop is built from. | `8.1`, `^10.3` |
| `FAKE_PUBLIC_URL` | env var for `dev/fake-gateway.php` | URL | No | `http://localhost:9000` | Where the browser reaches the fake gateway; its checkout links start with it. | `http://localhost:9101` |
| `SHOP_URL`, `FAKE_URL`, `WEBHOOK_SECRET` | env vars for `dev/browser/checkout.mjs` | string | No | `http://localhost:8102`, `http://localhost:9102`, unset | The shop and fake gateway as the browser reaches them; with the secret, the webhook-first case runs. | — |
| `CONTAINER_CLI` | env var for `build.sh` and `dev/*.sh` | string | No | `docker`, else `podman` | Container CLI for the lint, the tests and the dev shop. | `podman` |
