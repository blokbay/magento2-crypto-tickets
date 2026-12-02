<?php
/**
 * Copyright Blokbay. Licensed under the MIT License, see LICENSE.txt.
 */
declare(strict_types=1);

namespace Blokbay\Tickets\Block\Adminhtml;

use Blokbay\Tickets\Model\Config;
use Blokbay\Tickets\Model\Planner;
use Blokbay\Tickets\Model\Shares;
use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;

/**
 * Summary of paid orders with tickets, by currency and event.
 */
class Report extends Template
{
    public const PERIODS = [30, 90, 365, 0];

    /**
     * @param Context $context
     * @param Planner $planner
     * @param Shares $shares
     * @param Config $config
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly Planner $planner,
        private readonly Shares $shares,
        private readonly Config $config,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Days of the period shown (0 = all).
     *
     * @return int
     */
    public function getDays(): int
    {
        $days = (int) $this->getRequest()->getParam('days', 90);
        return in_array($days, self::PERIODS, true) ? $days : 90;
    }

    /**
     * Summary: currency => event key => name, qty, gross, orders, parts (wallet, name, auto, manual) in minor units.
     *
     * @return array
     */
    public function getSummary(): array
    {
        $days = $this->getDays();
        $sum = [];
        $main = $this->config->mainWallet();
        foreach ($this->planner->paidSince($days ? time() - $days * 86400 : 0) as $row) {
            $this->shares->addToSummary($sum, $row['plan'], (string) $row['currency'], $main);
        }
        return $sum;
    }

    /**
     * Amount in minor units as text with the currency.
     *
     * @param int $minor
     * @param string $currency
     * @return string
     */
    public function money(int $minor, string $currency): string
    {
        return $this->shares->minorStr($minor, $this->planner->decimals($currency)) . ' ' . $currency;
    }

    /**
     * Address of the page for a period.
     *
     * @param int $days
     * @return string
     */
    public function periodUrl(int $days): string
    {
        return $this->getUrl('*/*/index', ['days' => $days]);
    }
}
