<?php
/**
 * Copyright Blokbay. Licensed under the MIT License, see LICENSE.txt.
 */
declare(strict_types=1);

namespace Blokbay\Tickets\Plugin;

use Blokbay\Payment\Model\Applier;
use Blokbay\Tickets\Model\Notes;
use Blokbay\Tickets\Model\Planner;
use Blokbay\Tickets\Model\Shares;
use Magento\Sales\Model\OrderFactory;

/**
 * Webhook of Blokbay_Payment (one URL for all modules): before an order with a split plan is invoiced, the wallets and
 * amounts of the paid payment must be exactly those of the plan; after the invoice the parts are written on the order
 * and the plan counts in the summary.
 */
class ApplierPlugin
{
    /**
     * @param OrderFactory $orderFactory
     * @param Planner $planner
     * @param Shares $shares
     * @param Notes $notes
     */
    public function __construct(
        private readonly OrderFactory $orderFactory,
        private readonly Planner $planner,
        private readonly Shares $shares,
        private readonly Notes $notes
    ) {
    }

    /**
     * Checks the recipients of a paid split payment.
     *
     * @param Applier $subject
     * @param callable $proceed
     * @param array $payment
     * @return string
     */
    public function aroundApply(Applier $subject, callable $proceed, array $payment)
    {
        if (($payment['status'] ?? '') !== 'paid' || empty($payment['reference'])) {
            return $proceed($payment);
        }
        $order = $this->orderFactory->create()->loadByIncrementId((string) $payment['reference']);
        $row = $order->getId() ? $this->planner->get((int) $order->getId()) : null;
        if (!$row) {
            return $proceed($payment);
        }
        $stored = $row['plan'];
        $got = $this->shares->paymentRecipients($payment);
        $ok = ($stored['mode'] ?? '') === 'split'
            ? $this->shares->sameRecipients($got, $this->shares->sentRecipients($stored['recipients'] ?? []))
            : $got === null;
        if (!$ok) {
            $this->notes->add($order, (string) __(
                'Blokbay Crypto Tickets: the payment does not match this order (amount or wallets). Check it in your Blokbay account; the order was not changed.'
            ));
            return 'mismatch';
        }
        $result = $proceed($payment);
        if ($result === 'paid' && $this->planner->markPaid((int) $order->getId())) {
            $currency = (string) $row['currency'];
            if (($stored['mode'] ?? '') === 'split') {
                $this->notes->add($order, (string) __(
                    'Blokbay Crypto Tickets: shares paid in the same transaction to: %1',
                    $this->planner->partsText($stored, $currency)
                ));
            } elseif (!empty($stored['recipients'])) {
                $this->notes->add($order, (string) __(
                    'Blokbay Crypto Tickets: paid in full to your wallet. Pay these parts yourself: %1',
                    $this->planner->partsText($stored, $currency)
                ));
            }
        }
        return $result;
    }
}
