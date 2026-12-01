# MPS Payments for Hyvä Checkout

A Magento 2 add-on module (`Mps_PaymentsHyva`) that makes the MPS Payments module (`Mps_Payments`,
`../magento`) work in [Hyvä Checkout](https://docs.hyva.io/hyva-checkout/). Merchant-facing install steps are
on the docs site (`src/Mps.Payments.Docs/content/docs/magento.mdx`, *Use Hyvä Checkout*).

`Mps_Payments` draws its checkout part as a Knockout renderer in Magento's (Luma) checkout and, once the order
is placed, sends the browser to `mpspayments/checkout/redirect`. Hyvä Checkout (Magewire + Alpine) loads no
Knockout renderers and places the order itself, through a *Place Order Service* per payment method. Without
this add-on Hyvä Checkout lists MPS (it lists every enabled method) but places the order with its default
service, which sends the shopper to the success page: the order is never sent to MPS and stays in *Pending
Payment* until Magento cancels it.

| Path | What lives there |
|---|---|
| `mps-payments-hyva/` | The module, exactly as it is zipped. |
| `mps-payments-hyva/Model/PlaceOrderService.php` | Hyvä Checkout's Place Order Service for `mps_payments`: the parent places the order, `canRedirect()` is `true`, and `getRedirectUrl()` is `Mps_Payments`' own `mpspayments/checkout/redirect`. |
| `mps-payments-hyva/etc/frontend/di.xml` | Registers it with Hyvä's `PlaceOrderServiceProvider` under the method code. |
| `mps-payments-hyva/view/frontend/layout/hyva_checkout_components.xml`, `templates/component/payment/method/mps-payments.phtml` | What MPS shows once selected in Hyvä Checkout: the method's description and, with a test key, a test-mode notice. |
| `mps-payments-hyva/ViewModel/MethodNotice.php` | The template's data, read through `Mps_Payments`' `ConfigProvider` and `Config::isTestKey()` — the same description the Luma renderer shows. |
| `mps-payments-hyva/i18n/` | nl_NL, nl_BE, fr_FR, fr_BE for the add-on's one string. The description's translations come from `Mps_Payments`. |
| `tests/run.php` | The Place Order Service, the template and the translations, tested without Magento (`tests/magento.php` stands in for the Magento classes). |
| `tests/hyva-checkout-stub/` | **Not Hyvä Checkout.** A stand-in package named `hyva-themes/magento2-hyva-checkout` with only the two classes the add-on touches, written from Hyvä's documentation, for the tests and for `dev/check.sh` without a licence. Never shipped (it is outside the module folder). |
| `build.sh` | Lint, tests, writes `dist/`. |
| `dev/check.sh`, `dev/browser/` | A throwaway Hyvä shop in podman/docker, the browser check, and the settlement checks (below). |

## How it works

1. The shopper picks MPS in Hyvä Checkout. Hyvä stores the method on the quote by itself; the add-on's
   template shows the description (and the test-mode notice). There is nothing to collect, so no Magewire
   component and no evaluation: Place Order is allowed straight away.
2. **Place Order** — Hyvä's `PlaceOrderServiceProvider` finds `Mps\PaymentsHyva\Model\PlaceOrderService` for
   `mps_payments`. Its parent (`AbstractPlaceOrderService::placeOrder`) converts the quote through
   `CartManagementInterface::placeOrder`, which runs `Mps_Payments`' `InitializeCommand` (order in *Pending
   Payment*, Idempotency-Key saved) and records the order as the checkout session's last real order.
3. Hyvä redirects the browser to `getRedirectUrl()`: `mpspayments/checkout/redirect`, the controller the
   Luma renderer also uses. It opens the payment for the session's last order and sends the shopper to the
   MPS checkout — or, when MPS cannot open it, cancels the order, restores the cart and shows *The payment
   could not be started*. The add-on repeats none of that.
