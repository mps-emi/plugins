// The pure rules of a refund (POST /api/payments/{paymentReference}/refunds): what is sent, the key that keeps a
// retry from refunding twice, and what MPS's answer means for Wix. Mirrors drupal/commerce_mps/src/Refund.php; the
// Wix reason codes are the "declined refund" ones:
// https://dev.wix.com/docs/velo/events-service-plugins/payments/service-plugins/wix-payments/payment-provider/reason-codes.md

export const REFUNDED = 'refunded';
export const PENDING = 'pending';
export const FAILED = 'failed';
export const CANCELED = 'canceled';

/** Why the shop refunds: it pays its customer back. MPS takes three fixed values; this is the one. */
export const REASON = 'requested_by_customer';

/** Wix reason code "Refund not allowed", the closest for every refusal MPS gives. */
const REFUND_NOT_ALLOWED = 3022;
/** Wix reason code "General error": no answer from MPS. */
const GENERAL_ERROR = 6000;

/** The request body: the amount and the reason. The payment is named by the path, never in the body. */
export function request(amount) {
  return { amount, reason: REASON };
}

/**
 * The Idempotency-Key of a refund: Wix gives every refund its own wixRefundId and sends the same one again when it
 * retries, so the key is made of it. MPS then answers a retry with the first refund instead of making a second;
 * a new refund, partial or not, has a new wixRefundId and so a new key. Printable ASCII without spaces, at most 255.
 */
export function idempotencyKey(wixRefundId) {
  return `wix-refund-${wixRefundId}`.slice(0, 255);
}

/** The refund's status; one this plugin does not recognise is pending, as the API asks. */
export function status(refund) {
  return [REFUNDED, FAILED, CANCELED].includes(refund?.status) ? refund.status : PENDING;
}

/** What a 400 says was wrong: the messages per field ({"errors": {"amount": [...]}}), or a problem detail. */
export function errors(body) {
  let decoded;
  try {
    decoded = JSON.parse(body);
  } catch {
    return '';
  }
  const messages = [];
  for (const fieldMessages of Object.values(decoded?.errors ?? {})) {
    for (const message of [].concat(fieldMessages)) {
      if (typeof message === 'string' && message) {
        messages.push(message);
      }
    }
  }
  if (!messages.length && typeof decoded?.detail === 'string') {
    messages.push(decoded.detail);
  }
  return messages.join(' ');
}

/**
 * Whether a failed request may be sent again with the same key: no answer or a 5xx may have made the refund, and
 * MPS answers the same key with that refund rather than a second one.
 */
export function isRetryable(httpStatus) {
  return httpStatus === 0 || httpStatus >= 500;
}

/**
 * The Wix refusal (reasonCode, errorCode, errorMessage) for an HTTP refusal: 400 the request (MPS names the field),
 * 401 the key, 403 the key lacks payments:refund, 404 a payment this key does not see, 409/429 not now, anything
 * else no answer.
 */
export function refusal(httpStatus, body, paymentReference) {
  switch (httpStatus) {
    case 400: {
      const detail = errors(body);
      return [REFUND_NOT_ALLOWED, 'MPS_REFUND_INVALID', detail ? `MPS refused the refund: ${detail}` : 'MPS refused the refund. Check the amount against what is left to refund of the payment.'];
    }
    case 401:
      return [REFUND_NOT_ALLOWED, 'MPS_API_KEY_REFUSED', 'MPS did not accept the API key. Check mps_api_key in the Secrets Manager.'];
    case 403:
      return [REFUND_NOT_ALLOWED, 'MPS_REFUND_NOT_PERMITTED', 'Your MPS API key may not refund: it lacks the payments:refund permission. A live key has it only when MPS granted it; a test key always has it. Nothing was refunded.'];
    case 404:
      return [REFUND_NOT_ALLOWED, 'MPS_PAYMENT_UNKNOWN', `MPS does not know payment ${paymentReference} for this API key. A test key cannot refund a live payment, nor a live key a test payment.`];
    case 409:
    case 429:
      return [REFUND_NOT_ALLOWED, 'MPS_REFUND_BUSY', `MPS cannot refund payment ${paymentReference} right now: it is not paid yet, or another refund of it is being made. Try again in a moment.`];
    default:
      return [GENERAL_ERROR, 'MPS_NO_ANSWER', 'MPS did not answer. The refund may still have been made: check the payment in MPS before refunding again.'];
  }
}

/** The Wix refusal for a refund MPS created but did not accept (failed or canceled). */
export function declined(refund) {
  return status(refund) === FAILED
    ? [REFUND_NOT_ALLOWED, 'MPS_REFUND_FAILED', `MPS refused the refund (${typeof refund?.failureReason === 'string' ? refund.failureReason : 'unknown'}). Nothing was refunded.`]
    : [REFUND_NOT_ALLOWED, 'MPS_REFUND_CANCELED', `MPS refund ${refund?.refundId} was canceled. Nothing was refunded.`];
}
