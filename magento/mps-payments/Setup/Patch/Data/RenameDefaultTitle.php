<?php
declare(strict_types=1);

namespace Mps\Payments\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * 1.0.1: the payment method is called "Powered by MPS". A title stored in core_config_data that still equals the
 * old default "MPS" is replaced, in every scope; a title the merchant chose is kept, and a scope with no stored
 * title takes the new default from etc/config.xml.
 */
class RenameDefaultTitle implements DataPatchInterface
{
    private const TITLE = 'payment/mps_payments/title';
    private const OLD_DEFAULT = 'MPS';
    private const NEW_DEFAULT = 'Powered by MPS';

    public function __construct(private readonly ModuleDataSetupInterface $setup)
    {
    }

    public function apply(): self
    {
        $this->setup->getConnection()->update(
            $this->setup->getTable('core_config_data'),
            ['value' => self::NEW_DEFAULT],
            ['path = ?' => self::TITLE, 'value = ?' => self::OLD_DEFAULT],
        );

        return $this;
    }

    public static function getDependencies(): array
    {
        return [];
    }

    public function getAliases(): array
    {
        return [];
    }
}
