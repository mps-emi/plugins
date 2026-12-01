// The plugin as Wix runs it: the service plugin and http-functions.js are loaded through the Wix module stubs
// (tests/register.mjs), MPS is the fake gateway, and every assertion is on what Wix and MPS were told.
//
//   node --import ./tests/register.mjs --test tests/*.test.mjs
import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { setFetch } from 'wix-fetch';
import { setSecrets } from 'wix-secrets-backend.v2';
import { elevated } from 'wix-auth';
import { events, clearEvents, failNextSubmit } from 'wix-payment-provider-backend';
import * as plugin from '../mps-payments/backend/service-plugins/payment-provider/mps-payments/mps-payments.js';
import { getConfig } from '../mps-payments/backend/service-plugins/payment-provider/mps-payments/mps-payments-config.js';
import { post_mpsWebhook } from '../mps-payments/backend/http-functions.js';
import { sign } from '../mps-payments/backend/mps/signature.js';
import { minorUnits, siteAddress } from '../mps-payments/backend/mps/provider.js';
import { createFakeGateway } from './fake-gateway.mjs';

const TEST_KEY = 'mps_test_abcdefghijklmnop';
const LIVE_KEY = 'mps_live_qrstuvwxyz012345';
const SECRET = 'whsec_test_signing_secret';
const SITE = 'https://www.myshop.be';
const GATEWAY = 'https://fake-gateway.test';

let fake;
let logs;

beforeEach(() => {
  fake = createFakeGateway({ base: GATEWAY });
  setFetch(fake.fetch);
  setSecrets({ mps_api_key: TEST_KEY, mps_webhook_secret: SECRET, mps_gateway_url: GATEWAY });
  clearEvents();
  logs = [];
  for (const level of ['log', 'info', 'warn', 'error']) {
    console[level] = (...args) => logs.push(`${level}: ${args.join(' ')}`);
  }
});

let counter = 0;
function wixOrder({ currency = 'EUR', totalAmount = '1999', language = 'nl' } = {}) {
  counter += 1;
  const id = `6b264d6f-f54e-426a-a8ed-b6f10${String(counter).padStart(7, '0')}`;
  return {
    wixTransactionId: id,
    paymentMethod: 'hostedPage',
    merchantCredentials: { siteUrl: SITE },
    order: {
      _id: `fb591a7c-8471-464a-a64c-181c449b${String(counter).padStart(4, '0')}`,
      description: {
        items: [{ _id: 'item', name: 'Shirt', quantity: 1, price: totalAmount }],
        totalAmount,
        currency,
        buyerInfo: { buyerId: 'buyer', buyerLanguage: language },
      },
      returnUrls: {
        successUrl: `https://cashier-services.wix.com/_api/payment-services-web/redirect/success/${id}`,
        errorUrl: `https://cashier-services.wix.com/_api/payment-services-web/redirect/error/${id}?failureCode=6000`,
        cancelUrl: `https://cashier-services.wix.com/_api/payment-services-web/redirect/cancel/${id}`,
        pendingUrl: `https://cashier-services.wix.com/_api/payment-services-web/redirect/pending/${id}`,
      },
    },
    wixMerchantId: 'ed2bfda6-134e-4cc9-a37f-756c6843e01d',
  };
}

/** MPS's webhook for a payment, signed with a secret, posted to post_mpsWebhook as Wix hands it over. */
async function webhook(paymentReference, { secret = SECRET, eventType = 'payment.received', extra = {}, timestamp = Math.floor(Date.now() / 1000), amount, query } = {}) {
  const payment = fake.payments.get(paymentReference);
  const body = JSON.stringify({ eventType, paymentId: paymentReference, paymentReference, merchantReference: payment?.reference ?? null, amount: payment?.amount, currency: 'EUR', status: 'completed', channel: 'internet', ...extra });
  const callback = new URL(payment?.request.callbackUrl ?? `${SITE}/_functions/mpsWebhook`);
  return post_mpsWebhook({
    body: { text: async () => body },
    headers: { 'x-mps-timestamp': String(timestamp), 'x-mps-signature': sign(secret, body, timestamp), 'x-mps-delivery-id': 'delivery-1' },
    query: query ?? Object.fromEntries(callback.searchParams),
    amount,
  });
}

