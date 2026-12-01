<?php

declare(strict_types=1);

namespace Drupal\commerce_mps\Plugin\Commerce\PaymentGateway;

use Drupal\commerce_mps\Api;
use Drupal\commerce_mps\GatewayException;
use Drupal\commerce_mps\Notification;
use Drupal\commerce_mps\Outcome;
use Drupal\commerce_mps\Refund;
use Drupal\commerce_mps\Settlement;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Entity\PaymentInterface;
use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\OffsitePaymentGatewayBase;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\SupportsNotificationsInterface;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\SupportsRefundsInterface;
use Drupal\commerce_price\Price;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use GuzzleHttp\ClientInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * MPS: the shopper pays on the MPS-hosted checkout, and the order is settled from the payment as MPS reports it.
 *
 * The same flow as the Magento and WooCommerce plugins, in Drupal Commerce's shape: the payment step opens an
 * internet payment and sends the shopper to its checkoutUrl (PluginForm\OffsiteRedirect); the return, MPS's
 * signed webhook and the cron's scheduled checks all settle through Settlement::settle(); a refund from the
 * order's Payments tab goes to MPS's public refund API.
 *
 * @CommercePaymentGateway(
 *   id = "mps",
 *   label = @Translation("Powered by MPS"),
 *   display_label = @Translation("Powered by MPS"),
 *   forms = {
 *     "offsite-payment" = "Drupal\commerce_mps\PluginForm\OffsiteRedirect",
 *   },
 *   payment_type = "payment_default",
 *   requires_billing_information = FALSE,
 * )
 */
class Mps extends OffsitePaymentGatewayBase implements SupportsRefundsInterface, SupportsNotificationsInterface
{
    /** The gateway the module calls unless gateway_url says otherwise. */
    public const DEFAULT_GATEWAY_URL = 'https://gateway.mps-emi.com';

    /** How long a count of refused refund attempts is kept: a merchant tries again the same day or not at all. */
    private const REFUND_ATTEMPTS_LIFETIME = 86400;

    protected ClientInterface $httpClient;
    protected LoggerChannelInterface $logger;
    protected Settlement $settlement;
    protected KeyValueExpirableFactoryInterface $keyValueExpirable;

