<?php
/**
 * Copyright Blokbay. Licensed under the MIT License, see LICENSE.txt.
 */
declare(strict_types=1);

namespace Blokbay\Tickets\Model;

use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Status\HistoryFactory;
use Psr\Log\LoggerInterface;

/**
 * Order comments written without saving the order (the order is saved by the payment module at the same time).
 */
class Notes
{
    /**
     * @param OrderStatusHistoryRepositoryInterface $history
     * @param HistoryFactory $historyFactory
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly OrderStatusHistoryRepositoryInterface $history,
        private readonly HistoryFactory $historyFactory,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Adds a comment to an order.
     *
     * @param Order $order
     * @param string $text
     * @return void
     */
    public function add(Order $order, string $text): void
    {
        try {
            $h = $this->historyFactory->create();
            $h->setParentId((int) $order->getId())
                ->setComment($text)
                ->setEntityName('order')
                ->setStatus((string) $order->getStatus())
                ->setIsCustomerNotified(0)
                ->setIsVisibleOnFront(0);
            $this->history->save($h);
        } catch (\Exception $e) {
            $this->logger->warning('Blokbay Crypto Tickets: ' . $e->getMessage());
        }
    }
}
