# MPS Payments plugins

Shop plugins that add MPS Payments to an online store: the shopper pays on the MPS-hosted checkout and
the order is settled from the payment as MPS reports it.

| Plugin | Platform | Download | License |
|---|---|---|---|
| [WooCommerce](#woocommerce) | WordPress 6.4+, WooCommerce 8.3+, PHP 7.4+ | [`mps-payments.zip`](https://github.com/mps-emi/plugins/releases/download/woocommerce-latest/mps-payments.zip) | GPL-2.0-or-later |
| [Magento](#magento) | Magento Open Source / Adobe Commerce / Mage-OS 2.4.7 – 2.4.9, PHP 8.1 – 8.5 | [`mps-module-payments.zip`](https://github.com/mps-emi/plugins/releases/download/magento-latest/mps-module-payments.zip) | OSL-3.0 |
| [Magento: Hyvä Checkout add-on](#magento-hyvä-checkout) | The Magento module above, with Hyvä Checkout 1.1.13+ | [`mps-module-payments-hyva.zip`](https://github.com/mps-emi/plugins/releases/download/magento-hyva-latest/mps-module-payments-hyva.zip) | OSL-3.0 |
| [PrestaShop](#prestashop) | PrestaShop 8 – 9, with the PHP `curl` extension | [`mpspayments.zip`](https://github.com/mps-emi/plugins/releases/download/prestashop-latest/mpspayments.zip) | AFL-3.0 |
| [Odoo](#odoo) | Odoo 20, Community or Enterprise, self-hosted or Odoo.sh | [`payment_mps.zip`](https://github.com/mps-emi/plugins/releases/download/odoo-latest/payment_mps.zip) | LGPL-3 |
| [Drupal Commerce](#drupal-commerce) | Drupal 10.3 – 11, Drupal Commerce 3, PHP 8.1+ | [`commerce_mps.zip`](https://github.com/mps-emi/plugins/releases/download/drupal-latest/commerce_mps.zip) | GPL-2.0-or-later |
| [Wix](#wix) | A Premium Wix site (Velo), EUR | [`mps-payments-wix.zip`](https://github.com/mps-emi/plugins/releases/download/wix-latest/mps-payments-wix.zip) | not set yet |

Each download link always gives the newest version. Earlier versions, with what changed in each, are in
the [releases](https://github.com/mps-emi/plugins/releases): `<plugin>-v<version>`. To hear about a new
version, watch this repository's releases (**Watch › Custom › Releases**).

## Before you start

- The shop's currency is **EUR**; MPS is not offered at checkout in another currency.
- You need a **client ID, client secret and webhook signing secret** from the MPS platform, under
  **Online › Get started**. Start with a test key (its client ID starts with `test_`): no card is charged,
  and orders still move through paid or failed exactly as they will live. Replace it with your live key
  when you are ready.

Every plugin checks the key with MPS when you save its settings, and says what MPS refused if it does not
accept it.

## WooCommerce

1. In WordPress, open **Plugins › Add New › Upload Plugin**, choose `mps-payments.zip`, click
   **Install Now**, then **Activate**.
2. Open **WooCommerce › Settings › Payments** and click **MPS Payments**.
3. Paste the **Client ID**, **Client secret** and **Webhook signing secret**, tick **Enable**, and click
   **Save changes**.

Both the block checkout and the classic checkout work.

**Update:** upload the new zip the same way; WordPress offers **Replace current with uploaded** and keeps
your settings.

## Magento

Both ways need shell access to the server.

From the zip, into `app/code`:

```bash
mkdir -p app/code/Mps/Payments
unzip mps-module-payments.zip -d app/code/Mps/Payments
bin/magento module:enable Mps_Payments
bin/magento setup:upgrade
bin/magento setup:di:compile                # in production mode
bin/magento setup:static-content:deploy     # in production mode
bin/magento cache:flush
```

Or with Composer, using the zip as an artifact repository (put it in a folder of its own):

```bash
composer config repositories.mps artifact /path/to/folder-with-the-zip
composer require mobilepaymentsolutions/module-payments
bin/magento setup:upgrade
```

Then, in the admin:

1. Open **Stores › Configuration › Sales › Payment Methods** and expand **MPS Payments**.
2. Paste the **Client ID**, **Client secret** and **Webhook signing secret**, set **Enabled** to **Yes**,
   and click **Save Config**.

Magento's cron has to be running, as for any production shop.

**Update:** unzip the new zip over `app/code/Mps/Payments`, or put it in the artifact folder and run
`composer update mobilepaymentsolutions/module-payments`; then `bin/magento setup:upgrade`.

### Magento: Hyvä Checkout

A shop on Hyvä Checkout also installs the add-on, after the module: Hyvä Checkout does not draw Magento's own
checkout, and without the add-on a shopper who picks MPS there is never sent to the MPS checkout. A shop on
the Hyvä theme that keeps Magento's checkout (Hyvä's Luma checkout fallback) needs only the module.

```bash
mkdir -p app/code/Mps/PaymentsHyva
unzip mps-module-payments-hyva.zip -d app/code/Mps/PaymentsHyva
bin/magento module:enable Mps_PaymentsHyva
bin/magento setup:upgrade
```

Or with Composer: put the zip in the same artifact folder as the module's and run
`composer require mobilepaymentsolutions/module-payments-hyva`. It has no settings of its own.

## PrestaShop

1. In the back office, open **Modules › Module Manager**, click **Upload a module**, and drop
   `mpspayments.zip` on it. PrestaShop installs it straight away.
2. Click **Configure** on **MPS Payments**.
3. Paste the **Client ID**, **Client secret** and **Webhook signing secret** and click **Save**.
4. Copy the address under **Scheduled checks** and have it called every 5 minutes, with a crontab line on
   your server or PrestaShop's **Cron tasks manager** module. PrestaShop has no scheduler of its own; the
   checks are the safety net for a shopper who closes the tab on a shop MPS cannot notify.

   ```bash
   */5 * * * * curl -fsS "https://<your-shop>/module/mpspayments/cron?token=…" >/dev/null
   ```

**Update:** upload the new zip the same way. PrestaShop sees it is a newer version, upgrades it, and keeps
your settings.

## Odoo

Not on Odoo Online: the odoo.com SaaS does not allow uploading addons.

1. Unzip `payment_mps.zip` into a folder on your Odoo server's addons path (on Odoo.sh, commit the
   `payment_mps` folder to your repository) and restart Odoo.
2. Turn on developer mode, open **Apps**, click **Update Apps List**, search for **MPS** and click
   **Activate**.
3. Open **Invoicing › Configuration › Payment Providers** (or **Website › Configuration › Payment
   Providers**) and click **MPS**.
4. On the **Configuration** tab, paste the **Client ID** and **Client Secret**, and under **Advanced** the
   **Webhook Signing Secret**. Click **Publish** so the provider is offered at checkout, and save.

**Update:** replace the `payment_mps` folder with the one from the new zip, restart Odoo, and click
**Upgrade** on the MPS app in **Apps**.

## Drupal Commerce

Needs shell access to the server, and Drupal's cron running.

1. Install it from [Drupal.org](https://www.drupal.org/project/commerce_mps) with Composer:

   ```bash
   composer require 'drupal/commerce_mps:^1.0'
   ```

   Without Composer, unzip `commerce_mps.zip` into `web/modules/custom` (it holds the folder `commerce_mps`).

2. Enable it: `drush pm:install commerce_mps`, or **Extend**, tick **Commerce MPS**, **Install**.
3. Open **Commerce › Configuration › Payment gateways › Add payment gateway**, choose **Powered by MPS**, paste the
   **API key** and the **Webhook signing secret**, and click **Save**.

**Update:** `composer update drupal/commerce_mps` (or unzip the new zip over `web/modules/custom/commerce_mps`),
then run `drush updatedb` and `drush cache:rebuild`.

## Wix

A Velo Payment Provider service plugin for your own Premium Wix site; full steps on
[docs.mps-emi.com/wix](https://docs.mps-emi.com/wix).

1. In the editor's code panel, add a **Payment** service plugin named `mps-payments`, and replace its two files
   with the zip's `backend/service-plugins/payment-provider/mps-payments/` files.
2. Add the zip's `backend/mps/` folder and `backend/http-functions.js` under **Backend** (merge
   `post_mpsWebhook` into an existing `http-functions.js`).
3. In **Developer Tools › Secrets Manager**, add `mps_api_key` and `mps_webhook_secret`; publish the site.
4. In **Settings › Accept Payments › See More Payment Options**, connect **Powered by MPS** with your site's address.

**Update:** replace each file's content with the new zip's, then publish.

## Not supported yet

- Refunds from the shop: refund the payment through MPS.
- Currencies other than EUR.

## About this repository

Each folder holds a plugin's source; `./build.sh` in it lints, tests and builds the zip into `dist/` (it
needs docker or podman, and zip; Wix needs Node.js 20.6+ and zip instead). A push to `main` releases every plugin whose version has no release
yet, and points `<plugin>-latest` at it. A new Odoo release is also pushed to the branch `20.0`, which holds only
the `payment_mps` module: the branch the Odoo Apps Store lists it from.
