<?php
/**
 * Copyright Blokbay. Licensed under the MIT License, see LICENSE.txt.
 */
declare(strict_types=1);

namespace Blokbay\Tickets\Plugin;

use Blokbay\Payment\Model\Blokbay;
use Blokbay\Tickets\Model\Config;
use Blokbay\Tickets\Model\Planner;
use Blokbay\Tickets\Model\Shares;
use Magento\Payment\Model\MethodList;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Model\Quote;

/**
 * With the "refuse" setting, crypto payment is hidden for a cart that cannot be split.
 */
class MethodListPlugin
{
    /**
     * @param Config $config
     * @param Planner $planner
     * @param Shares $shares
     */
    public function __construct(
        private readonly Config $config,
        private readonly Planner $planner,
        private readonly Shares $shares
    ) {
    }

    /**
     * Removes the Blokbay method when the cart cannot be split.
     *
     * @param MethodList $subject
     * @param array $methods
     * @param CartInterface|null $quote
     * @return array
     */
    public function afterGetAvailableMethods(MethodList $subject, $methods, ?CartInterface $quote = null)
    {
        if (!is_array($methods) || !$quote instanceof Quote) {
            return $methods;
        }
        $storeId = (int) $quote->getStoreId();
        if (!$this->config->isActive($storeId) || !$this->config->refuse($storeId)) {
            return $methods;
        }
        $currency = strtoupper((string) $quote->getQuoteCurrencyCode());
        $dec = $this->planner->decimals($currency);
        if (!$this->planner->hasShares($this->planner->lines($quote, $dec))) {
            return $methods;
        }
        $plan = $this->planner->plan($quote, $this->shares->toMinor($quote->getGrandTotal(), $dec), $currency);
        if ($plan['mode'] === 'single' || ($plan['mode'] === 'split' && !$this->config->splitOff())) {
            return $methods;
        }
        return array_values(array_filter($methods, static function ($m) {
            return $m->getCode() !== Blokbay::CODE;
        }));
    }
}
