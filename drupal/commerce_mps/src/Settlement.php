<?php

declare(strict_types=1);

namespace Drupal\commerce_mps;

use Drupal\commerce_mps\Plugin\Commerce\PaymentGateway\Mps;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_price\Price;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Reads an order's MPS payment and moves the payment and the order on what MPS says — never on which URL the
 * shopper came back on.
 *
 * Three things can tell this module to look again: the shopper returning, MPS's webhook, and the scheduled
 * check. All three call settle(), under the order's update lock (OrderStorage::loadForUpdate — the return page
 * takes it itself, settleOrder() takes it for the webhook and the cron) with the order re-read inside it, so a
 * return and a webhook arriving together move the payment once, and a shop that cannot receive webhooks still
 * settles.
 *
 * What the module keeps on the order (order data):
 * - commerce_mps_attempt: the current attempt's Idempotency-Key, amount and payment reference (PaymentAttempt);
 * - commerce_mps_payments: per MPS payment reference, when it was opened, how many scheduled checks found it
 *   open, and the outcome acted on;
 * - commerce_mps_refunds: per MPS refund ID, what MPS answered (Refund::details).
 * The MPS payment reference is the Commerce payment's remote ID.
 */
class Settlement
{
    use StringTranslationTrait;

    public const PAYMENTS_KEY = 'commerce_mps_payments';
    public const REFUNDS_KEY = 'commerce_mps_refunds';

    public function __construct(
        private readonly EntityTypeManagerInterface $entityTypeManager,
        private readonly ModuleHandlerInterface $moduleHandler,
        private readonly TimeInterface $time,
    ) {
    }

    /**
     * Settles an order for the webhook and the cron: takes the order's update lock, re-reads the order inside it,
     * settles, and places the order when it is paid and still in checkout.
     *
     * @param string|null $reference The MPS payment to settle; the order's current attempt when null.
     * @param bool        $scheduled A scheduled check: one that finds the payment still open is counted.
     * @return string The Outcome.
     */
    public function settleOrder(int|string $orderId, ?string $reference = null, bool $scheduled = false): string
    {
        /** @var \Drupal\commerce_order\OrderStorageInterface $storage */
        $storage = $this->entityTypeManager->getStorage('commerce_order');
        try {
            $order = $storage->loadForUpdate((int) $orderId);
        } catch (EntityStorageException) {
            // Someone else holds the order for longer than the lock wait: they settle it, or the next check does.
            return Outcome::PENDING;
        }

        try {
            return null === $order ? Outcome::PENDING : $this->settle($order, true, $scheduled, $reference);
        } finally {
            $storage->releaseLock((int) $orderId);
        }
    }

