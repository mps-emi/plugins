<?php
declare(strict_types=1);

namespace Mps\PaymentsHyva\ViewModel;

use Magento\Framework\View\Element\Block\ArgumentInterface;
use Mps\Payments\Model\Config;
use Mps\Payments\Model\Ui\ConfigProvider;

/**
 * What the MPS method shows in Hyvä Checkout once selected: the same description the Luma renderer shows
 * (Mps_Payments' ConfigProvider, translated default or the merchant's text), and whether the shop runs on a
 * test key, so a shopper is not surprised by the MPS test-mode banner.
 */
class MethodNotice implements ArgumentInterface
{
    public function __construct(
        private readonly ConfigProvider $configProvider,
        private readonly Config $config,
    ) {
    }

    public function instructions(): string
    {
        return (string) ($this->configProvider->getConfig()['payment'][Config::METHOD_CODE]['instructions'] ?? '');
    }

    public function isTestKey(): bool
    {
        return $this->config->isTestKey();
    }
}
