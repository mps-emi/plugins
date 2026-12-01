<?php
declare(strict_types=1);

namespace Mps\PaymentsHyva\Model;

use Hyva\Checkout\Model\Magewire\Payment\AbstractPlaceOrderService;
use Magento\Framework\UrlInterface;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Model\Quote;

/**
 * Hyvä Checkout's Place Order Service for mps_payments: the parent places the order (in Pending Payment, as
 * Mps_Payments' InitializeCommand leaves it, and remembered in the checkout session as its last order), then
 * the browser goes to Mps_Payments' own mpspayments/checkout/redirect — the same controller the Luma renderer
 * sends it to. That controller opens the payment and sends the shopper on to MPS; when MPS cannot open it, it
 * cancels the order, restores the cart and shows the message. Nothing of that is repeated here.
 */
class PlaceOrderService extends AbstractPlaceOrderService
{
    /** Mps_Payments' controller that opens the payment for the order just placed (Controller/Checkout/Redirect). */
    public const REDIRECT_ROUTE = 'mpspayments/checkout/redirect';

    public function __construct(
        CartManagementInterface $cartManagement,
        private readonly UrlInterface $url,
    ) {
        parent::__construct($cartManagement);
    }

    public function canRedirect(): bool
    {
        return true;
    }

    public function getRedirectUrl(Quote $quote, ?int $orderId = null): string
    {
        return $this->url->getUrl(self::REDIRECT_ROUTE);
    }
}
