<?php

declare(strict_types=1);

namespace Drupal\commerce_mps\PluginForm;

use Drupal\commerce_mps\CallbackUrl;
use Drupal\commerce_mps\PaymentAttempt;
use Drupal\commerce_mps\Plugin\Commerce\PaymentGateway\Mps;
use Drupal\commerce_payment\Exception\PaymentGatewayException;
use Drupal\commerce_payment\PluginForm\PaymentOffsiteForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;

/**
 * The payment step: opens the order's MPS payment and sends the shopper to its checkoutUrl.
 *
 * POST /api/payments/internet/create with amount (cents), reference (the order ID), successUrl and failureUrl
 * (both Commerce's return page, telling them apart by ?result=), and callbackUrl when the shop is publicly
 * reachable over HTTPS. The Idempotency-Key is the order's current attempt (PaymentAttempt): loading the step
 * twice gets the one payment, a new attempt after a declined or abandoned payment gets a new one.
 */
class OffsiteRedirect extends PaymentOffsiteForm
{
    public function buildConfigurationForm(array $form, FormStateInterface $form_state)
    {
        $form = parent::buildConfigurationForm($form, $form_state);

        /** @var \Drupal\commerce_payment\Entity\PaymentInterface $payment */
        $payment = $this->entity;
        /** @var Mps $gateway */
        $gateway = $this->plugin;
        $order = $payment->getOrder();
        $amount = $payment->getAmount();

        if ('EUR' !== $amount->getCurrencyCode()) {
            throw new PaymentGatewayException('MPS takes payments in EUR only.');
        }

        $orderId = (string) $order->id();
        $cents = $gateway->cents($amount);
        $settlement = \Drupal::service('commerce_mps.settlement');
        $attempt = $order->getData(PaymentAttempt::DATA_KEY);
        $openReference = is_array($attempt) ? (string) ($attempt['paymentReference'] ?? '') : '';
        $idempotencyKey = PaymentAttempt::keyFor(
            is_array($attempt) ? $attempt : null,
            $orderId,
            $cents,
            '' !== $openReference && null !== $settlement->openPayment($order, $openReference),
        );

        $body = [
            'amount' => $cents,
            'reference' => $orderId,
            'successUrl' => $this->returnUrl($form['#return_url'], 'success'),
            'failureUrl' => $this->returnUrl($form['#return_url'], 'failure'),
        ];
        $callbackUrl = $gateway->getNotifyUrl()->toString();
        if (CallbackUrl::canReceiveWebhooks($callbackUrl)) {
            $body['callbackUrl'] = $callbackUrl;
        }

        // Kept before the call, so a resend after a lost answer carries the same key.
        if (!is_array($attempt) || ($attempt['key'] ?? null) !== $idempotencyKey) {
            $order->setData(PaymentAttempt::DATA_KEY, ['key' => $idempotencyKey, 'amount' => $cents]);
            $order->save();
        }

        try {
            $created = $gateway->api()->createPayment($body, $idempotencyKey);
        } catch (\Exception $e) {
            throw new PaymentGatewayException('MPS could not open a payment. Enable the debug log for details.', 0, $e);
        }

        if (empty($created['paymentReference']) || empty($created['checkoutUrl'])) {
            throw new PaymentGatewayException('MPS could not open a payment. Enable the debug log for details.');
        }

        $settlement->recordOpened($order, $gateway, (string) $created['paymentReference'], $idempotencyKey, $amount, $cents);

        // The checkoutUrl pays this payment for whoever holds it: it goes to the browser and nowhere else.
        return $this->buildRedirectForm($form, $form_state, (string) $created['checkoutUrl'], [], self::REDIRECT_GET);
    }

    private function returnUrl(string $returnUrl, string $result): string
    {
        return Url::fromUri($returnUrl, ['absolute' => true, 'query' => ['result' => $result]])->toString();
    }
}