    /**
     * Reads the MPS payment and moves the Commerce payment and the order. The order must be loaded for update.
     *
     * Paid: the Commerce payment is completed. Partly approved: completed for what MPS approved, with a comment to
     * check before shipping. Failed or abandoned: the payment is voided; an order still in checkout stays the
     * shopper's cart to pay again, a placed one is canceled where its workflow allows. Anything else: pending.
     *
     * @param bool $placeIfPaid Place an order still in checkout when it is paid (webhook, cron). The return page
     *                          leaves that to checkout, which places it on the complete step.
     */
    public function settle(OrderInterface $order, bool $placeIfPaid, bool $scheduled = false, ?string $reference = null): string
    {
        $attempt = $order->getData(PaymentAttempt::DATA_KEY);
        $reference ??= is_array($attempt) ? (string) ($attempt['paymentReference'] ?? '') : '';
        if ('' === $reference) {
            return Outcome::PENDING;
        }

        $payment = $this->payment($order, $reference);
        $payments = $order->getData(self::PAYMENTS_KEY) ?: [];
        $info = is_array($payments[$reference] ?? null) ? $payments[$reference] : [];

        // Settled before (or refunded since): not this module's to change any more.
        if (null === $payment || 'new' !== $payment->getState()->getId()) {
            return (string) ($info['outcome'] ?? Outcome::PENDING);
        }

        $gateway = $payment->getPaymentGateway()?->getPlugin();
        if (!$gateway instanceof Mps) {
            return Outcome::PENDING;
        }
        $log = $gateway->debugLog();
        $expected = $gateway->cents($payment->getAmount());

        try {
            $read = $gateway->api()->getPayment($reference);
            $outcome = Outcome::of($read, $expected);
        } catch (\Exception) {
            $read = [];
            $outcome = Outcome::PENDING;
        }

        // A payment in another currency, or opened for another order, is not this order's to move.
        if (Outcome::PENDING !== $outcome && !Outcome::isForOrder($read, (string) $order->id())) {
            $log(sprintf(
                'Order %s left as it is: payment %s reads %s %s for reference %s',
                $order->id(),
                $reference,
                is_scalar($read['currency'] ?? null) ? $read['currency'] : '-',
                $outcome,
                is_scalar($read['reference'] ?? null) ? $read['reference'] : '-'
            ), 'warning');
            $outcome = Outcome::PENDING;
        }

        if (Outcome::PENDING === $outcome) {
            if ($scheduled) {
                $info['checks'] = (int) ($info['checks'] ?? 0) + 1;
                $payments[$reference] = $info;
                $order->setData(self::PAYMENTS_KEY, $payments);
                $order->save();
            }

            return $outcome;
        }

        $payment->setRemoteState(is_string($read['state'] ?? null) ? $read['state'] : $outcome);
        switch ($outcome) {
            case Outcome::PAID:
                $payment->setState('completed');
                $payment->setCompletedTime($this->time->getRequestTime());
                $comment = $this->t('MPS payment @reference paid.', ['@reference' => $reference]);
                break;

            case Outcome::PARTIAL:
                // What was approved is what was paid; the order's balance shows the shortfall.
                $approved = (int) ($read['amount'] ?? 0);
                $payment->setAmount(new Price((string) ($approved / 100), 'EUR'));
                $payment->setState('completed');
                $payment->setCompletedTime($this->time->getRequestTime());
                $comment = $this->t('MPS approved @approved of @expected (payment @reference). Check before shipping.', ['@approved' => self::euros($approved), '@expected' => self::euros($expected), '@reference' => $reference]);
                break;

            case Outcome::FAILED:
                $payment->setState('authorization_voided');
                $comment = $this->t('MPS payment @reference failed.', ['@reference' => $reference]);
                break;

            default:
                $payment->setState('authorization_voided');
                $comment = $this->t('The shopper left MPS payment @reference without paying.', ['@reference' => $reference]);
        }
        $payment->save();

        $info['outcome'] = $outcome;
        $payments[$reference] = $info;
        $order->setData(self::PAYMENTS_KEY, $payments);

        $state = $order->getState();
        if (in_array($outcome, [Outcome::PAID, Outcome::PARTIAL], true)) {
            if ($placeIfPaid && 'draft' === $state->getId()) {
                // As checkout's complete step would: the cart becomes an order, numbered and confirmed.
                $order->set('checkout_step', 'complete');
                $state->applyTransitionById('place');
                $order->unlock();
            }
        } elseif ('draft' !== $state->getId() && isset($state->getTransitions()['cancel'])) {
            // Placed while the payment was still open (the shopper came back on the success URL), and it failed.
            $state->applyTransitionById('cancel');
        }
        $order->save();

        $this->comment($order, (string) $comment);
        $log(sprintf('Order %s moved on payment %s: %s', $order->id(), $reference, $outcome));

        return $outcome;
    }

    /**
     * The order's Commerce payment for an MPS payment reference, whatever its state.
     */
    public function payment(OrderInterface $order, string $reference): ?PaymentInterface
    {
        $found = $this->entityTypeManager->getStorage('commerce_payment')->loadByProperties([
            'order_id' => $order->id(),
            'remote_id' => $reference,
        ]);

        return $found ? reset($found) : null;
    }

    /**
     * The order's Commerce payment for an MPS payment reference while it is still open (state new).
     */
    public function openPayment(OrderInterface $order, string $reference): ?PaymentInterface
    {
        $payment = $this->payment($order, $reference);

        return null !== $payment && 'new' === $payment->getState()->getId() ? $payment : null;
    }

