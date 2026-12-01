# Changelog

`build.sh` refuses to build a version without an entry here. The version is the one in
`mps-payments/backend/mps/version.js`.

## 1.0.0

- First release: MPS as a Wix payment provider, a Velo Payment Provider service plugin a merchant adds to their
  own Premium Wix site. Shown to shoppers and in the dashboard as "Powered by MPS", in every language. The
  shopper pays on the MPS-hosted checkout (`createTransaction` answers with its `checkoutUrl` as `redirectUrl`
  and the MPS payment reference as `pluginTransactionId`); EUR only, another currency is declined (3003).
- The API key and the webhook signing secret are read from the site's Secrets Manager (`mps_api_key`,
  `mps_webhook_secret`); the site address entered when connecting builds the webhook URL
  (`/_functions/mpsWebhook`). Connecting proves the key with MPS and names a test key (`mps_test_…`).
- An `Idempotency-Key` per Wix transaction (`wix-<wixTransactionId>`): Wix asking twice opens one payment.
- The signed webhook (`X-Mps-Signature`; ignored while no signing secret is configured) re-reads the payment
  from MPS and reports it with `submitEvent`: approved, declined (3000), buyer canceled (3030), or declined
  for a partial approval (4000). A payment still pending is answered 503 so MPS delivers again.
- Refunds, in full or in parts, from the Wix dashboard through MPS's refund API, with an `Idempotency-Key` per
  Wix refund (`wix-refund-<wixRefundId>`), confirmed to Wix with `submitEvent`. A refund MPS refuses is answered
  with reason code 3022 and MPS's reason.
