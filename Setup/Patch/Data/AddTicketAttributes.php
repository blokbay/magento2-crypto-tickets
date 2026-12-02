<?php
/**
 * Copyright Blokbay. Licensed under the MIT License, see LICENSE.txt.
 */
declare(strict_types=1);

namespace Blokbay\Tickets\Setup\Patch\Data;

use Blokbay\Tickets\Model\Attribute\Backend\Partners;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Eav\Model\Entity\Attribute\Source\Boolean;
use Magento\Eav\Setup\EavSetupFactory;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Magento\Framework\Setup\Patch\PatchRevertableInterface;

/**
 * Product attributes of the revenue split: ticket flag, event, organizer and partners.
 */
class AddTicketAttributes implements DataPatchInterface, PatchRevertableInterface
{
    public const GROUP = 'Blokbay Crypto Ticket Split';
    public const ATTRIBUTES = ['blokbay_tk_ticket', 'blokbay_tk_event', 'blokbay_tk_org_name', 'blokbay_tk_org_wallet',
        'blokbay_tk_partners'];

    /**
     * @param ModuleDataSetupInterface $setup
     * @param EavSetupFactory $eavSetupFactory
     */
    public function __construct(
        private readonly ModuleDataSetupInterface $setup,
        private readonly EavSetupFactory $eavSetupFactory
    ) {
    }

    /**
     * @inheritdoc
     */
    public function apply()
    {
        $eav = $this->eavSetupFactory->create(['setup' => $this->setup]);
        $common = [
            'global' => Attribute::SCOPE_GLOBAL,
            'visible' => true,
            'required' => false,
            'user_defined' => true,
            'searchable' => false,
            'filterable' => false,
            'comparable' => false,
            'visible_on_front' => false,
            'used_in_product_listing' => true,
            'unique' => false,
            'group' => self::GROUP,
        ];
        $eav->addAttribute(Product::ENTITY, 'blokbay_tk_ticket', $common + [
            'type' => 'int',
            'label' => 'Event ticket',
            'input' => 'boolean',
            'source' => Boolean::class,
            'default' => '0',
            'sort_order' => 10,
            'note' => 'Counted in the summary of tickets sold by event.',
        ]);
        $eav->addAttribute(Product::ENTITY, 'blokbay_tk_event', $common + [
            'type' => 'varchar',
            'label' => 'Event',
            'input' => 'text',
            'sort_order' => 20,
            'note' => 'Products with the same event name are added up in the summary. Empty: the product name.',
        ]);
        $eav->addAttribute(Product::ENTITY, 'blokbay_tk_org_name', $common + [
            'type' => 'varchar',
            'label' => 'Organizer name',
            'input' => 'text',
            'sort_order' => 30,
        ]);
        $eav->addAttribute(Product::ENTITY, 'blokbay_tk_org_wallet', $common + [
            'type' => 'varchar',
            'label' => 'Organizer wallet (EVM, optional)',
            'input' => 'text',
            'sort_order' => 40,
            'note' => 'Empty: the organizer part goes to the main wallet of the store.',
        ]);
        $eav->addAttribute(Product::ENTITY, 'blokbay_tk_partners', $common + [
            'type' => 'text',
            'label' => 'Partners and shares',
            'input' => 'textarea',
            'backend' => Partners::class,
            'sort_order' => 50,
            'note' => 'One partner per line: name | wallet | percentage, for example: Venue | 0xAbC... | 30. Up to 6 partners; the organizer gets the rest.',
        ]);
        return $this;
    }

    /**
     * @inheritdoc
     */
    public function revert()
    {
        $eav = $this->eavSetupFactory->create(['setup' => $this->setup]);
        foreach (self::ATTRIBUTES as $code) {
            $eav->removeAttribute(Product::ENTITY, $code);
        }
    }

    /**
     * @inheritdoc
     */
    public static function getDependencies()
    {
        return [];
    }

    /**
     * @inheritdoc
     */
    public function getAliases()
    {
        return [];
    }
}