    /**
     * Records a payment MPS opened for the order: a Commerce payment in state new with the MPS payment reference
     * as its remote ID, the attempt it belongs to, and when it was opened (the scheduled checks count from it).
     * Opened again within the same attempt (the payment step loaded twice), nothing is added.
     */
    public function recordOpened(OrderInterface $order, Mps $gateway, string $reference, string $idempotencyKey, Price $amount, int $cents): void
    {
        if (null === $this->payment($order, $reference)) {
            $this->entityTypeManager->getStorage('commerce_payment')->create([
                'state' => 'new',
                'amount' => $amount,
                // The gateway the shopper chose at checkout: this one.
                'payment_gateway' => $order->get('payment_gateway')->target_id,
                'order_id' => $order->id(),
                'remote_id' => $reference,
                'remote_state' => 'created',
                'test' => $gateway->isTestKey(),
            ])->save();
            $this->comment($order, (string) $this->t('MPS payment @reference opened; shopper sent to the MPS checkout.', ['@reference' => $reference]));
            $gateway->debugLog()(sprintf('Order %s: payment %s opened with key %s', $order->id(), $reference, $idempotencyKey));
        }

        $payments = $order->getData(self::PAYMENTS_KEY) ?: [];
        $payments[$reference] ??= ['opened_at' => $this->time->getRequestTime(), 'checks' => 0];
        $order->setData(self::PAYMENTS_KEY, $payments);
        $order->setData(PaymentAttempt::DATA_KEY, ['key' => $idempotencyKey, 'amount' => $cents, 'paymentReference' => $reference]);
        $order->save();
    }

    /**
     * The order a webhook is for: the one whose Commerce payment of this gateway has the notification's payment
     * reference, and — when MPS echoes back the order ID as merchantReference — only that order.
     */
    public function findOrderId(string $gatewayId, string $reference, string $merchantReference): ?string
    {
        $payments = $this->entityTypeManager->getStorage('commerce_payment')->loadByProperties([
            'payment_gateway' => $gatewayId,
            'remote_id' => $reference,
        ]);

        foreach ($payments as $payment) {
            $orderId = (string) $payment->getOrderId();
            if (Notification::isForOrder($merchantReference, $orderId)) {
                return $orderId;
            }
        }

        return null;
    }

    /**
     * The scheduled checks (hook_cron): every open MPS payment whose next check is due — 10 min, 30 min, 1 h and
     * 6 h after it was opened — is settled. This is what settles an order when the shopper closes the tab on a
     * shop MPS cannot notify.
     *
     * @return int How many payments were read.
     */
    public function runScheduledChecks(): int
    {
        $gatewayIds = array_keys($this->entityTypeManager->getStorage('commerce_payment_gateway')->loadByProperties(['plugin' => 'mps']));
        if ([] === $gatewayIds) {
            return 0;
        }

        $paymentStorage = $this->entityTypeManager->getStorage('commerce_payment');
        $ids = $paymentStorage->getQuery()
            ->accessCheck(false)
            ->condition('payment_gateway', $gatewayIds, 'IN')
            ->condition('state', 'new')
            ->execute();

        $read = 0;
        $now = $this->time->getCurrentTime();
        foreach ($paymentStorage->loadMultiple($ids) as $payment) {
            $order = $payment->getOrder();
            $reference = (string) $payment->getRemoteId();
            $info = $order?->getData(self::PAYMENTS_KEY)[$reference] ?? null;
            if (null === $order || !is_array($info) || !Schedule::isDue((int) ($info['opened_at'] ?? 0), (int) ($info['checks'] ?? 0), $now)) {
                continue;
            }

            $this->settleOrder($order->id(), $reference, true);
            $read++;
        }

        return $read;
    }

    /**
     * Keeps a refund MPS accepted on the order, with its comment.
     */
    public function recordRefund(PaymentInterface $payment, array $refund, string $comment): void
    {
        /** @var \Drupal\commerce_order\OrderStorageInterface $storage */
        $storage = $this->entityTypeManager->getStorage('commerce_order');
        $orderId = (int) $payment->getOrderId();
        try {
            $order = $storage->loadForUpdate($orderId);
            if (null !== $order) {
                $refunds = $order->getData(self::REFUNDS_KEY) ?: [];
                $refunds[(string) ($refund['refundId'] ?? '')] = Refund::details($refund);
                $order->setData(self::REFUNDS_KEY, $refunds);
                $order->save();
                $this->comment($order, $comment);
            }
        } finally {
            $storage->releaseLock($orderId);
        }
    }

    /**
     * A line in the order's activity (Commerce Log, when it is enabled).
     */
    private function comment(OrderInterface $order, string $message): void
    {
        if ($this->moduleHandler->moduleExists('commerce_log')) {
            $this->entityTypeManager->getStorage('commerce_log')->generate($order, 'commerce_mps_note', ['message' => $message])->save();
        }
    }

    private static function euros(int $cents): string
    {
        return '€' . number_format($cents / 100, 2, ',', '.');
    }
}