async function openPayment(options = wixOrder()) {
  const created = await plugin.createTransaction(options);
  assert.ok(created.pluginTransactionId && created.redirectUrl, JSON.stringify(created));
  return { options, created, reference: created.pluginTransactionId };
}

const mpsCalls = (path) => fake.requests.filter((r) => r.path.startsWith(path));

test('the payment method is called Powered by MPS, with one credentials field', () => {
  const config = getConfig();
  assert.equal(config.title, 'Powered by MPS');
  assert.equal(config.paymentMethods[0].hostedPage.title, 'Powered by MPS');
  assert.deepEqual(config.credentialsFields.map((f) => f.simpleField.name), ['siteUrl']);
});

test('connect with a test key: proved with MPS, named a test key, the site address kept as credentials', async () => {
  const account = await plugin.connectAccount({ credentials: { siteUrl: 'https://www.myshop.be/' }, country: 'BE', currency: 'EUR', wixMerchantId: 'm' });
  assert.deepEqual(account, { credentials: { siteUrl: SITE }, accountId: 'mps-test', accountName: 'Powered by MPS (test key)' });
  assert.equal(fake.requests[0].path, '/api/payments/internet/mps-credential-check');
  assert.equal(fake.requests[0].headers.Authorization, `Bearer ${TEST_KEY}`);
  assert.ok(elevated.length >= 1, 'the Secrets Manager is read elevated');
});

test('connect with a live key, and a free site address keeps its path', async () => {
  setSecrets({ mps_api_key: LIVE_KEY, mps_webhook_secret: SECRET, mps_gateway_url: GATEWAY });
  const account = await plugin.connectAccount({ credentials: { siteUrl: 'https://jan.wixsite.com/shop' }, currency: 'EUR' });
  assert.equal(account.accountId, 'mps-live');
  assert.equal(account.accountName, 'Powered by MPS');
  assert.equal(account.credentials.siteUrl, 'https://jan.wixsite.com/shop');
});

test('connect is refused: another currency, no key, no signing secret, a refused key, a bad site address', async () => {
  assert.equal((await plugin.connectAccount({ credentials: { siteUrl: SITE }, currency: 'USD' })).reasonCode, 2009);
  assert.equal((await plugin.connectAccount({ credentials: { siteUrl: 'http://www.myshop.be' }, currency: 'EUR' })).reasonCode, 2002);
  assert.equal((await plugin.connectAccount({ credentials: { siteUrl: 'https://localhost' }, currency: 'EUR' })).reasonCode, 2002);

  setSecrets({ mps_webhook_secret: SECRET, mps_gateway_url: GATEWAY });
  assert.equal((await plugin.connectAccount({ credentials: { siteUrl: SITE }, currency: 'EUR' })).errorCode, 'MPS_API_KEY_MISSING');

  setSecrets({ mps_api_key: TEST_KEY, mps_gateway_url: GATEWAY });
  assert.equal((await plugin.connectAccount({ credentials: { siteUrl: SITE }, currency: 'EUR' })).errorCode, 'MPS_WEBHOOK_SECRET_MISSING');

  setSecrets({ mps_api_key: 'mps_test_revoked_key', mps_webhook_secret: SECRET, mps_gateway_url: GATEWAY });
  const refused = await plugin.connectAccount({ credentials: { siteUrl: SITE }, currency: 'EUR' });
  assert.deepEqual([refused.reasonCode, refused.errorCode], [2004, 'MPS_API_KEY_REFUSED']);
});

test('createTransaction opens an MPS payment for the Wix transaction and sends the shopper to its checkout', async () => {
  const options = wixOrder({ totalAmount: '1999', language: 'nl' });
  const created = await plugin.createTransaction(options);
  const payment = fake.payments.get(created.pluginTransactionId);
  assert.equal(created.redirectUrl, `${GATEWAY}/checkout/${created.pluginTransactionId}`);
  assert.ok(created.pluginTransactionId.startsWith('test-'), 'a test key opens a test payment');

  const [call] = mpsCalls('/api/payments/internet/create');
  assert.equal(call.headers['Idempotency-Key'], `wix-${options.wixTransactionId}`);
  assert.deepEqual(call.body, {
    amount: 1999,
    reference: options.wixTransactionId,
    successUrl: options.order.returnUrls.successUrl,
    failureUrl: options.order.returnUrls.errorUrl,
    cancelUrl: options.order.returnUrls.cancelUrl,
    locale: 'nl',
    callbackUrl: `${SITE}/_functions/mpsWebhook?amount=1999`,
  });
  assert.equal(payment.amount, 1999);
});