    public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition)
    {
        $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
        $instance->httpClient = $container->get('http_client');
        $instance->logger = $container->get('logger.channel.commerce_mps');
        $instance->settlement = $container->get('commerce_mps.settlement');
        $instance->keyValueExpirable = $container->get('keyvalue.expirable');

        return $instance;
    }

    public function defaultConfiguration()
    {
        return [
            'api_key' => '',
            'webhook_secret' => '',
            'gateway_url' => self::DEFAULT_GATEWAY_URL,
            'debug' => false,
        ] + parent::defaultConfiguration();
    }

    public function buildConfigurationForm(array $form, FormStateInterface $form_state)
    {
        $form = parent::buildConfigurationForm($form, $form_state);

        // The key decides test or live (mps_test_… is a test key); there is no separate mode to choose.
        $form['mode']['#access'] = false;

        $form['api_key'] = [
            '#type' => 'textfield',
            '#title' => $this->t('API key'),
            '#description' => $this->t('From the MPS platform, under Online › Get started. A key starting mps_test_ is a test key: the MPS checkout takes only the MPS test cards and no card is charged.'),
            '#default_value' => $this->configuration['api_key'],
            '#required' => true,
            '#maxlength' => 255,
            '#attributes' => ['autocomplete' => 'off'],
        ];
        $form['webhook_secret'] = [
            '#type' => 'textfield',
            '#title' => $this->t('Webhook signing secret'),
            '#description' => $this->t('Shown with your key in the MPS platform (whsec_…). With it, orders are confirmed the moment MPS is paid; without it, webhooks are ignored and orders are settled when the shopper returns and by the scheduled checks.'),
            '#default_value' => $this->configuration['webhook_secret'],
            '#maxlength' => 255,
            '#attributes' => ['autocomplete' => 'off'],
        ];
        $form['advanced'] = [
            '#type' => 'details',
            '#title' => $this->t('Advanced'),
        ];
        $form['advanced']['gateway_url'] = [
            '#type' => 'url',
            '#title' => $this->t('Gateway URL'),
            '#description' => $this->t('Leave as it is unless MPS asks you to change it.'),
            '#default_value' => $this->configuration['gateway_url'],
            '#required' => true,
        ];
        $form['advanced']['debug'] = [
            '#type' => 'checkbox',
            '#title' => $this->t('Debug log'),
            '#description' => $this->t('Log every call to MPS in the site log (channel commerce_mps). Never the API key, the signing secret or payment links.'),
            '#default_value' => $this->configuration['debug'],
        ];

        return $form;
    }

    public function validateConfigurationForm(array &$form, FormStateInterface $form_state)
    {
        parent::validateConfigurationForm($form, $form_state);
        if ($form_state->getErrors()) {
            return;
        }

        $values = $form_state->getValue($form['#parents']);
        $apiKey = trim((string) $values['api_key']);
        if (!preg_match('/^mps_(live|test)_\S+$/', $apiKey)) {
            $form_state->setError($form['api_key'], $this->t('An MPS API key starts with mps_live_ or mps_test_.'));
            return;
        }

        // Proves the key before it is saved: a payment that does not exist is read with it (404 = accepted).
        $api = new Api($this->httpClient, rtrim(trim((string) $values['advanced']['gateway_url']), '/'), $apiKey, $this->debugLog());
        try {
            $api->verifyCredentials();
        } catch (GatewayException $e) {
            if (in_array($e->getCode(), [401, 403], true)) {
                $form_state->setError($form['api_key'], $this->t('MPS refused the API key (@status). Create a new key in the MPS platform and paste it with its webhook signing secret.', ['@status' => $e->getCode()]));
                return;
            }
            $this->messenger()->addWarning($this->t('MPS could not be reached to check the key (@reason). It is saved; place a test order to check it.', ['@reason' => $e->getCode() ?: 'no answer']));
        }
    }

    public function submitConfigurationForm(array &$form, FormStateInterface $form_state)
    {
        parent::submitConfigurationForm($form, $form_state);
        if ($form_state->getErrors()) {
            return;
        }

        $values = $form_state->getValue($form['#parents']);
        $this->configuration['api_key'] = trim((string) $values['api_key']);
        $this->configuration['webhook_secret'] = trim((string) $values['webhook_secret']);
        $this->configuration['gateway_url'] = rtrim(trim((string) $values['advanced']['gateway_url']), '/');
        $this->configuration['debug'] = (bool) $values['advanced']['debug'];
        $this->configuration['mode'] = $this->isTestKey() ? 'test' : 'live';

        $this->messenger()->addStatus($this->isTestKey()
            ? $this->t('Connected to MPS with a test key. The MPS checkout shows a test-mode banner and takes only the MPS test cards: no card is charged and nothing is paid out. The key works until it is replaced or revoked.')
            : $this->t('Connected to MPS with a live key.'));
        if ('' === $this->configuration['webhook_secret']) {
            $this->messenger()->addWarning($this->t('No webhook signing secret: webhooks are ignored, and orders are settled when the shopper returns and by the scheduled checks.'));
        }
    }

    /**
     * Whether the configured key is a test key (mps_test_…): MPS test cards only, no card charged.
     */
    public function isTestKey(): bool
    {
        return str_starts_with((string) $this->configuration['api_key'], 'mps_test_');
    }

    public function getMode()
    {
        return $this->isTestKey() ? 'test' : 'live';
    }

    /**
     * Whether MPS can be offered: there is an API key to call it with.
     */
    public function hasApiKey(): bool
    {
        return '' !== (string) $this->configuration['api_key'];
    }

    /**
     * The gateway calls, with this gateway's key.
     */
    public function api(): Api
    {
        return new Api($this->httpClient, rtrim((string) ($this->configuration['gateway_url'] ?: self::DEFAULT_GATEWAY_URL), '/'), (string) $this->configuration['api_key'], $this->debugLog());
    }

    /**
     * The debug log: every call and every webhook when debug is on; warnings and errors always.
     */
    public function debugLog(): \Closure
    {
        return function (string $message, string $level = 'info'): void {
            if ('info' !== $level || !empty($this->configuration['debug'])) {
                $this->logger->log($level, '@message', ['@message' => $message]);
            }
        };
    }

    /**
     * An amount as MPS takes it: whole cents.
     */
    public function cents(Price $amount): int
    {
        return (int) $this->minorUnitsConverter->toMinorUnits($amount);
    }

    /**
     * The shopper is back from the MPS checkout, on the success or the failure URL. Which one is a hint for
     * what to show, never proof: the order is settled from the payment as MPS reads it.
     *
     * Paid (or partly approved): checkout completes and Commerce places the order. Still open and back on the
     * success URL: checkout completes too, and the webhook or a scheduled check confirms the payment. Failed,
     * abandoned, or still open on the failure URL: back to the review step, the cart intact, to pay again.
     */
    public function onReturn(OrderInterface $order, Request $request)
    {
        $result = (string) $request->query->get('result');
        // The return page loaded the order for update: its lock is the settlement's.
        $outcome = $this->settlement->settle($order, false, false);
        $this->debugLog()(sprintf('Shopper returned for order %s on the %s URL; outcome %s', $order->id(), $result ?: '-', $outcome));

        if (in_array($outcome, [Outcome::PAID, Outcome::PARTIAL], true)) {
            return;
        }
        if (Outcome::PENDING === $outcome && 'success' === $result) {
            return;
        }

        $this->messenger()->addError($this->t('Your payment was not completed. Please try again or choose another payment method.'));
        throw new PaymentGatewayException(sprintf('MPS payment for order %s not completed: %s', $order->id(), $outcome));
    }

    /**
     * MPS's notification that a payment arrived. Answered 200 whenever it was understood, including for a payment
     * this shop does not know, so MPS does not keep retrying something nobody will act on. Without a signing
     * secret it is ignored: MPS sends none for such a key, and the return and the scheduled checks settle.
     */
    public function onNotify(Request $request)
    {
        $body = (string) $request->getContent();
        $log = $this->debugLog();

        switch (Notification::decide((string) $this->configuration['webhook_secret'], $body, (string) $request->headers->get('X-Mps-Timestamp'), (string) $request->headers->get('X-Mps-Signature'), $this->time->getCurrentTime())) {
            case Notification::IGNORE:
                $log('Webhook ignored: no signing secret configured');
                return new Response('', 200);

            case Notification::REFUSE:
                $log('Webhook refused: signature or timestamp does not match', 'warning');
                return new Response('', 401);
        }

        $event = json_decode($body, true);
        $reference = Notification::field($event, 'paymentReference');
        $orderId = '' === $reference ? null : $this->settlement->findOrderId((string) $this->parentEntity->id(), $reference, Notification::field($event, 'merchantReference'));

        $log(sprintf(
            'Webhook %s for payment %s: %s',
            (string) $request->headers->get('X-Mps-Delivery-Id') ?: '-',
            '' === $reference ? '-' : $reference,
            null === $orderId ? 'no order of this shop' : 'order ' . $orderId
        ));

        if (null !== $orderId) {
            // The notification only says "look"; what the payment is comes from reading it.
            $this->settlement->settleOrder($orderId, $reference);
        }

        return new Response('', 200);
    }

    /**
     * Refunds (part of) a payment through MPS: POST /api/payments/{paymentReference}/refunds.
     *
     * MPS accepting the refund is what records it: anything else throws, with a message for the merchant, and
     * nothing is refunded in Commerce. A refund MPS accepted is pending at first — every refund, live or test, is
     * held 4 hours (cancelableUntil), cancelable in MPS, before it is sent — and is recorded as it is: the amount
     * is reserved for it in MPS.
     */
    public function refundPayment(PaymentInterface $payment, ?Price $amount = null)
    {
        $this->assertPaymentState($payment, ['completed', 'partially_refunded']);
        $amount = $amount ?: $payment->getAmount();
        $this->assertRefundAmount($payment, $amount);

        $paymentReference = (string) $payment->getRemoteId();
        if ('' === $paymentReference) {
            throw new PaymentGatewayException((string) $this->t('This payment has no MPS payment reference to refund.'));
        }
        if (!$this->hasApiKey()) {
            throw new PaymentGatewayException((string) $this->t('Refunds go through MPS with an API key, and this gateway has none. Paste an API key from the MPS platform (Online › Get started) in the payment gateway settings.'));
        }

        $cents = $this->cents($amount);
        $refundedBefore = $payment->getRefundedAmount();
        $before = $refundedBefore ? $this->cents($refundedBefore) : 0;
        $attempts = $this->keyValueExpirable->get('commerce_mps_refund_attempts');
        $attemptsKey = hash('sha256', $paymentReference . '|' . $before . '|' . $cents);
        $attempt = (int) $attempts->get($attemptsKey, 0);
        $idempotencyKey = Refund::idempotencyKey($paymentReference, $before, $cents, $attempt);

        try {
            $refund = $this->api()->createRefund($paymentReference, Refund::request($cents), $idempotencyKey);
        } catch (GatewayException $e) {
            throw new PaymentGatewayException($this->refusal($e, $paymentReference), $e->getCode(), $e);
        }

        $refundId = is_string($refund['refundId'] ?? null) ? $refund['refundId'] : '';
        if ('' === $refundId) {
            throw new PaymentGatewayException((string) $this->t('MPS did not confirm the refund. Check the payment in MPS before trying again.'));
        }

        $status = Refund::status($refund);
        $this->debugLog()(sprintf('Refund %s of payment %s (key %s): %s', $refundId, $paymentReference, $idempotencyKey, $status));

        if (Refund::FAILED === $status || Refund::CANCELED === $status) {
            // MPS frees a refused amount, but would answer this key with this refusal again: the next try is new.
            $attempts->setWithExpire($attemptsKey, $attempt + 1, self::REFUND_ATTEMPTS_LIFETIME);

            throw new PaymentGatewayException(Refund::FAILED === $status
                ? (string) $this->t('MPS refused the refund (@reason). Nothing was refunded.', ['@reason' => is_string($refund['failureReason'] ?? null) ? $refund['failureReason'] : 'unknown'])
                : (string) $this->t('MPS refund @id was canceled. Nothing was refunded.', ['@id' => $refundId]));
        }

        $newRefunded = $refundedBefore ? $refundedBefore->add($amount) : $amount;
        $payment->setState($newRefunded->lessThan($payment->getAmount()) ? 'partially_refunded' : 'refunded');
        $payment->setRefundedAmount($newRefunded);
        $payment->save();

        $comment = $this->refundComment($refund);
        $this->settlement->recordRefund($payment, $refund, $comment);
        $this->messenger()->addStatus($comment);
    }

    /**
     * The order comment for a refund MPS accepted.
     */
    private function refundComment(array $refund): string
    {
        $refundId = (string) ($refund['refundId'] ?? '');

        if (Refund::REFUNDED === Refund::status($refund)) {
            return (string) $this->t('MPS refund @id refunded.', ['@id' => $refundId]);
        }

        $until = Refund::time(is_string($refund['cancelableUntil'] ?? null) ? $refund['cancelableUntil'] : null);

        return '' === $until
            ? (string) $this->t('MPS refund @id is being processed.', ['@id' => $refundId])
            : (string) $this->t('MPS refund @id is being processed. It is sent after @until and can be canceled in MPS until then.', ['@id' => $refundId, '@until' => $until]);
    }

    /**
     * Why MPS refused, for the merchant refunding the payment.
     */
    private function refusal(GatewayException $e, string $paymentReference): string
    {
        return (string) match (Refund::refusal($e->getCode())) {
            Refund::REFUSED_INVALID => '' !== ($errors = Refund::errors($e->responseBody))
                ? $this->t('MPS refused the refund: @errors', ['@errors' => $errors])
                : $this->t('MPS refused the refund. Check the amount against what is left to refund of the payment.'),
            Refund::REFUSED_KEY => $this->t('MPS did not accept the API key. Check it in the payment gateway settings.'),
            Refund::REFUSED_SCOPE => $this->t('Your MPS API key may not refund: it lacks the payments:refund permission. A live key has it only when MPS granted it: ask MPS to grant it to your key. A test key always has it. Nothing was refunded.'),
            Refund::REFUSED_UNKNOWN_PAYMENT => $this->t('MPS does not know payment @reference for this API key. A test key cannot refund a live payment, nor a live key a test payment.', ['@reference' => $paymentReference]),
            Refund::REFUSED_BUSY => $this->t('MPS cannot refund payment @reference right now: it is not paid yet, or another refund of it is being made. Try again in a moment.', ['@reference' => $paymentReference]),
            default => $this->t('MPS did not answer. The refund may still have been made: try again with the same amount, it is never refunded twice. Or check the payment in MPS.'),
        };
    }
}