4. Return, webhook, scheduled checks and refunds are `Mps_Payments`' own, unchanged (`../magento/README.md`).
   The return lands on `checkout/onepage/success` or, with the cart restored, `checkout/cart`; Hyvä Checkout
   keeps both.

### Hyvä Checkout API the add-on depends on

Checked against Hyvä's docs (*Place Order Service API*, *Payment Integration API*) and against an open-source
Hyvä Checkout add-on that runs in production (`mollie/magento2-hyva-checkout`, OSL-3.0), not against Hyvä
Checkout's own source — it is licensed. Verify these once a licence is available:

| Hyvä Checkout piece | How the add-on uses it |
|---|---|
| `Hyva\Checkout\Model\Magewire\Payment\AbstractPlaceOrderService` | Parent class. Constructor `__construct(Magento\Quote\Api\CartManagementInterface $cartManagement)`; overridden `canRedirect(): bool` and `getRedirectUrl(Magento\Quote\Model\Quote $quote, ?int $orderId = null): string`; inherited `placeOrder()` (order placed through the cart management). |
| `Hyva\Checkout\Model\Magewire\Payment\PlaceOrderServiceProvider` | DI argument `placeOrderServiceList`, item `mps_payments` (`etc/frontend/di.xml`). |
| Layout handle `hyva_checkout_components`, block `checkout.payment.methods` | Child block with `as="mps_payments"` (the method code) renders when MPS is selected. The block receives `method` from Hyvä; the template does not use it. |
| Module `Hyva_Checkout` | `etc/module.xml` sequence. |
| Composer `hyva-themes/magento2-hyva-checkout` `^1.1.13 \|\| ^3.0` | 1.1.13 is where the Place Order Service took its current shape (Evaluation API). The add-on has no Magewire component, so Hyvä Checkout 3 should not need `magento2-hyva-checkout-v1bc` — unverified. |

### Why a separate module, not a guarded part of `Mps_Payments`

`setup:di:compile` compiles every class of every enabled module. A Place Order Service inside `Mps_Payments`
extends a Hyvä class, so on the many shops without Hyvä Checkout the compile — and with it production mode —
would fail, whatever runtime guard surrounded it. Declaring the dependency is also the only honest Composer
metadata: `hyva-themes/magento2-hyva-checkout` is a licensed package, and the Commerce Marketplace installs a
listed extension with its dependencies, which it cannot do for one only Hyvä's private repository serves. So
`Mps_Payments` stays installable everywhere (and on the Marketplace) unchanged, and the add-on is distributed
the way Hyvä compatibility modules are: from our release page, next to the main zip. It is not submitted to the
Commerce Marketplace.

## Requirements

`Mps_Payments` 1.0.0 or later, Hyvä Checkout 1.1.13 or later, Magento 2.4.7 – 2.4.9, PHP 8.1 – 8.5 (as
`Mps_Payments`).

## Build and publish

Like the other plugins: CD - MPS (`deploy_plugins`) mirrors this folder to github.com/mps-emi/plugins as
`magento-hyva/` (`../publish-plugins.sh`, without `dev/`), whose Release workflow releases a new version as
`magento-hyva-v<version>` and `magento-hyva-latest` (`mps-module-payments-hyva.zip`, the address the docs
link to). CI - MPS refuses a pull request that changes `mps-payments-hyva/` without raising the version and its
changelog entry (`../check-plugin-versions.sh`).

```bash
./build.sh      # lint (PHP 8.1 and 8.5), tests, dist/mps-module-payments-hyva-<version>.zip
```

`build.sh` needs `../magento` next to this folder: the tests load the two `Mps_Payments` classes the add-on
reuses. Before releasing: bump `version` in `mps-payments-hyva/composer.json` and add a `## <version>` entry to
`CHANGELOG.md`. When strings change, add them to every file in `mps-payments-hyva/i18n/` (the tests fail
otherwise).

## Run it locally

