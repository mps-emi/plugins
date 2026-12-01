<?php

declare(strict_types=1);

namespace Drupal\commerce_mps;

/**
 * An attempt to pay an order: the Idempotency-Key every request to open its MPS payment carries.
 *
 * A Drupal Commerce order stays a cart until it is paid, so one order can be paid several times over: after a
 * declined or abandoned payment the shopper pays the same order again. Each of those is an attempt with its own
 * key. Within an attempt every request sends the same key with the same body — the payment step loaded twice,
 * the browser's back button, a resend after a timeout or a 409 — so MPS answers with the payment it opened
 * instead of opening a second one.
 *
 * The attempt is kept on the order (order data `commerce_mps_attempt`): the key, the amount it was made for,
 * and the payment reference once MPS opened one.
 */
class PaymentAttempt
{
    /** The order data key the current attempt is kept under. */
    public const DATA_KEY = 'commerce_mps_attempt';

    /** MPS takes an Idempotency-Key of at most this many characters. */
    private const MAX_KEY_LENGTH = 255;

    /**
     * A new key: the order ID, to find it by, and a random part that keeps it apart from the same order ID in
     * another shop on the same MPS key.
     */
    public static function newKey(string $orderId): string
    {
        return substr('drupal-' . $orderId . '-' . bin2hex(random_bytes(16)), 0, self::MAX_KEY_LENGTH);
    }

    /**
     * The key for opening the order's payment now: the current attempt's when it still stands, a new one
     * otherwise.
     *
     * The current attempt stands while it is for the same amount and its payment — when MPS opened one — is
     * still open. A changed cart, or a payment that failed, was abandoned or was paid, starts a new attempt.
     *
     * @param array|null $attempt     The order's current attempt (key, amount, paymentReference), or null.
     * @param int        $amount      What is to be paid now, in cents.
     * @param bool       $paymentOpen Whether the attempt's payment is still open (its Commerce payment is new).
     */
    public static function keyFor(?array $attempt, string $orderId, int $amount, bool $paymentOpen): string
    {
        $key = is_string($attempt['key'] ?? null) ? $attempt['key'] : '';
        $sameAmount = (int) ($attempt['amount'] ?? -1) === $amount;
        $opened = '' !== (string) ($attempt['paymentReference'] ?? '');

        if ('' !== $key && $sameAmount && (!$opened || $paymentOpen)) {
            return $key;
        }

        return self::newKey($orderId);
    }
}
