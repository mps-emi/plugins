<?php
declare(strict_types=1);

namespace Drupal\commerce_mps;

/**
 * The pure rules of a refund (POST /api/payments/{paymentReference}/refunds), with no Drupal dependency: what
 * is sent, the key that keeps a retry from refunding twice, and what MPS's answer means.
 */
class Refund
{
    public const REFUNDED = 'refunded';
    public const PENDING = 'pending';
    public const FAILED = 'failed';
    public const CANCELED = 'canceled';

    /** Why the shop refunds: it pays its customer back. */
    public const REASON = 'requested_by_customer';

    /** MPS takes an Idempotency-Key of at most this many characters. */
    private const MAX_KEY_LENGTH = 255;

    /**
     * The request body: the amount and the reason. The payment is named by the path, never in the body.
     *
     * @param int $amount In cents.
     */
    public static function request(int $amount): array
    {
        return ['amount' => $amount, 'reason' => self::REASON];
    }

    /**
     * The Idempotency-Key for a refund of a Commerce payment, which has no ID of its own before it is made.
     *
     * It is made of the payment, what was refunded of it before (in cents) and the amount: a refund submitted
     * again after a lost answer gets the same key, so MPS answers with the first refund instead of making a
     * second; the next refund of the payment starts from a higher refunded total and gets its own. After MPS
     * refused one (failed or canceled), the same key would only fetch that refusal again, so each new attempt
     * is numbered.
     *
     * @param int $refundedBefore What was refunded of the payment before this refund, in cents.
     * @param int $amount         This refund, in cents.
     * @param int $attempt        How many attempts MPS refused before this one.
     */
    public static function idempotencyKey(string $paymentReference, int $refundedBefore, int $amount, int $attempt): string
    {
        $suffix = sprintf('-refund-%d-%d%s', $refundedBefore, $amount, $attempt > 0 ? '-' . ($attempt + 1) : '');

        return 'drupal-' . substr($paymentReference, 0, self::MAX_KEY_LENGTH - strlen('drupal-') - strlen($suffix)) . $suffix;
    }

    /**
     * The refund's status; one this module does not recognise is pending, as the API asks.
     */
    public static function status(array $refund): string
    {
        $status = $refund['status'] ?? '';

        return in_array($status, [self::REFUNDED, self::FAILED, self::CANCELED], true) ? $status : self::PENDING;
    }

    /**
     * A refund's cancelableUntil for a merchant to read: UTC, to the minute. Empty when there is none.
     */
    public static function time(?string $iso): string
    {
        if (null === $iso || '' === $iso) {
            return '';
        }

        try {
            return (new \DateTimeImmutable($iso))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i') . ' UTC';
        } catch (\Exception) {
            return '';
        }
    }

    /**
     * What a 400 says was wrong: the messages per field ({"errors": {"amount": [...]}}), or a problem detail.
     */
    public static function errors(string $body): string
    {
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            return '';
        }

        $messages = [];
        foreach (is_array($decoded['errors'] ?? null) ? $decoded['errors'] : [] as $fieldMessages) {
            foreach ((array) $fieldMessages as $message) {
                if (is_string($message) && '' !== $message) {
                    $messages[] = $message;
                }
            }
        }

        if ([] === $messages && is_string($decoded['detail'] ?? null)) {
            $messages[] = $decoded['detail'];
        }

        return implode(' ', $messages);
    }

    /**
     * What the module keeps of a refund on the order (order data commerce_mps_refunds).
     */
    public static function details(array $refund): array
    {
        $details = [];
        foreach (['refundId', 'status', 'amount', 'currency', 'failureReason', 'cancelableUntil'] as $field) {
            if (isset($refund[$field]) && is_scalar($refund[$field])) {
                $details[$field] = $refund[$field];
            }
        }

        return $details;
    }

    /** Why a refund request was refused, by the HTTP status MPS answered (0: no answer). */
    public const REFUSED_INVALID = 'invalid';
    public const REFUSED_KEY = 'key';
    public const REFUSED_SCOPE = 'scope';
    public const REFUSED_UNKNOWN_PAYMENT = 'unknown_payment';
    public const REFUSED_BUSY = 'busy';
    public const REFUSED_NO_ANSWER = 'no_answer';

    /**
     * What a refused refund request means for the merchant: 400 the request (MPS names the field), 401 the key,
     * 403 the key lacks payments:refund, 404 a payment this key does not see, 409/429 not now, anything else —
     * no answer or a 5xx — may have been made, so the same request is safe to send again.
     */
    public static function refusal(int $status): string
    {
        return match ($status) {
            400 => self::REFUSED_INVALID,
            401 => self::REFUSED_KEY,
            403 => self::REFUSED_SCOPE,
            404 => self::REFUSED_UNKNOWN_PAYMENT,
            409, 429 => self::REFUSED_BUSY,
            default => self::REFUSED_NO_ANSWER,
        };
    }
}
