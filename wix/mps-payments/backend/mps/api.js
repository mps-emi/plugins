// The MPS payments gateway, as this plugin uses it: open an internet payment, read it back, refund it.
//
// Every call carries the API key as the bearer; there is no other way in and no token to fetch. Everything else
// about the merchant (which wallet, which shop name the shopper sees) comes from the key, never from a request.
// The same calls, paths and headers as the Drupal, Magento and WooCommerce plugins (drupal/commerce_mps/src/Api.php).
//
// Plain JavaScript with the HTTP client passed in: no Wix module is imported here, so the same file serves a Velo
// site, a Wix CLI app and the tests.

export const DEFAULT_GATEWAY_URL = 'https://gateway.mps-emi.com';

// A payment reference no payment has, read to prove an API key: MPS answers 404 to a key it accepts.
const CREDENTIAL_CHECK_REFERENCE = 'mps-credential-check';

export class GatewayError extends Error {
  /**
   * @param {string} message
   * @param {number} status The HTTP status MPS answered; 0 when there was no answer.
   * @param {string} body   MPS's answer, for the per-field messages of a 400.
   */
  constructor(message, status = 0, body = '') {
    super(message);
    this.name = 'GatewayError';
    this.status = status;
    this.body = body;
  }
}

/**
 * @param {object}   options
 * @param {Function} options.fetch      fetch(url, init) as wix-fetch (or the WHATWG fetch) has it.
 * @param {string}   options.gatewayUrl The gateway, without a trailing slash.
 * @param {string}   options.apiKey     mps_live_… or mps_test_…; empty: every call is refused before it is sent.
 * @param {Function} options.log        log(level, message).
 * @param {Function} [options.sleep]    sleep(ms), for the one resend after a 409.
 */
export function createApi({ fetch, gatewayUrl, apiKey, log, sleep = (ms) => new Promise((r) => setTimeout(r, ms)) }) {
  async function call(method, path, body, headers = {}) {
    if (!apiKey) {
      throw new GatewayError('No MPS API key is configured');
    }
    const init = { method, headers: { Authorization: `Bearer ${apiKey}`, Accept: 'application/json', ...headers } };
    if (body !== undefined) {
      init.headers['Content-Type'] = 'application/json';
      init.body = JSON.stringify(body);
    }
    const started = Date.now();
    let response;
    try {
      response = await fetch(gatewayUrl + path, init);
    } catch (e) {
      log('error', `${method} ${path} failed after ${Date.now() - started} ms: ${e?.message ?? e}`);
      throw new GatewayError(`MPS gateway unreachable: ${e?.message ?? e}`);
    }
    const text = await response.text();
    // A 401 for an API key is final: it does not expire, so there is nothing to renew and retry.
    if (response.status < 200 || response.status >= 300) {
      log('warn', `${method} ${path} answered ${response.status} in ${Date.now() - started} ms: ${text}`);
      throw new GatewayError(`MPS gateway answered ${response.status} on ${method} ${path}`, response.status, text);
    }
    let data = {};
    try {
      const decoded = JSON.parse(text);
      if (decoded && typeof decoded.data === 'object' && decoded.data !== null) {
        data = decoded.data;
      }
    } catch {
      // An answer that is not JSON carries nothing the plugin reads.
    }
    log('info', `${method} ${path} answered ${response.status} in ${Date.now() - started} ms${describe(body, data, headers['Idempotency-Key'])}`);
    return data;
  }

  return {
    /**
     * Opens a payment on the hosted checkout. The key makes a resent request for the same Wix payment answer with
     * the payment the first one opened instead of opening another.
     *
     * @param {object} body amount (cents), reference, successUrl, failureUrl, and optionally cancelUrl, callbackUrl, locale.
     * @returns {Promise<object>} paymentReference and checkoutUrl.
     */
    async createPayment(body, idempotencyKey) {
      const headers = { 'Idempotency-Key': idempotencyKey };
      try {
        return await call('POST', '/api/payments/internet/create', body, headers);
      } catch (e) {
        if (!(e instanceof GatewayError) || e.status !== 409) {
          throw e;
        }
        // MPS is still opening the payment for this key (Wix asked twice): once it has, the same request answers
        // with that payment.
        await sleep(1000);
        return call('POST', '/api/payments/internet/create', body, headers);
      }
    },

    /** Reads a payment back: the only authority on whether it was paid. paymentReference, state, amount, currency, reference. */
    getPayment(paymentReference) {
      return call('GET', `/api/payments/internet/${encodeURIComponent(paymentReference)}`);
    },

    /**
     * Refunds (part of) a payment: POST /api/payments/{paymentReference}/refunds. The key makes a resent request
     * answer with the first refund instead of refunding again.
     *
     * @param {object} body amount (cents) and reason (refund.js request()).
     * @returns {Promise<object>} refundId, paymentReference, status, amount, currency, failureReason, cancelableUntil …
     */
    createRefund(paymentReference, body, idempotencyKey) {
      return call('POST', `/api/payments/${encodeURIComponent(paymentReference)}/refunds`, body, { 'Idempotency-Key': idempotencyKey });
    },

    /** Proves the API key: a payment that does not exist is read with it, and 404 means MPS accepted the key. */
    async verifyCredentials() {
      try {
        await call('GET', `/api/payments/internet/${CREDENTIAL_CHECK_REFERENCE}`);
      } catch (e) {
        if (!(e instanceof GatewayError) || e.status !== 404) {
          throw e;
        }
      }
    },
  };
}

// What a successful call was about, for the log. Deliberately a whitelist: the API key, the secrets, checkoutUrl
// (which pays the payment) and the return URLs never appear. An Idempotency-Key is not secret.
function describe(request, response, idempotencyKey) {
  const parts = [];
  if (request && request.reference !== undefined) {
    parts.push(`amount ${request.amount}, reference ${request.reference}, webhook ${request.callbackUrl ? 'yes' : 'no'}, key ${idempotencyKey ?? 'none'}`);
  }
  for (const field of ['paymentReference', 'refundId', 'state', 'status', 'amount', 'currency', 'failureReason', 'cancelableUntil']) {
    const value = response?.[field];
    if (value !== undefined && value !== null && typeof value !== 'object') {
      parts.push(`${field} ${value}`);
    }
  }
  return parts.length ? `: ${parts.join(', ')}` : '';
}
