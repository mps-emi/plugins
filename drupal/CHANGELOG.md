# Changelog

`build.sh` refuses to build a version without an entry here. The version is the one in
`commerce_mps/commerce_mps.info.yml` (and `commerce_mps/composer.json`, which must match).

## 1.0.1

- Code tidy-up after review: the return-page outcome check and the gateway filter are written as separate
  guards. No change in behaviour.

## 1.0.0

- First release: MPS as an off-site payment gateway for Drupal Commerce 3 on Drupal 10.3 – 11, PHP 8.1 – 8.5.
  The shopper pays on the MPS-hosted checkout; the order is settled from the payment as MPS reports it, by the
  shopper's return, MPS's signed webhook (`X-Mps-Signature`; ignored while no signing secret is configured) and
  Drupal's cron (10 min, 30 min, 1 h and 6 h after the payment was opened), all through one settlement under the
  order's update lock.
- Connects with an MPS API key (`mps_live_…`, or `mps_test_…` for a test key), checked with MPS when the gateway
  is saved. EUR only; the gateway is not offered for an order in another currency or without an API key.
- An `Idempotency-Key` per attempt to pay an order (`drupal-<order>-<random>`): the payment step loaded twice
  opens one payment; a new attempt after a declined or abandoned payment opens a new one.
- Refunds, in full or in parts, from the order's Payments tab through MPS's refund API, with an
  `Idempotency-Key` per refund. A refund MPS refuses is not recorded, and the message says why.
- Dutch and French translations; English is the source.
