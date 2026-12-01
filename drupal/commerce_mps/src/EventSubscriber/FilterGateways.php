<?php

declare(strict_types=1);

namespace Drupal\commerce_mps\EventSubscriber;

use Drupal\commerce_mps\Plugin\Commerce\PaymentGateway\Mps;
use Drupal\commerce_payment\Event\FilterPaymentGatewaysEvent;
use Drupal\commerce_payment\Event\PaymentEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Offers MPS at checkout only where it can take the payment: an order in EUR, and a gateway with an API key.
 */
class FilterGateways implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [PaymentEvents::FILTER_PAYMENT_GATEWAYS => 'onFilter'];
    }

    public function onFilter(FilterPaymentGatewaysEvent $event): void
    {
        $currency = $event->getOrder()->getTotalPrice()?->getCurrencyCode();

        $event->setPaymentGateways(array_filter(
            $event->getPaymentGateways(),
            static function ($gateway) use ($currency): bool {
                $plugin = $gateway->getPlugin();

                if (!$plugin instanceof Mps) {
                    return true;
                }

                return 'EUR' === $currency && $plugin->hasApiKey();
            }
        ));
    }
}
