<?php
/**
 * Copyright Blokbay. Licensed under the MIT License, see LICENSE.txt.
 */
declare(strict_types=1);

namespace Blokbay\Tickets\Model;

use Magento\Catalog\Model\Product;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * Settings of the module and shares of products.
 */
class Config
{
    private const PATH = 'blokbay_tickets/general/';
    private const OFF_CACHE = 'blokbay_tickets_split_off';

    /**
     * @param ScopeConfigInterface $scope
     * @param Shares $shares
     * @param Wallet $wallet
     * @param CacheInterface $cache
     */
    public function __construct(
        private readonly ScopeConfigInterface $scope,
        private readonly Shares $shares,
        private readonly Wallet $wallet,
        private readonly CacheInterface $cache
    ) {
    }

    /**
     * True when the module is enabled.
     *
     * @param int|null $storeId
     * @return bool
     */
    public function isActive(?int $storeId = null): bool
    {
        return $this->scope->isSetFlag(self::PATH . 'active', ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * Main wallet of the store (checksummed) or ''.
     *
     * @param int|null $storeId
     * @return string
     */
    public function mainWallet(?int $storeId = null): string
    {
        return $this->wallet->normalize(
            (string) $this->scope->getValue(self::PATH . 'main_wallet', ScopeInterface::SCOPE_STORE, $storeId)
        );
    }

    /**
     * Name shown for the main wallet.
     *
     * @param int|null $storeId
     * @return string
     */
    public function mainName(?int $storeId = null): string
    {
        return $this->shares->cleanName(
            (string) $this->scope->getValue(self::PATH . 'main_name', ScopeInterface::SCOPE_STORE, $storeId)
        );
    }

    /**
     * True when orders that cannot be split are refused (crypto payment hidden for that cart).
     *
     * @param int|null $storeId
     * @return bool
     */
    public function refuse(?int $storeId = null): bool
    {
        return (string) $this->scope->getValue(self::PATH . 'fallback', ScopeInterface::SCOPE_STORE, $storeId)
            === 'refuse';
    }

    /**
     * True when the split was refused by the account in the last hour (orders are then sent as normal payments).
     *
     * @return bool
     */
    public function splitOff(): bool
    {
        return (bool) $this->cache->load(self::OFF_CACHE);
    }

    /**
     * Remembers for one hour that the split is not active on the account.
     *
     * @param bool $off
     * @return void
     */
    public function setSplitOff(bool $off): void
    {
        if ($off) {
            $this->cache->save('1', self::OFF_CACHE, [], 3600);
        } else {
            $this->cache->remove(self::OFF_CACHE);
        }
    }

    /**
     * Partner lines "name | wallet | share" as rows.
     *
     * @param string $text
     * @return array[]
     */
    public function parseLines(string $text): array
    {
        $rows = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = array_map('trim', preg_split('/\s*[|;\t]\s*/', trim($line)) ?: []);
            if (count($cells) === 2) {
                array_unshift($cells, '');
            }
            $rows[] = ['name' => $cells[0] ?? '', 'wallet' => $cells[1] ?? '', 'share' => $cells[2] ?? ''];
        }
        return $rows;
    }

    /**
     * Partners as lines "name | wallet | share".
     *
     * @param array $partners
     * @return string
     */
    public function formatLines(array $partners): string
    {
        $out = [];
        foreach ($partners as $p) {
            $out[] = $p['name'] . ' | ' . $p['wallet'] . ' | ' . $this->shares->pct((int) $p['bps']);
        }
        return implode("\n", $out);
    }

    /**
     * Shares of a product, or [] when it has none (or they are not valid).
     *
     * @param Product|null $product
     * @return array
     */
    public function productConfig($product): array
    {
        if (!$product instanceof Product) {
            return [];
        }
        $res = $this->shares->normalize([
            'organizer_name' => (string) $product->getData('blokbay_tk_org_name'),
            'organizer_wallet' => (string) $product->getData('blokbay_tk_org_wallet'),
            'partners' => $this->parseLines((string) $product->getData('blokbay_tk_partners')),
        ]);
        return $res['config'] ?? [];
    }

    /**
     * Error message of a share check.
     *
     * @param string $code
     * @param int $row
     * @return string
     */
    public function errorText(string $code, int $row): string
    {
        $texts = [
            'wallet_format' => __('the wallet is not an EVM address (0x followed by 40 characters).'),
            'wallet_checksum' => __('the wallet has a typing error (wrong checksum): copy it again from the wallet.'),
            'wallet_zero' => __('the zero address cannot receive funds.'),
            'wallet_empty' => __('the wallet is missing.'),
            'duplicate' => __('the same wallet appears twice.'),
            'share' => __('the share must be a percentage above 0 and below 100, with at most 2 decimals.'),
            'too_many' => __('at most 6 partners per event.'),
        ];
        if ($code === 'sum') {
            return (string) __('The shares add up to more than 100%.');
        }
        $text = (string) ($texts[$code] ?? $code);
        return $row > 0 ? (string) __('Line %1: %2', $row, $text) : (string) __('Organizer: %1', $text);
    }
}
