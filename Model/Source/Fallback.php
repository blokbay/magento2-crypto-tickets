<?php
/**
 * Copyright Blokbay. Licensed under the MIT License, see LICENSE.txt.
 */
declare(strict_types=1);

namespace Blokbay\Tickets\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * What to do with an order that cannot be split.
 */
class Fallback implements OptionSourceInterface
{
    /**
     * @inheritdoc
     */
    public function toOptionArray()
    {
        return [
            ['value' => 'single', 'label' => __('Accept it: full payment to the main wallet, the parts are listed on the order to pay yourself')],
            ['value' => 'refuse', 'label' => __('Hide crypto payment for that cart')],
        ];
    }
}
