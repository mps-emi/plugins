// MPS as a Wix payment provider: what connectAccount, createTransaction and refundTransaction answer, and what the
// webhook tells Wix. Plain JavaScript: the Wix modules (fetch, the Secrets Manager, submitEvent) are passed in by
// wix.js, so this file moves unchanged into a Wix CLI app's payment-provider extension, and the tests run it in Node.
//
// The Wix contract (Payment Provider service plugin):
//   https://dev.wix.com/docs/velo/events-service-plugins/payments/service-plugins/wix-payments/payment-provider/introduction.md
// The MPS contract is the Drupal module's (drupal/commerce_mps): same calls, keys, states and signature.
import { createApi, DEFAULT_GATEWAY_URL, GatewayError } from './api.js';
import { isValid } from './signature.js';
import { outcomeOf, transactionEvent, PENDING as OUTCOME_PENDING } from './outcome.js';
import * as Refund from './refund.js';

/** What shoppers and the Wix dashboard see, the same in every language. */
export const TITLE = 'Powered by MPS';

/** The Secrets Manager names the plugin reads. */
export const SECRET_API_KEY = 'mps_api_key';
export const SECRET_WEBHOOK = 'mps_webhook_secret';
export const SECRET_GATEWAY_URL = 'mps_gateway_url';

/** Where MPS posts its webhooks on the site: post_mpsWebhook in backend/http-functions.js. */
export const WEBHOOK_PATH = '/_functions/mpsWebhook';

/** The most MPS takes for one internet payment, in cents (EUR 50,000). */
const MAX_AMOUNT = 5_000_000;

