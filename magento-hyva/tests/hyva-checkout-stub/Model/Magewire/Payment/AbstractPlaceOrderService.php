<?php
declare(strict_types=1);

namespace Hyva\Checkout\Model\Magewire\Payment;

use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Model\Quote;

/**
 * NOT Hyvä Checkout's class: the members Mps_PaymentsHyva relies on, with the signatures Hyvä documents
 * (Place Order Service API) and other PSPs' open-source add-ons extend (mollie/magento2-hyva-checkout).
 * Placing the order through CartManagementInterface is what makes the checkout session remember it.
 */
abstract class AbstractPlaceOrderService
{
    public function __construct(protected CartManagementInterface $cartManagement)
    {
    }

    public function placeOrder(Quote $quote): int
    {
        return (int) $this->cartManagement->placeOrder($quote->getId());
    }

    public function canPlaceOrder(): bool
    {
        return true;
    }

    public function canRedirect(): bool
    {
        return true;
    }

    public function getRedirectUrl(Quote $quote, ?int $orderId = null): string
    {
        return '/checkout/onepage/success';
    }
}
