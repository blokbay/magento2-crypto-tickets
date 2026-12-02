<?php
/**
 * Copyright Blokbay. Licensed under the MIT License, see LICENSE.txt.
 */
declare(strict_types=1);

namespace Blokbay\Tickets\Plugin;

use Blokbay\Payment\Model\Api;
use Blokbay\Payment\Model\Blokbay;
use Blokbay\Tickets\Model\Config;
use Blokbay\Tickets\Model\Notes;
use Blokbay\Tickets\Model\Planner;
use Blokbay\Tickets\Model\Shares;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Psr\Log\LoggerInterface;

/**
 * Adds the "split" field to the Blokbay payment of an order with shares (checkout of Blokbay_Payment, renewal links).
 *
 * When the order cannot be split (split not active on the account: "split_unavailable", order below 10 USD, share
 * below 1 USD, more than 7 wallets) the payment goes in full to the wallet of the account and the order gets a comment
 * with the parts to pay by hand, or, with the "refuse" setting, no payment is created.
 */
class ApiPlugin
{
    /**
     * Refusals of the service after which a normal payment is still created.
     */
    private const SOFT = ['split_unavailable', 'amount', 'min', 'rest', 'too_many', 'blocked', 'others',
        'wallet_reserved', 'wallet_token'];

    /**
     * @param OrderFactory $orderFactory
     * @param Config $config
     * @param Planner $planner
     * @param Shares $shares
     * @param Notes $notes
     * @param Json $json
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly OrderFactory $orderFactory,
        private readonly Config $config,
        private readonly Planner $planner,
        private readonly Shares $shares,
        private readonly Notes $notes,
        private readonly Json $json,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Creates a split payment when the order has shares.
     *
     * @param Api $subject
     * @param callable $proceed
     * @param array $data
     * @param string $idempotencyKey
     * @return array
     */
    public function aroundCreatePayment(Api $subject, callable $proceed, array $data, string $idempotencyKey)
    {
        $order = $this->order($data);
        if (!$order) {
            return $proceed($data, $idempotencyKey);
        }
        $storeId = (int) $order->getStoreId();
        $currency = strtoupper((string) ($data['currency'] ?? $order->getOrderCurrencyCode()));
        $dec = $this->planner->decimals($currency);
        if (!$this->planner->hasShares($this->planner->lines($order, $dec))) {
            return $proceed($data, $idempotencyKey);
        }
        $main = $this->config->mainWallet($storeId);
        $plan = $this->planner->plan($order, $this->shares->toMinor($data['amount'] ?? 0, $dec), $currency);
        $reason = $plan['mode'] === 'manual' ? (string) $plan['error'] : '';
        if ($plan['mode'] === 'split' && $this->config->splitOff()) {
            $reason = 'split_unavailable';
        }
        if ($plan['mode'] === 'split' && $reason === '') {
            $fields = $data + ['split' => $this->shares->apiSplit($plan, $dec)];
            $want = $this->shares->sentRecipients($fields['split']);
            $key = substr($idempotencyKey, 0, 88) . '-' . substr(hash('sha256', $this->json->serialize($fields['split'])), 0, 10);
            $res = $proceed($fields, $key);
            if (!empty($res['id']) && (($res['status'] ?? '') === 'expired'
                || !$this->shares->sameRecipients($this->shares->paymentRecipients($res), $want))
            ) {
                $res = $proceed($fields, substr($key, 0, 85) . '-' . time());
            }
            if (!empty($res['id']) && $this->shares->sameRecipients($this->shares->paymentRecipients($res), $want)) {
                $this->config->setSplitOff(false);
                $this->planner->save(
                    $order,
                    (string) $res['id'],
                    $currency,
                    $this->shares->storedPlan($plan, $dec, true, '', $main)
                );
                return $res;
            }
            $reason = is_scalar($res['error'] ?? null) && (string) $res['error'] !== '' ? (string) $res['error']
                : 'error';
            if ($reason === 'split_unavailable') {
                $this->config->setSplitOff(true);
            }
            $this->logger->warning('Blokbay Crypto Tickets: order ' . $order->getIncrementId() . ' not split: '
                . $reason);
            if (!in_array($reason, self::SOFT, true)) {
                return is_array($res) ? $res : ['error' => $reason];
            }
        }
        if ($reason !== '' && $this->config->refuse($storeId)) {
            return ['error' => 'split_refused'];
        }
        $res = $proceed($data, $idempotencyKey);
        if (!empty($res['id'])) {
            $stored = $this->shares->storedPlan($plan, $dec, false, $reason, $main);
            $this->planner->save($order, (string) $res['id'], $currency, $stored);
            if ($reason !== '' && $stored['recipients']) {
                $this->notes->add($order, (string) __(
                    'Blokbay Crypto Tickets: this order is not split automatically (%1). The payment goes in full to the wallet of your Blokbay account; pay these parts yourself: %2',
                    $this->planner->reasonText($reason),
                    $this->planner->partsText($stored, $currency)
                ));
            }
        }
        return $res;
    }

    /**
     * Order of the payment fields (Blokbay method, module enabled), or null.
     *
     * @param array $data
     * @return Order|null
     */
    private function order(array $data): ?Order
    {
        if (isset($data['split']) || empty($data['reference']) || !is_scalar($data['reference'])) {
            return null;
        }
        $order = $this->orderFactory->create()->loadByIncrementId((string) $data['reference']);
        $payment = $order->getId() ? $order->getPayment() : null;
        if (!$payment || $payment->getMethod() !== Blokbay::CODE || !$this->config->isActive((int) $order->getStoreId())) {
            return null;
        }
        return $order;
    }
}
