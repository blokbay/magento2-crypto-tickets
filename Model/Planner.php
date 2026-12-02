<?php
/**
 * Copyright Blokbay. Licensed under the MIT License, see LICENSE.txt.
 */
declare(strict_types=1);

namespace Blokbay\Tickets\Model;

use Blokbay\Payment\Model\Api;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;

/**
 * Split plan of an order or a cart, and its storage (table blokbay_ticket_plan, one row per order).
 */
class Planner
{
    private const TABLE = 'blokbay_ticket_plan';

    /**
     * @param Shares $shares
     * @param Config $config
     * @param ResourceConnection $resource
     * @param Json $json
     */
    public function __construct(
        private readonly Shares $shares,
        private readonly Config $config,
        private readonly ResourceConnection $resource,
        private readonly Json $json
    ) {
    }

    /**
     * Decimals of a currency accepted by Blokbay.
     *
     * @param string $currency
     * @return int
     */
    public function decimals(string $currency): int
    {
        return Api::CURRENCIES[strtoupper($currency)] ?? 2;
    }

    /**
     * Lines of an order or a cart: event, ticket flag, quantity, amount with tax after discounts, shares.
     *
     * @param Order|Quote $source
     * @param int $dec
     * @return array[]
     */
    public function lines($source, int $dec): array
    {
        $lines = [];
        foreach ($source->getAllVisibleItems() as $item) {
            $product = $item->getProduct();
            if (!$product) {
                continue;
            }
            $event = trim((string) $product->getData('blokbay_tk_event'));
            $qty = $source instanceof Order ? $item->getQtyOrdered() : $item->getQty();
            $gross = (float) $item->getRowTotal() + (float) $item->getTaxAmount()
                + (float) $item->getDiscountTaxCompensationAmount() - (float) $item->getDiscountAmount();
            $lines[] = [
                'event' => $event !== '' ? 'e:' . strtolower($event) : 'p:' . (int) $item->getProductId(),
                'event_name' => $event !== '' ? $event : (string) $item->getName(),
                'ticket' => (int) $product->getData('blokbay_tk_ticket') === 1,
                'qty' => (int) $qty,
                'gross' => $this->shares->toMinor($gross, $dec),
                'config' => $this->config->productConfig($product),
            ];
        }
        return $lines;
    }

    /**
     * True when at least one line has shares or its own organizer wallet.
     *
     * @param array $lines
     * @return bool
     */
    public function hasShares(array $lines): bool
    {
        foreach ($lines as $l) {
            if (!empty($l['config']['partners']) || !empty($l['config']['organizer_wallet'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Split plan of an order or a cart.
     *
     * @param Order|Quote $source
     * @param int $total
     * @param string $currency
     * @return array
     */
    public function plan($source, int $total, string $currency): array
    {
        $storeId = (int) $source->getStoreId();
        return $this->shares->plan([
            'total' => $total,
            'currency' => $currency,
            'main_wallet' => $this->config->mainWallet($storeId),
            'main_name' => $this->config->mainName($storeId),
            'lines' => $this->lines($source, $this->decimals($currency)),
        ]);
    }

    /**
     * Saves the plan of an order (replaces the previous one).
     *
     * @param Order $order
     * @param string $paymentId
     * @param string $currency
     * @param array $stored
     * @return void
     */
    public function save(Order $order, string $paymentId, string $currency, array $stored): void
    {
        $this->resource->getConnection()->insertOnDuplicate(
            $this->resource->getTableName(self::TABLE),
            [
                'order_id' => (int) $order->getId(),
                'increment_id' => (string) $order->getIncrementId(),
                'payment_id' => $paymentId,
                'currency' => strtoupper($currency),
                'mode' => (string) $stored['mode'],
                'reason' => (string) $stored['reason'],
                'plan' => $this->json->serialize($stored),
                'paid_at' => 0,
            ],
            ['increment_id', 'payment_id', 'currency', 'mode', 'reason', 'plan']
        );
    }

    /**
     * Stored plan row of an order (plan decoded), or null.
     *
     * @param int $orderId
     * @return array|null
     */
    public function get(int $orderId): ?array
    {
        $db = $this->resource->getConnection();
        $row = $db->fetchRow(
            $db->select()->from($this->resource->getTableName(self::TABLE))->where('order_id = ?', $orderId)
        );
        if (!$row) {
            return null;
        }
        try {
            $row['plan'] = $this->json->unserialize((string) $row['plan']);
        } catch (\InvalidArgumentException $e) {
            return null;
        }
        return is_array($row['plan']) ? $row : null;
    }

    /**
     * Marks the plan of an order as paid (once); false when it was already marked.
     *
     * @param int $orderId
     * @return bool
     */
    public function markPaid(int $orderId): bool
    {
        return $this->resource->getConnection()->update(
            $this->resource->getTableName(self::TABLE),
            ['paid_at' => time()],
            ['order_id = ?' => $orderId, 'paid_at = ?' => 0]
        ) > 0;
    }

    /**
     * Paid plans since a time (0 = all), newest first, at most $limit.
     *
     * @param int $since
     * @param int $limit
     * @return array[]
     */
    public function paidSince(int $since, int $limit = 5000): array
    {
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll(
            $db->select()->from($this->resource->getTableName(self::TABLE))
                ->where('paid_at > ?', max(0, $since))->order('paid_at DESC')->limit($limit)
        );
        $out = [];
        foreach ($rows as $row) {
            try {
                $row['plan'] = $this->json->unserialize((string) $row['plan']);
            } catch (\InvalidArgumentException $e) {
                continue;
            }
            if (is_array($row['plan'])) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /**
     * Wallets and amounts of a stored plan as text, for order comments.
     *
     * @param array $stored
     * @param string $currency
     * @return string
     */
    public function partsText(array $stored, string $currency): string
    {
        $out = [];
        foreach ($stored['recipients'] as $r) {
            $who = (string) $r['name'] !== '' ? $r['name'] . ' ' : '';
            $short = substr((string) $r['wallet'], 0, 6) . '...' . substr((string) $r['wallet'], -4);
            $out[] = $who . '(' . $short . '): '
                . (!empty($r['rest']) ? (string) __('the rest, minus the 1% fee') : $r['amount'] . ' ' . $currency);
        }
        return implode('; ', $out);
    }

    /**
     * Why an order could not be split, for the order comment.
     *
     * @param string $code
     * @return string
     */
    public function reasonText(string $code): string
    {
        $texts = [
            'split_unavailable' => __('automatic split is not active on your Blokbay account yet'),
            'main_wallet' => __('the main wallet is not set in the settings'),
            'too_many' => __('more than 7 wallets in one order'),
            'amount' => __('the order is below 10 USD (or the equivalent)'),
            'min' => __('a share is below 1 USD (or the equivalent)'),
            'rest' => __('a share is below 1 USD (or the equivalent)'),
            'one_wallet' => __('the whole order goes to one wallet that is not the main wallet'),
            'blocked' => __('a wallet is blocked by the issuer of the coin'),
        ];
        return (string) ($texts[$code] ?? __('the split was refused by Blokbay'));
    }
}
