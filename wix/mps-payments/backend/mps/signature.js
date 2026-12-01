// Checks X-Mps-Signature: HMAC-SHA256 over "{timestamp}.{raw body}", hex, prefixed v1=. During a secret rotation
// the header carries two comma-separated signatures; either one matching is valid. Five minutes' tolerance on
// X-Mps-Timestamp. The same rule as drupal/commerce_mps/src/Signature.php.
import { createHmac, timingSafeEqual } from 'crypto';

/** How old, in seconds, a notification may be. */
export const TOLERANCE = 300;

/**
 * @param {string} secret    The signing secret.
 * @param {string} body      The raw request body, exactly as received.
 * @param {string} timestamp X-Mps-Timestamp, Unix seconds.
 * @param {string} header    X-Mps-Signature.
 * @param {number} now       The current Unix time, in seconds.
 */
export function isValid(secret, body, timestamp, header, now) {
  if (!/^\d+$/.test(timestamp ?? '') || Math.abs(now - Number(timestamp)) > TOLERANCE) {
    return false;
  }
  const expected = Buffer.from(createHmac('sha256', secret).update(`${timestamp}.${body}`).digest('hex'));
  for (const part of String(header ?? '').split(',')) {
    const candidate = part.trim();
    if (!candidate.startsWith('v1=')) {
      continue;
    }
    const given = Buffer.from(candidate.slice(3));
    if (given.length === expected.length && timingSafeEqual(given, expected)) {
      return true;
    }
  }
  return false;
}

/** Signs a body as MPS does: for the tests and the dev checks, which stand in for MPS's webhook. */
export function sign(secret, body, timestamp) {
  return `v1=${createHmac('sha256', secret).update(`${timestamp}.${body}`).digest('hex')}`;
}