test('createTransaction asked twice for one Wix transaction opens one payment (Idempotency-Key)', async () => {
  const options = wixOrder();
  const first = await plugin.createTransaction(options);
  const second = await plugin.createTransaction(options);
  assert.deepEqual(second, first);
  assert.equal(fake.payments.size, 1);
});

test('createTransaction resends once after a 409 (MPS still opening the payment for this key)', async () => {
  fake.failNext(409);
  const created = await plugin.createTransaction(wixOrder());
  assert.ok(created.redirectUrl);
  assert.equal(mpsCalls('/api/payments/internet/create').length, 2);
});

test('createTransaction refuses another currency and amounts MPS cannot take, without calling MPS', async () => {
  const usd = await plugin.createTransaction(wixOrder({ currency: 'USD' }));
  assert.deepEqual([usd.reasonCode, usd.errorCode], [3003, 'CURRENCY_NOT_SUPPORTED']);
  assert.equal((await plugin.createTransaction(wixOrder({ totalAmount: '19.99' }))).reasonCode, 3001);
  assert.equal((await plugin.createTransaction(wixOrder({ totalAmount: '5000001' }))).reasonCode, 3001);
  assert.equal((await plugin.createTransaction(wixOrder({ totalAmount: '0' }))).reasonCode, 3001);
  assert.equal(fake.requests.length, 0);
});

test('createTransaction declines when MPS cannot be reached', async () => {
  fake.failNext(0);
  const declined = await plugin.createTransaction(wixOrder());
  assert.deepEqual([declined.reasonCode, declined.errorCode], [6000, 'MPS_UNAVAILABLE']);
});

test('paid: the signed webhook re-reads the payment and tells Wix it is approved', async () => {
  const { options, reference } = await openPayment();
  fake.settle(reference, 'executed');
  const res = await webhook(reference);
  assert.equal(res.status, 200);
  assert.deepEqual(events, [{ event: { transaction: { wixTransactionId: options.wixTransactionId, pluginTransactionId: reference } } }]);
  assert.equal(mpsCalls(`/api/payments/internet/${reference}`).length, 1, 'the payment was read back from MPS');
});

test('declined: a failed payment is reported declined (3000)', async () => {
  const { options, reference } = await openPayment();
  fake.settle(reference, 'failed');
  assert.equal((await webhook(reference)).status, 200);
  assert.deepEqual(events[0].event.transaction, { wixTransactionId: options.wixTransactionId, pluginTransactionId: reference, reasonCode: 3000, errorCode: 'MPS_PAYMENT_FAILED', errorMessage: 'The payment failed at MPS.' });
});

test('abandoned: the shopper left the checkout, reported as buyer canceled (3030)', async () => {
  const { reference } = await openPayment();
  fake.settle(reference, 'abandoned');
  assert.equal((await webhook(reference)).status, 200);
  assert.deepEqual([events[0].event.transaction.reasonCode, events[0].event.transaction.errorCode], [3030, 'BUYER_CANCELED']);
});

test('repeated webhook: each delivery sends Wix the same event, nothing contradicting it', async () => {
  const { reference } = await openPayment();
  fake.settle(reference, 'executed');
  assert.equal((await webhook(reference)).status, 200);
  assert.equal((await webhook(reference)).status, 200);
  assert.equal(events.length, 2);
  assert.deepEqual(events[1], events[0]);
});

test('still pending: Wix is told nothing and MPS is asked to retry (503)', async () => {
  const { reference } = await openPayment();
  assert.equal((await webhook(reference)).status, 503);
  assert.equal(events.length, 0);
});

