// What a payment read from MPS means, and the transaction event Wix is told about it with submitEvent.
//
// MPS states (GET /api/payments/internet/{reference}): executed, failed, abandoned, pending; any other is treated
// as pending, never as paid (drupal/commerce_mps/src/Outcome.php). Wix reason codes:
// https://dev.wix.com/docs/velo/events-service-plugins/payments/service-plugins/wix-payments/payment-provider/reason-codes.md

export const PAID = 'paid';
export const PARTIAL = 'partial';
export const FAILED = 'failed';
export const ABANDONED = 'abandoned';
export const PENDING = 'pending';

/**
 * @param {object}      payment  The payment as MPS returns it.
 * @param {number|null} expected The amount it was opened for, in cents; null when unknown.
 */
export function outcomeOf(payment, expected) {
  switch (payment?.state) {
    case 'executed':
      // A partial approval is only visible in the amount; the shortfall must not be reported as paid.
      return expected === null || Number(payment.amount ?? 0) >= expected ? PAID : PARTIAL;
    case 'failed':
      return FAILED;
    case 'abandoned':
      return ABANDONED;
    default:
      return PENDING;
  }
}

/**
 * The submitEvent request for an outcome, or null for one Wix is not told about (still pending: Wix already holds
 * the transaction as pending since createTransaction answered with a redirectUrl, and must never hear "pending"
 * after a final event).
 *
 * @param {string} outcome
 * @param {string} wixTransactionId
 * @param {string} pluginTransactionId The MPS payment reference.
 * @param {object} payment             The payment as MPS returns it.
 * @param {number|null} expected       The amount it was opened for, in cents.
 */
export function transactionEvent(outcome, wixTransactionId, pluginTransactionId, payment, expected) {
  const transaction = { wixTransactionId, pluginTransactionId };
  switch (outcome) {
    case PAID:
      return { event: { transaction } };
    case PARTIAL:
      // Wix takes a partial authorisation (5012) only when it asked for one, which a hosted page never does: the
      // order is declined and the merchant refunds what MPS approved, in MPS.
      return {
        event: {
          transaction: {
            ...transaction,
            reasonCode: 4000,
            errorCode: 'MPS_PARTIAL_APPROVAL',
            errorMessage: `MPS approved ${payment?.amount} of ${expected} cents. Refund the approved amount in MPS.`,
          },
        },
      };
    case FAILED:
      return { event: { transaction: { ...transaction, reasonCode: 3000, errorCode: 'MPS_PAYMENT_FAILED', errorMessage: 'The payment failed at MPS.' } } };
    case ABANDONED:
      return { event: { transaction: { ...transaction, reasonCode: 3030, errorCode: 'BUYER_CANCELED', errorMessage: 'Buyer canceled the transaction.' } } };
    default:
      return null;
  }
}