/** What MPS accepts as an order reference: at most 64 of A-Z, a-z, 0-9, space and . _ : / # + - */
const REFERENCE = /^[A-Za-z0-9 ._:/#+-]{1,64}$/;

/** The checkout's languages. */
const LOCALES = ['en', 'nl', 'fr'];

/**
 * @param {object}   deps
 * @param {Function} deps.fetch        fetch(url, init), as wix-fetch has it.
 * @param {Function} deps.getSecret    getSecret(name) → the secret's value; may throw for a secret that is not there.
 * @param {Function} deps.submitEvent  submitEvent(request), as wix-payment-provider-backend has it.
 * @param {Function} [deps.now]        The current time, in milliseconds.
 * @param {Function} [deps.log]        log(level, message): Wix Logs. Never the API key, a secret or a checkoutUrl.
 * @param {Function} [deps.sleep]      sleep(ms).
 */
export function createProvider({ fetch, getSecret, submitEvent, now = () => Date.now(), log = consoleLog, sleep }) {
  async function secret(name) {
    try {
      const value = await getSecret(name);
      const text = typeof value === 'string' ? value : value?.value;
      return typeof text === 'string' ? text.trim() : '';
    } catch {
      return '';
    }
  }

  async function settings() {
    const [apiKey, webhookSecret, gatewayUrl] = await Promise.all([secret(SECRET_API_KEY), secret(SECRET_WEBHOOK), secret(SECRET_GATEWAY_URL)]);
    return { apiKey, webhookSecret, gatewayUrl: (gatewayUrl || DEFAULT_GATEWAY_URL).replace(/\/+$/, '') };
  }

  async function api() {
    const { apiKey, gatewayUrl } = await settings();
    return createApi({ fetch, gatewayUrl, apiKey, log, sleep });
  }

  return {
    /**
     * The merchant clicked Connect in Accept Payments. The site address they entered is checked and kept as the
     * account's credentials (Wix hands it to createTransaction, where the webhook URL is built from it); the API
     * key and the signing secret are read from the Secrets Manager and the key is proved with MPS.
     */
    async connectAccount(options) {
      const currency = options?.currency;
      if (currency && currency !== 'EUR') {
        return failure(2009, 'CURRENCY_NOT_SUPPORTED', `MPS takes payments in EUR only, and this site's currency is ${currency}.`);
      }
      const siteUrl = siteAddress(options?.credentials?.siteUrl);
      if (!siteUrl) {
        return failure(2002, 'SITE_URL_INVALID', 'Enter the site address as it opens in a browser, starting with https:// (for example https://www.myshop.be).');
      }
      const { apiKey, webhookSecret, gatewayUrl } = await settings();
      if (!/^mps_(live|test)_\S+$/.test(apiKey)) {
        return failure(2004, 'MPS_API_KEY_MISSING', `Save your MPS API key in the Secrets Manager as ${SECRET_API_KEY}. It starts with mps_live_ or mps_test_.`);
      }
      if (!webhookSecret) {
        return failure(2004, 'MPS_WEBHOOK_SECRET_MISSING', `Save your MPS webhook signing secret (whsec_…) in the Secrets Manager as ${SECRET_WEBHOOK}. Wix learns that an order is paid only from MPS's signed webhook.`);
      }
      try {
        await createApi({ fetch, gatewayUrl, apiKey, log, sleep }).verifyCredentials();
      } catch (e) {
        if (e instanceof GatewayError && (e.status === 401 || e.status === 403)) {
          return failure(2004, 'MPS_API_KEY_REFUSED', `MPS refused the API key (${e.status}). Create a new key in the MPS platform and save it as ${SECRET_API_KEY}.`);
        }
        return failure(2005, 'MPS_UNREACHABLE', 'MPS could not be reached to check the API key. Try again in a moment.');
      }
      const test = isTestKey(apiKey);
      log('info', `Connected with a ${test ? 'test' : 'live'} key; webhooks at ${siteUrl}${WEBHOOK_PATH}`);
      return {
        credentials: { siteUrl },
        accountId: test ? 'mps-test' : 'mps-live',
        accountName: test ? `${TITLE} (test key)` : TITLE,
      };
    },

    /**
     * The shopper placed the order. Opens an MPS internet payment and sends the shopper to its checkout.
     *
     * The reference is the wixTransactionId, which the webhook reads back from MPS to tell Wix which payment it is
     * about; the Idempotency-Key is made of it too, so Wix asking again for the same transaction gets the payment
     * MPS opened the first time (Wix requires createTransaction to be idempotent per wixTransactionId).
     */
    async createTransaction(options) {
      const wixTransactionId = String(options?.wixTransactionId ?? '');
      const order = options?.order ?? {};
      const description = order.description ?? {};
      const decline = (reasonCode, errorCode, errorMessage) => ({ pluginTransactionId: wixTransactionId, reasonCode, errorCode, errorMessage });

      if (description.currency !== 'EUR') {
        return decline(3003, 'CURRENCY_NOT_SUPPORTED', `MPS takes payments in EUR only, not ${description.currency || 'an order without a currency'}.`);
      }
      // Wix sends amounts as a string in the currency's minor units: cents, which is what MPS takes.
      const cents = minorUnits(description.totalAmount);
      if (cents === null || cents < 1 || cents > MAX_AMOUNT) {
        return decline(3001, 'INVALID_AMOUNT', `MPS takes 1 to ${MAX_AMOUNT} cents, not ${description.totalAmount}.`);
      }
      if (!REFERENCE.test(wixTransactionId)) {
        return decline(6000, 'INVALID_TRANSACTION_ID', 'The Wix transaction has no usable ID.');
      }
      const returnUrls = order.returnUrls ?? {};
      if (!returnUrls.successUrl || !returnUrls.errorUrl) {
        return decline(6000, 'RETURN_URLS_MISSING', 'Wix sent no return URLs for the payment.');
      }

      const body = {
        amount: cents,
        reference: wixTransactionId,
        successUrl: returnUrls.successUrl,
        failureUrl: returnUrls.errorUrl,
      };
      if (returnUrls.cancelUrl) {
        body.cancelUrl = returnUrls.cancelUrl;
      }
      const language = String(description.buyerInfo?.buyerLanguage ?? '').slice(0, 2).toLowerCase();
      if (LOCALES.includes(language)) {
        body.locale = language;
      }
      const siteUrl = siteAddress(options?.merchantCredentials?.siteUrl);
      if (siteUrl) {
        // The amount rides along so the webhook can tell a partial approval from a full one without storage.
        body.callbackUrl = `${siteUrl}${WEBHOOK_PATH}?amount=${cents}`;
      }

      const idempotencyKey = `wix-${wixTransactionId}`;
      let created;
      try {
        created = await (await api()).createPayment(body, idempotencyKey);
      } catch (e) {
        log('error', `Wix transaction ${wixTransactionId}: MPS did not open a payment (${e?.status || 'no answer'})`);
        return decline(6000, 'MPS_UNAVAILABLE', 'MPS could not open the payment. Try again in a moment.');
      }
      if (!created.paymentReference || !created.checkoutUrl) {
        return decline(6000, 'MPS_UNAVAILABLE', 'MPS could not open the payment. Try again in a moment.');
      }
      log('info', `Wix transaction ${wixTransactionId}: payment ${created.paymentReference} opened with key ${idempotencyKey}`);
      // The checkoutUrl pays this payment for whoever holds it: it goes to Wix, for the shopper's browser, and nowhere else.
      return { pluginTransactionId: created.paymentReference, redirectUrl: created.checkoutUrl };
    },

    /**
     * The merchant refunds (part of) an order from the Wix dashboard. Wix refunds are synchronous: an answer without
     * reasonCode is a refund made. MPS accepting it (pending, sent after cancelableUntil, or refunded) is that; the
     * refund is confirmed with submitEvent as Wix asks, and anything else is refused with the reason.
     */
    async refundTransaction(options) {
      const wixTransactionId = String(options?.wixTransactionId ?? '');
      const paymentReference = String(options?.pluginTransactionId ?? '');
      const wixRefundId = String(options?.wixRefundId ?? '');
      const refuse = (reasonCode, errorCode, errorMessage, pluginRefundId = wixRefundId) => ({ pluginRefundId, reasonCode, errorCode, errorMessage });

      // Wix's examples send refundAmount as a number (Velo) or a string (REST); both are minor units.
      const cents = minorUnits(options?.refundAmount);
      if (!paymentReference || !wixRefundId) {
        return refuse(3022, 'MPS_PAYMENT_UNKNOWN', 'This order has no MPS payment to refund.');
      }
      if (cents === null || cents < 1) {
        return refuse(3022, 'MPS_REFUND_INVALID', `MPS refunds a whole number of cents, not ${options?.refundAmount}.`);
      }

      const idempotencyKey = Refund.idempotencyKey(wixRefundId);
      const client = await api();
      let refund;
      try {
        try {
          refund = await client.createRefund(paymentReference, Refund.request(cents), idempotencyKey);
        } catch (e) {
          // No answer or a 5xx may still have made the refund; the same key gets that refund, never a second.
          if (!(e instanceof GatewayError) || !Refund.isRetryable(e.status)) {
            throw e;
          }
          refund = await client.createRefund(paymentReference, Refund.request(cents), idempotencyKey);
        }
      } catch (e) {
        const [reasonCode, errorCode, errorMessage] = Refund.refusal(e?.status ?? 0, e?.body ?? '', paymentReference);
        log('warn', `Refund ${wixRefundId} of payment ${paymentReference} refused: ${errorCode}`);
        return refuse(reasonCode, errorCode, errorMessage);
      }

      const refundId = typeof refund.refundId === 'string' ? refund.refundId : '';
      if (!refundId) {
        return refuse(6000, 'MPS_REFUND_UNCONFIRMED', 'MPS did not confirm the refund. Check the payment in MPS before refunding again.');
      }
      const status = Refund.status(refund);
      log('info', `Refund ${refundId} (Wix ${wixRefundId}) of payment ${paymentReference} with key ${idempotencyKey}: ${status}`);

      const result = { pluginRefundId: refundId };
      if (status === Refund.FAILED || status === Refund.CANCELED) {
        const [reasonCode, errorCode, errorMessage] = Refund.declined(refund);
        Object.assign(result, { reasonCode, errorCode, errorMessage });
      }
      // Wix asks for a refund event right after the answer, with the wixRefundId; only this call has it (MPS's own
      // refund webhooks carry the MPS refundId alone), so it is sent from here, before answering.
      try {
        await submitEvent({ event: { refund: { wixTransactionId, wixRefundId, pluginRefundId: refundId, amount: String(cents), ...pick(result, ['reasonCode', 'errorCode', 'errorMessage']) } } });
      } catch (e) {
        log('warn', `Refund ${refundId}: Wix did not take the refund event (${e?.message ?? e})`);
      }
      return result;
    },

    /**
     * MPS's signed webhook (post_mpsWebhook). Only says "look": the payment is read back from MPS and Wix is told
     * what it reads. Answered 200 when acted on or understood and not this site's; 401 for a bad signature; 503 when
     * the payment could not be read or is not final yet, or Wix did not take the event, so MPS tries again later.
     * Repeated deliveries read the same final state and send Wix the same event again, which is all a repeat does.
     *
     * @param {object} request
     * @param {string} request.body           The raw body, exactly as received.
     * @param {object} request.headers        The request headers.
     * @param {string} [request.expectedAmount] The amount query parameter of the callbackUrl, in cents.
     * @returns {Promise<{status: number, outcome: string}>}
     */
    async handleWebhook({ body, headers, expectedAmount }) {
      const header = (name) => {
        for (const [key, value] of Object.entries(headers ?? {})) {
          if (key.toLowerCase() === name) {
            return String(Array.isArray(value) ? value[0] : value);
          }
        }
        return '';
      };
      const { webhookSecret } = await settings();
      if (!webhookSecret) {
        // MPS sends no notifications for a key without a signing secret; one arriving here is not acted on.
        log('info', 'Webhook ignored: no signing secret configured');
        return { status: 200, outcome: 'ignored' };
      }
      if (!isValid(webhookSecret, body, header('x-mps-timestamp'), header('x-mps-signature'), Math.floor(now() / 1000))) {
        log('warn', 'Webhook refused: signature or timestamp does not match');
        return { status: 401, outcome: 'refused' };
      }

      let event;
      try {
        event = JSON.parse(body);
      } catch {
        return { status: 400, outcome: 'unreadable' };
      }
      const delivery = header('x-mps-delivery-id') || '-';
      const reference = typeof event?.paymentReference === 'string' ? event.paymentReference : '';
      const eventType = typeof event?.eventType === 'string' ? event.eventType : '';
      if (!reference) {
        return { status: 200, outcome: 'no-payment' };
      }

      if (eventType.startsWith('refund.')) {
        // Wix took the refund when refundTransaction answered. A refund MPS fails or cancels later (canceled in
        // MPS during its 4-hour hold) is not reported back: Wix holds a refund as final, so the merchant is told here.
        if (event.status === Refund.FAILED || event.status === Refund.CANCELED) {
          log('warn', `Webhook ${delivery}: MPS refund ${event.refundId} of payment ${reference} is ${event.status}; Wix still shows it refunded. Check the order.`);
        } else {
          log('info', `Webhook ${delivery}: MPS refund ${event.refundId} of payment ${reference} is ${event.status}`);
        }
        return { status: 200, outcome: `refund-${event.status}` };
      }

      let payment;
      try {
        payment = await (await api()).getPayment(reference);
      } catch (e) {
        log('warn', `Webhook ${delivery}: payment ${reference} could not be read (${e?.status || 'no answer'}); MPS retries`);
        return { status: 503, outcome: 'unread' };
      }
      // A payment in another currency, or without a Wix transaction as its reference, is not this site's to move.
      const wixTransactionId = typeof payment.reference === 'string' ? payment.reference : '';
      const merchantReference = typeof event.merchantReference === 'string' ? event.merchantReference : '';
      if ((payment.currency && payment.currency !== 'EUR') || !REFERENCE.test(wixTransactionId) || (merchantReference && merchantReference !== wixTransactionId)) {
        log('warn', `Webhook ${delivery}: payment ${reference} left as it is (currency ${payment.currency ?? '-'}, reference ${wixTransactionId || '-'})`);
        return { status: 200, outcome: 'not-ours' };
      }

      const expected = minorUnits(expectedAmount);
      const outcome = outcomeOf(payment, expected);
      const request = transactionEvent(outcome, wixTransactionId, reference, payment, expected);
      if (outcome === OUTCOME_PENDING || request === null) {
        log('info', `Webhook ${delivery}: payment ${reference} is ${payment.state ?? 'unknown'}; MPS retries`);
        return { status: 503, outcome: OUTCOME_PENDING };
      }
      try {
        await submitEvent(request);
      } catch (e) {
        log('warn', `Webhook ${delivery}: Wix did not take the ${outcome} event for ${wixTransactionId} (${e?.message ?? e}); MPS retries`);
        return { status: 503, outcome: 'wix-unavailable' };
      }
      log('info', `Webhook ${delivery}: Wix transaction ${wixTransactionId} reported ${outcome} (payment ${reference})`);
      return { status: 200, outcome };
    },
  };
}

/** Whether a key is a test key (mps_test_…): MPS test cards only, no card charged, nothing paid out. */
export function isTestKey(apiKey) {
  return String(apiKey ?? '').startsWith('mps_test_');
}

/**
 * The site address as MPS can call it back: https, a public host name, no credentials; the path kept (a free
 * site's address is https://user.wixsite.com/site), the query and a trailing slash dropped. Empty when unusable.
 */
export function siteAddress(value) {
  let url;
  try {
    url = new URL(String(value ?? '').trim());
  } catch {
    return '';
  }
  if (url.protocol !== 'https:' || url.username || url.password || !url.hostname.includes('.') || /^[\d.]+$/.test(url.hostname)) {
    return '';
  }
  return `${url.origin}${url.pathname}`.replace(/\/+$/, '');
}

/** A whole number of minor units from Wix's string (or number), or null. A decimal is refused, never rounded. */
export function minorUnits(value) {
  const text = typeof value === 'number' ? String(value) : String(value ?? '').trim();
  return /^\d{1,12}$/.test(text) ? Number(text) : null;
}

function failure(reasonCode, errorCode, errorMessage) {
  return { reasonCode, errorCode, errorMessage };
}

function pick(object, keys) {
  return Object.fromEntries(keys.filter((key) => object[key] !== undefined).map((key) => [key, object[key]]));
}

function consoleLog(level, message) {
  (console[level] ?? console.log)(`[MPS] ${message}`);
}
