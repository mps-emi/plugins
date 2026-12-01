<?php
declare(strict_types=1);

namespace Drupal\commerce_mps;

/**
 * What the webhook does with a notification from MPS, and which order it is for.
 */
class Notification
{
    /** No signing secret configured: answered 200 and not acted on. */
    public const IGNORE = 'ignore';

    /** The signature or timestamp does not match: answered 401. */
    public const REFUSE = 'refuse';

    /** Signed and current: the payment is read from MPS. */
    public const READ = 'read';

    /**
     * What to do with a notification: ignore it, refuse it, or read the payment.
     *
     * MPS sends no notifications for a key without a signing secret, so one arriving at a shop without a
     * secret is not acted on; the return and the scheduled checks settle such a shop.
     *
     * @param string $secret    The signing secret, empty when none is configured.
     * @param string $body      The raw request body, exactly as received.
     * @param string $timestamp X-Mps-Timestamp.
     * @param string $signature X-Mps-Signature.
     * @param int    $now       The current Unix time.
     * @return string IGNORE, REFUSE or READ.
     */
    public static function decide(string $secret, string $body, string $timestamp, string $signature, int $now): string
    {
        if ('' === $secret) {
            return self::IGNORE;
        }

        return Signature::isValid($secret, $body, $timestamp, $signature, $now) ? self::READ : self::REFUSE;
    }

    /**
     * A text field of the decoded notification.
     *
     * paymentReference, or merchantReference: the order ID this module sent as reference.
     *
     * @param mixed  $event The decoded body.
     * @param string $name  The field.
     * @return string The value, or empty when absent or not text.
     */
    public static function field(mixed $event, string $name): string
    {
        return is_array($event) && is_string($event[$name] ?? null) ? $event[$name] : '';
    }

    /**
     * Whether a notification is for the order a payment of this shop belongs to.
     *
     * The payment is found by the notification's paymentReference (the payment's remote ID). MPS echoes the
     * reference this module sent — the order ID — back as merchantReference; when it does, it has to be that
     * payment's order, or the notification is for another shop on the same key. One without it is taken by
     * the payment reference alone.
     *
     * @param string $merchantReference The notification's merchantReference, empty when absent.
     * @param string $orderId           The ID of the order the payment with that reference belongs to.
     */
    public static function isForOrder(string $merchantReference, string $orderId): bool
    {
        return '' === $merchantReference || $merchantReference === $orderId;
    }
}