test('Wix not taking the event answers 503, so MPS delivers it again', async () => {
  const { reference } = await openPayment();
  fake.settle(reference, 'executed');
  failNextSubmit(new Error('Wix unavailable'));
  assert.equal((await webhook(reference)).status, 503);
  assert.equal((await webhook(reference)).status, 200);
  assert.equal(events.length, 1);
});

test('a partial approval is not reported as paid: declined with 4000', async () => {
  const { reference } = await openPayment(wixOrder({ totalAmount: '1999' }));
  fake.settle(reference, 'executed', 1500);
  assert.equal((await webhook(reference)).status, 200);
  assert.deepEqual([events[0].event.transaction.reasonCode, events[0].event.transaction.errorCode], [4000, 'MPS_PARTIAL_APPROVAL']);
});

test('bad signature, stale timestamp: refused 401, MPS not read, Wix told nothing', async () => {
  const { reference } = await openPayment();
  fake.settle(reference, 'executed');
  const reads = () => mpsCalls(`/api/payments/internet/${reference}`).length;
  assert.equal((await webhook(reference, { secret: 'whsec_wrong' })).status, 401);
  assert.equal((await webhook(reference, { timestamp: Math.floor(Date.now() / 1000) - 301 })).status, 401);
  assert.equal(reads(), 0);
  assert.equal(events.length, 0);
});

test('no signing secret configured: the webhook is ignored (200), nothing read', async () => {
  const { reference } = await openPayment();
  fake.settle(reference, 'executed');
  setSecrets({ mps_api_key: TEST_KEY, mps_gateway_url: GATEWAY });
  assert.equal((await webhook(reference)).status, 200);
  assert.equal(mpsCalls(`/api/payments/internet/${reference}`).length, 0);
  assert.equal(events.length, 0);
});

test('a payment that is not this site\'s (another reference) moves nothing', async () => {
  const { reference } = await openPayment();
  fake.settle(reference, 'executed');
  const res = await webhook(reference, { extra: { merchantReference: 'someone-else' } });
  assert.equal(res.status, 200);
  assert.equal(events.length, 0);
});

test('partial refunds: each accepted, keyed on its wixRefundId, confirmed to Wix; a retried refund is not made twice', async () => {
  const { options, reference } = await openPayment(wixOrder({ totalAmount: '1999' }));
  fake.settle(reference, 'executed');

  const first = { wixTransactionId: options.wixTransactionId, pluginTransactionId: reference, wixRefundId: '4j7lk09d-0ok8-edh5-hj89-000000000001', merchantCredentials: { siteUrl: SITE }, refundAmount: 500, reason: 'REQUESTED_BY_CUSTOMER' };
  const one = await plugin.refundTransaction(first);
  assert.deepEqual(Object.keys(one), ['pluginRefundId']);
  const [call] = mpsCalls(`/api/payments/${reference}/refunds`);
  assert.deepEqual(call.body, { amount: 500, reason: 'requested_by_customer' });
  assert.equal(call.headers['Idempotency-Key'], `wix-refund-${first.wixRefundId}`);
  assert.deepEqual(events.at(-1), { event: { refund: { wixTransactionId: options.wixTransactionId, wixRefundId: first.wixRefundId, pluginRefundId: one.pluginRefundId, amount: '500' } } });

  // Wix retries the same refund: MPS answers with the first one.
  assert.deepEqual(await plugin.refundTransaction(first), one);
  assert.equal(fake.refunds.size, 1);

  // A second partial refund, sent as REST does (a string).
  const two = await plugin.refundTransaction({ ...first, wixRefundId: '4j7lk09d-0ok8-edh5-hj89-000000000002', refundAmount: '1000' });
  assert.notEqual(two.pluginRefundId, one.pluginRefundId);
  assert.equal(fake.payments.get(reference).refundedAmount, 1500);
});

