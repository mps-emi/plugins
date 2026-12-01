<?php
declare(strict_types=1);

namespace Hyva\Checkout\Model\Magewire\Payment;

/**
 * NOT Hyvä Checkout's class: the provider's DI argument (placeOrderServiceList, keyed by method code), so
 * setup:di:compile checks the add-on's etc/frontend/di.xml against it.
 */
class PlaceOrderServiceProvider
{
    /** @param AbstractPlaceOrderService[] $placeOrderServiceList */
    public function __construct(private readonly array $placeOrderServiceList = [])
    {
    }

    public function getByCode(string $code): ?AbstractPlaceOrderService
    {
        return $this->placeOrderServiceList[$code] ?? null;
    }
}