```bash
(cd ../magento && ./build.sh) && ./build.sh
./dev/check.sh                    # Magento 2.4.9 / PHP 8.4, slot 1: shop on :8111, fake gateway on :9111
KEEP=1 ./dev/check.sh 2.4.8-p5 8.3 2
```

Per run: Magento from `../magento/dev/Containerfile`; the **Hyvä Theme** from its public GitHub repositories
(OSL-3.0) as the storefront theme; both MPS modules installed with Composer from the zips; production mode
(`setup:di:compile` and static content with both modules and Hyvä); `../magento/dev/qa.php catalog`; the browser
(`dev/browser/checkout.mjs`): paid, declined (cart back with the message), abandoned; then `qa.php settle`: the
orders' states, the webhook (signature, replay, settlement) and the return URL, against
`../magento/dev/fake-gateway.php`.

- **With a Hyvä Checkout licence** (`HYVA_CHECKOUT_REPO=https://hyva-themes.repo.packagist.com/<project>/`
  and `HYVA_CHECKOUT_TOKEN=…`): the real Hyvä Checkout is installed and the browser goes through it
  (`CHECKOUT=hyva`). The token reaches Composer inside the container as `COMPOSER_AUTH` only.
- **Without** (the default): `tests/hyva-checkout-stub` stands in for Hyvä Checkout so the add-on installs and
  compiles, the Place Order Service is resolved from the compiled DI and its redirect URL checked, and the
  browser goes through Hyvä's Luma fallback checkout (`Hyva_LumaCheckout`, `CHECKOUT=luma`) — proving the
  Hyvä Theme shop takes MPS payments with the add-on installed, not Hyvä Checkout itself.

The Hyvä Checkout browser path (`payWithHyvaCheckout` in `dev/browser/checkout.mjs`) uses selectors from
Hyvä Checkout's markup as public end-to-end tests drive it; it has not run yet, for want of a licence.

## Configuration Settings

The add-on has no merchant settings of its own: MPS is configured in `Mps_Payments`
(`../magento/README.md`, *Configuration Settings*). The template reads `payment/mps_payments/instructions` and
`payment/mps_payments/api_key` (for the test-mode notice) from there.

| Setting | Source | Type | Required | Default | Description | Example |
|---------|--------|------|----------|---------|-------------|---------|
| `HYVA_CHECKOUT_REPO` | env var for `dev/check.sh` | URL | No | unset (stub + Luma fallback) | Hyvä's private Composer repository for the licensed Hyvä Checkout. With `HYVA_CHECKOUT_TOKEN`, the check installs the real Hyvä Checkout and drives it in the browser. | `https://hyva-themes.repo.packagist.com/<project>/` |
| `HYVA_CHECKOUT_TOKEN` | env var for `dev/check.sh` | string | No | unset | The licence token for that repository; handed to Composer in the container as `COMPOSER_AUTH` (`http-basic`, user `token`), never written to a file. | — |
| `KEEP` | env var for `dev/check.sh` | bool | No | unset | Leave the shop running afterwards (on port 8110 + slot). | `1` |
| `SHOTS` | env var for `dev/check.sh` | path | No | unset | Save the browser's screenshots (and failure screenshots) there. | `$PWD/dist/shots` |
| `SHOP_URL` | env var for `dev/browser/checkout.mjs` | URL | No | `http://localhost:8111` | The shop the browser drives (`dev/check.sh` sets it). | `http://localhost:8112` |
| `CHECKOUT` | env var for `dev/browser/checkout.mjs` | `hyva` \| `luma` | No | `luma` | Which checkout the browser drives: Hyvä Checkout, or Hyvä's Luma fallback (`dev/check.sh` sets it). | `hyva` |
| `CONTAINER_CLI` | env var for `build.sh` and `dev/check.sh` | string | No | `docker`, else `podman` | Container CLI for the lint, the tests and the dev shop. | `podman` |