test('refused refunds: more than is left (400), no refund permission (403), a refund MPS failed, not paid yet (409)', async () => {
  const { options, reference } = await openPayment(wixOrder({ totalAmount: '1000' }));
  const base = { wixTransactionId: options.wixTransactionId, pluginTransactionId: reference, refundAmount: 500 };

  const notPaid = await plugin.refundTransaction({ ...base, wixRefundId: 'r-0' });
  assert.deepEqual([notPaid.reasonCode, notPaid.errorCode], [3022, 'MPS_REFUND_BUSY']);

  fake.settle(reference, 'executed');
  const tooMuch = await plugin.refundTransaction({ ...base, wixRefundId: 'r-1', refundAmount: 1001 });
  assert.equal(tooMuch.reasonCode, 3022);
  assert.equal(tooMuch.errorCode, 'MPS_REFUND_INVALID');
  assert.match(tooMuch.errorMessage, /between 1 and 1000 cents/);

  fake.failNext(403);
  const scope = await plugin.refundTransaction({ ...base, wixRefundId: 'r-2' });
  assert.deepEqual([scope.reasonCode, scope.errorCode], [3022, 'MPS_REFUND_NOT_PERMITTED']);
  assert.equal(events.length, 0, 'nothing is confirmed to Wix for a refund MPS never made');

  fake.refundStatus = 'failed';
  const failed = await plugin.refundTransaction({ ...base, wixRefundId: 'r-3' });
  assert.equal(failed.reasonCode, 3022);
  assert.equal(failed.errorCode, 'MPS_REFUND_FAILED');
  assert.ok(fake.refunds.has(failed.pluginRefundId));
  assert.equal(events.at(-1).event.refund.reasonCode, 3022, 'the refusal is confirmed to Wix with its reason');
  assert.equal(fake.payments.get(reference).refundedAmount, 0);
});

test('a refund without an answer is sent again with the same key, and made once', async () => {
  const { options, reference } = await openPayment();
  fake.settle(reference, 'executed');
  fake.failNext(0);
  const refund = await plugin.refundTransaction({ wixTransactionId: options.wixTransactionId, pluginTransactionId: reference, wixRefundId: 'r-retry', refundAmount: 300 });
  assert.ok(refund.pluginRefundId && refund.reasonCode === undefined);
  const calls = mpsCalls(`/api/payments/${reference}/refunds`);
  assert.equal(calls.length, 2);
  assert.equal(calls[0].headers['Idempotency-Key'], calls[1].headers['Idempotency-Key']);
  assert.equal(fake.refunds.size, 1);
});

test('refund webhooks: a refund MPS cancels later is logged for the merchant, Wix is not told', async () => {
  const { reference } = await openPayment();
  fake.settle(reference, 'executed');
  const res = await webhook(reference, { eventType: 'refund.canceled', extra: { status: 'canceled', refundId: 'refund-9' } });
  assert.equal(res.status, 200);
  assert.equal(events.length, 0);
  assert.ok(logs.some((l) => l.startsWith('warn:') && l.includes('refund-9') && l.includes('canceled')));
});

test('test-key mode against a live key: the live key opens live payments', async () => {
  setSecrets({ mps_api_key: LIVE_KEY, mps_webhook_secret: SECRET, mps_gateway_url: GATEWAY });
  const created = await plugin.createTransaction(wixOrder());
  assert.ok(!created.pluginTransactionId.startsWith('test-'));
});

test('the logs never hold the API key, the signing secret or a checkout link', async () => {
  await plugin.connectAccount({ credentials: { siteUrl: SITE }, currency: 'EUR' });
  const { options, created, reference } = await openPayment();
  fake.settle(reference, 'executed');
  await webhook(reference);
  await plugin.refundTransaction({ wixTransactionId: options.wixTransactionId, pluginTransactionId: reference, wixRefundId: 'r-log', refundAmount: 100 });
  await webhook(reference, { secret: 'whsec_wrong' });
  const all = logs.join('\n');
  assert.ok(logs.length > 3);
  for (const secret of [TEST_KEY, SECRET, created.redirectUrl]) {
    assert.ok(!all.includes(secret), `logs contain ${secret.slice(0, 12)}…`);
  }
});

test('amounts and site addresses are read strictly', () => {
  assert.equal(minorUnits('1999'), 1999);
  assert.equal(minorUnits(10000), 10000);
  assert.equal(minorUnits('19.99'), null);
  assert.equal(minorUnits(''), null);
  assert.equal(siteAddress('https://www.myshop.be/?x=1#y'), 'https://www.myshop.be');
  assert.equal(siteAddress('https://user:pw@www.myshop.be'), '');
  assert.equal(siteAddress('https://10.0.0.1'), '');
});
