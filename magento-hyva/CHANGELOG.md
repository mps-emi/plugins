# Changelog

`build.sh` refuses to build a version without an entry here. The version is the one in
`mps-payments-hyva/composer.json`.

## 1.0.0

- First release: MPS Payments (`mobilepaymentsolutions/module-payments` 1.0 or later) in Hyvä Checkout. MPS
  appears with the other payment methods, shows its description (and a notice while the shop runs on a test
  key), and **Place Order** sends the shopper to the MPS-hosted checkout through the MPS module's own redirect —
  the same payment, return, webhook and scheduled checks as in the Luma checkout. When MPS cannot open the
  payment the order is cancelled and the shopper gets their cart back with a message, as in Luma.
- Dutch, French and English.
- Licensed under OSL-3.0 (`LICENSE` in the module).
